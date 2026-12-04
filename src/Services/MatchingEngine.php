<?php
require_once __DIR__ . '/DistanceCalculator.php';

/**
 * Deterministic, explainable ranking of recipient organisations for one food donation.
 * Pure logic: no database, no clock, no globals. Everything it needs is passed in, so it is fully unit-testable.
 *
 * Stage 1 - hard filters (eliminate, never "score down"): things that make a match impossible or unsafe.
 * Stage 2 - soft scores in [0,1] for the survivors, combined as a weighted average.
 *
 *   MatchScore = 100 * ( wD*Distance + wT*Timeliness + wC*Capacity + wF*Compatibility + wR*Reliability ) / (wD+wT+wC+wF+wR)
 *
 * Complexity for n candidate recipients: O(n) to filter and score, O(n log n) to sort; O(n) memory.
 *
 * Donation array:  id, lat, lng, quantity_meals (float|null = unknown), diet_type (vegan|vegetarian|non_vegetarian|mixed|null),
 *                  contains_nuts, contains_dairy, category_id (int|null), deadline_ts (unix time food stops being available)
 * Recipient array: id, name, lat, lng, capacity_meals, max_radius_km, diet_requirement (any|vegetarian|vegan),
 *                  requires_nut_free, requires_dairy_free, preferred_category_id, is_active, is_verified,
 *                  completed_count, resolved_count (reliability history)
 */
class MatchingEngine
{
    const DEFAULTS = [
        'w_distance' => 0.30,
        'w_timeliness' => 0.25,
        'w_capacity' => 0.20,
        'w_compatibility' => 0.15,
        'w_reliability' => 0.10,
        'distance_reference_km' => 15.0,   // distance at which the distance score reaches 0
        'assumed_speed_kmph' => 20.0,      // city travel speed used to estimate travel time
        'reliability_prior' => 0.70,       // assumed completion rate for an organisation with no history
        'reliability_prior_strength' => 5.0, // how many "virtual" past pickups that assumption is worth
        'urgency_very_high_hours' => 1.0,
        'urgency_high_hours' => 3.0,
        'urgency_medium_hours' => 6.0,
    ];

    const WEIGHT_KEYS = ['w_distance', 'w_timeliness', 'w_capacity', 'w_compatibility', 'w_reliability'];

    private $config;

    public function __construct(array $config = [])
    {
        $this->config = array_merge(self::DEFAULTS, $config);
        $this->validateConfig();
    }

    public function config()
    {
        return $this->config;
    }

    private function validateConfig()
    {
        $c = $this->config;
        $weightSum = 0.0;
        foreach (self::WEIGHT_KEYS as $key) {
            if (!is_numeric($c[$key]) || $c[$key] < 0) {
                throw new InvalidArgumentException("$key must be a number >= 0");
            }
            $weightSum += (float)$c[$key];
        }
        if ($weightSum <= 0) {
            throw new InvalidArgumentException('At least one weight must be greater than 0');
        }
        foreach (['distance_reference_km', 'assumed_speed_kmph'] as $key) {
            if (!is_numeric($c[$key]) || $c[$key] <= 0) {
                throw new InvalidArgumentException("$key must be greater than 0");
            }
        }
        if (!is_numeric($c['reliability_prior']) || $c['reliability_prior'] < 0 || $c['reliability_prior'] > 1) {
            throw new InvalidArgumentException('reliability_prior must be between 0 and 1');
        }
        if (!is_numeric($c['reliability_prior_strength']) || $c['reliability_prior_strength'] < 0) {
            throw new InvalidArgumentException('reliability_prior_strength must be >= 0');
        }
        if (!($c['urgency_very_high_hours'] > 0 && $c['urgency_very_high_hours'] < $c['urgency_high_hours'] && $c['urgency_high_hours'] < $c['urgency_medium_hours'])) {
            throw new InvalidArgumentException('urgency thresholds must be positive and increasing');
        }
    }

    // ------------------------------------------------------------------ individual scores (public: unit-tested one by one)

    /** 1 at distance 0, falling linearly to 0 at the reference distance and staying 0 beyond it. */
    public function distanceScore($distanceKm)
    {
        return max(0.0, 1.0 - $distanceKm / $this->config['distance_reference_km']);
    }

    /**
     * Share of the remaining time that is still spare after travelling there. A recipient 5 minutes away from food that
     * lasts 4 more hours scores about 0.98; one whose trip eats most of the window scores near 0.
     * Unlike donation urgency (identical for every recipient), this differs per recipient, so it can change the ranking.
     */
    public function timelinessScore($timeLeftHours, $travelHours)
    {
        if ($timeLeftHours <= 0) {
            return 0.0;
        }
        return max(0.0, min(1.0, ($timeLeftHours - $travelHours) / $timeLeftHours));
    }

    /** 1 if the recipient can take the whole donation, otherwise the fraction it can take. Null quantity (unknown) is neutral. */
    public function capacityScore($capacityMeals, $quantityMeals)
    {
        if ($quantityMeals === null || $quantityMeals <= 0) {
            return 0.5;
        }
        return max(0.0, min(1.0, $capacityMeals / $quantityMeals));
    }

    /** 1.0 preferred category matches, 0.6 no preference (or category unknown), 0.3 a different category is preferred. */
    public function compatibilityScore($preferredCategoryId, $donationCategoryId)
    {
        if ($preferredCategoryId === null || $donationCategoryId === null) {
            return 0.6;
        }
        return (int)$preferredCategoryId === (int)$donationCategoryId ? 1.0 : 0.3;
    }

    /**
     * Smoothed completion rate: (completed + prior*strength) / (resolved + strength).
     * With no history it equals the prior (0.7); with a lot of history it converges to the real rate.
     * This avoids both "new organisation scores 0" and "1 lucky pickup scores 100%".
     */
    public function reliabilityScore($completed, $resolved)
    {
        $resolved = max(0, (int)$resolved);
        $completed = max(0, min((int)$completed, $resolved));
        $strength = (float)$this->config['reliability_prior_strength'];
        $denominator = $resolved + $strength;
        if ($denominator <= 0) {
            return (float)$this->config['reliability_prior'];
        }
        return ($completed + $this->config['reliability_prior'] * $strength) / $denominator;
    }

    /** very_high / high / medium / low from hours left (thresholds are configurable). */
    public function urgencyLevel($timeLeftHours)
    {
        if ($timeLeftHours < $this->config['urgency_very_high_hours']) return 'very_high';
        if ($timeLeftHours < $this->config['urgency_high_hours']) return 'high';
        if ($timeLeftHours < $this->config['urgency_medium_hours']) return 'medium';
        return 'low';
    }

    // ------------------------------------------------------------------ hard filters

    /** Why this recipient can NOT receive this donation, as [code, text]; null if it is eligible. */
    public function exclusionReason(array $donation, array $r, $distanceKm, $timeLeftHours)
    {
        if (empty($r['is_active'])) return ['inactive', 'Account is deactivated'];
        if (empty($r['is_verified'])) return ['unverified', 'Not verified by an administrator yet'];
        if ((int)$r['capacity_meals'] < 1) return ['no_capacity', 'Has no capacity'];

        $diet = $donation['diet_type'] ?? null;
        $requirement = $r['diet_requirement'] ?? 'any';
        if ($requirement === 'vegetarian' && !in_array($diet, ['vegan', 'vegetarian'], true)) {
            return $diet === null
                ? ['diet_unknown', 'Requires vegetarian food and the donation\'s diet type is not stated']
                : ['diet_conflict', 'Requires vegetarian food'];
        }
        if ($requirement === 'vegan' && $diet !== 'vegan') {
            return $diet === null
                ? ['diet_unknown', 'Requires vegan food and the donation\'s diet type is not stated']
                : ['diet_conflict', 'Requires vegan food'];
        }
        if (!empty($r['requires_nut_free']) && !empty($donation['contains_nuts'])) return ['allergen_nuts', 'Needs nut-free food'];
        if (!empty($r['requires_dairy_free']) && !empty($donation['contains_dairy'])) return ['allergen_dairy', 'Needs dairy-free food'];

        if ($distanceKm > (float)$r['max_radius_km']) {
            return ['too_far', sprintf('%.1f km away, beyond its %.1f km pickup radius', $distanceKm, $r['max_radius_km'])];
        }
        $travelHours = $distanceKm / $this->config['assumed_speed_kmph'];
        if ($travelHours >= $timeLeftHours) {
            return ['cannot_arrive_in_time', 'Cannot arrive before the food expires'];
        }
        return null;
    }

    // ------------------------------------------------------------------ ranking

    /**
     * @param int $now unix timestamp (passed in, never read from the clock, so results are reproducible)
     * @return array ['donation' => [...], 'ranked' => [...], 'excluded' => [...], 'weights' => [...]]
     */
    public function rank(array $donation, array $recipients, $now)
    {
        $timeLeftHours = ($donation['deadline_ts'] - $now) / 3600.0;
        $urgency = $this->urgencyLevel(max(0.0, $timeLeftHours));
        $summary = [
            'time_left_hours' => $timeLeftHours,
            'time_left_text' => $timeLeftHours > 0 ? self::formatDuration($timeLeftHours * 60) : 'expired',
            'urgency' => $urgency,
            'quantity_meals' => $donation['quantity_meals'] ?? null,
        ];
        $result = ['donation' => $summary, 'ranked' => [], 'excluded' => [], 'weights' => $this->normalisedWeights()];

        $donationLocationOk = isset($donation['lat'], $donation['lng']) && DistanceCalculator::isValidCoordinate($donation['lat'], $donation['lng']);

        $scored = [];
        foreach ($recipients as $r) {
            $label = $r['name'] ?? ('#' . $r['id']);
            if ($timeLeftHours <= 0) {
                $result['excluded'][] = ['recipient_id' => $r['id'], 'name' => $label, 'code' => 'donation_expired', 'reason' => 'The donation has expired'];
                continue;
            }
            if (!$donationLocationOk) {
                $result['excluded'][] = ['recipient_id' => $r['id'], 'name' => $label, 'code' => 'donation_no_location', 'reason' => 'The donor has no valid location, so distance cannot be computed'];
                continue;
            }
            if (!isset($r['lat'], $r['lng']) || !DistanceCalculator::isValidCoordinate($r['lat'], $r['lng'])) {
                $result['excluded'][] = ['recipient_id' => $r['id'], 'name' => $label, 'code' => 'recipient_no_location', 'reason' => 'Has no valid location'];
                continue;
            }

            $distance = DistanceCalculator::haversineKm($donation['lat'], $donation['lng'], $r['lat'], $r['lng']);
            $why = $this->exclusionReason($donation, $r, $distance, $timeLeftHours);
            if ($why !== null) {
                $result['excluded'][] = ['recipient_id' => $r['id'], 'name' => $label, 'code' => $why[0], 'reason' => $why[1]];
                continue;
            }
            $scored[] = $this->scoreOne($donation, $r, $label, $distance, $timeLeftHours);
        }

        // Deterministic order: score (to 6 d.p. so float noise cannot reorder), then nearer, then lower id.
        usort($scored, function ($a, $b) {
            $sa = round($a['score_raw'], 6);
            $sb = round($b['score_raw'], 6);
            if ($sa !== $sb) return $sa > $sb ? -1 : 1;
            $da = round($a['distance_km'], 3);
            $db = round($b['distance_km'], 3);
            if ($da !== $db) return $da < $db ? -1 : 1;
            return $a['recipient_id'] <=> $b['recipient_id'];
        });
        foreach ($scored as $i => &$row) {
            $row['rank'] = $i + 1;
            unset($row['score_raw']);
        }
        unset($row);

        usort($result['excluded'], function ($a, $b) { return $a['recipient_id'] <=> $b['recipient_id']; });
        $result['ranked'] = $scored;
        return $result;
    }

    public function normalisedWeights()
    {
        $sum = 0.0;
        foreach (self::WEIGHT_KEYS as $key) {
            $sum += (float)$this->config[$key];
        }
        return [
            'distance' => $this->config['w_distance'] / $sum,
            'timeliness' => $this->config['w_timeliness'] / $sum,
            'capacity' => $this->config['w_capacity'] / $sum,
            'compatibility' => $this->config['w_compatibility'] / $sum,
            'reliability' => $this->config['w_reliability'] / $sum,
        ];
    }

    private function scoreOne(array $donation, array $r, $label, $distance, $timeLeftHours)
    {
        $travelHours = $distance / $this->config['assumed_speed_kmph'];
        $quantity = $donation['quantity_meals'] ?? null;
        $completed = (int)($r['completed_count'] ?? 0);
        $resolved = (int)($r['resolved_count'] ?? 0);

        $values = [
            'distance' => $this->distanceScore($distance),
            'timeliness' => $this->timelinessScore($timeLeftHours, $travelHours),
            'capacity' => $this->capacityScore((int)$r['capacity_meals'], $quantity),
            'compatibility' => $this->compatibilityScore($r['preferred_category_id'] ?? null, $donation['category_id'] ?? null),
            'reliability' => $this->reliabilityScore($completed, $resolved),
        ];
        $weights = $this->normalisedWeights();
        $total = 0.0;
        $factors = [];
        foreach ($values as $name => $value) {
            $contribution = $weights[$name] * $value;
            $total += $contribution;
            $factors[$name] = ['value' => $value, 'weight' => $weights[$name], 'points' => $contribution * 100];
        }

        $compat = $values['compatibility'];
        return [
            'recipient_id' => $r['id'],
            'name' => $label,
            'score_raw' => $total * 100,
            'score' => round($total * 100, 2),
            'distance_km' => $distance,
            'travel_minutes' => $travelHours * 60,
            'capacity_meals' => (int)$r['capacity_meals'],
            'compatibility_label' => $compat >= 0.99 ? 'Excellent' : ($compat >= 0.5 ? 'Good' : 'Fair'),
            'factors' => $factors,
            'reasons' => $this->reasons($donation, $r, $distance, $travelHours, $timeLeftHours, $quantity, $completed, $resolved, $values),
        ];
    }

    private function reasons(array $donation, array $r, $distance, $travelHours, $timeLeftHours, $quantity, $completed, $resolved, array $values)
    {
        $reasons = [];
        $reasons[] = sprintf('%.1f km away (about %s by road)', $distance, self::formatDuration($travelHours * 60));
        $spareMinutes = ($timeLeftHours - $travelHours) * 60;
        $reasons[] = 'Expires in ' . self::formatDuration($timeLeftHours * 60) . ', leaving ' . self::formatDuration($spareMinutes) . ' spare after travel';

        if ($quantity === null || $quantity <= 0) {
            $reasons[] = 'Donation size is not stated in meals, so capacity was not compared';
        } elseif ($r['capacity_meals'] >= $quantity) {
            $reasons[] = sprintf('Capacity available (%d meals for %s)', $r['capacity_meals'], self::trimNumber($quantity));
        } else {
            $reasons[] = sprintf('Can take %d of the %s meals', $r['capacity_meals'], self::trimNumber($quantity));
        }

        $requirement = $r['diet_requirement'] ?? 'any';
        if ($requirement === 'vegetarian') $reasons[] = 'Vegetarian requirement matched';
        if ($requirement === 'vegan') $reasons[] = 'Vegan requirement matched';
        if (!empty($r['requires_nut_free'])) $reasons[] = 'Nut-free requirement respected';
        if (!empty($r['requires_dairy_free'])) $reasons[] = 'Dairy-free requirement respected';

        if (($r['preferred_category_id'] ?? null) !== null && ($donation['category_id'] ?? null) !== null) {
            $reasons[] = (int)$r['preferred_category_id'] === (int)$donation['category_id'] ? 'Preferred food category matched' : 'Prefers a different food category';
        }

        $reasons[] = $resolved === 0
            ? sprintf('Reliability %d%% (no history yet, starting estimate)', round($values['reliability'] * 100))
            : sprintf('Reliability %d%% (%d of %d past pickups completed)', round($values['reliability'] * 100), min($completed, $resolved), $resolved);
        return $reasons;
    }

    public static function formatDuration($minutes)
    {
        $minutes = max(0, (int)round($minutes));
        if ($minutes < 60) {
            return $minutes . ' min';
        }
        $h = intdiv($minutes, 60);
        $m = $minutes % 60;
        return $m === 0 ? "$h h" : "$h h $m min";
    }

    private static function trimNumber($n)
    {
        return rtrim(rtrim(number_format((float)$n, 2, '.', ''), '0'), '.');
    }
}

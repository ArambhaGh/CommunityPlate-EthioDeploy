<?php
require_once __DIR__ . '/MatchingEngine.php';
require_once __DIR__ . '/DistanceCalculator.php';
require_once __DIR__ . '/DonationFinder.php';
require_once __DIR__ . '/../../config/helpers.php';

/**
 * Database side of matching: loads a donation and its candidate recipients, hands them to the pure
 * MatchingEngine, and optionally stores the result in the `matches` table.
 */
class MatchingService
{
    private $conn;
    private $config = null;

    public function __construct(PDO $conn)
    {
        $this->conn = $conn;
    }

    /** Parameters from matching_config; falls back to the engine defaults if the table is empty or holds invalid values. */
    public function loadConfig()
    {
        if ($this->config !== null) {
            return $this->config;
        }
        $config = [];
        try {
            foreach ($this->conn->query('SELECT config_key, config_value FROM matching_config') as $row) {
                $config[$row['config_key']] = (float)$row['config_value'];
            }
        } catch (PDOException $e) {
            error_log('matching_config unreadable, using defaults: ' . $e->getMessage());
        }
        $this->config = $config;
        return $config;
    }

    public function engine()
    {
        $config = $this->loadConfig();
        try {
            return new MatchingEngine($config);
        } catch (InvalidArgumentException $e) {
            error_log('Invalid matching_config (' . $e->getMessage() . '), using defaults');
            return new MatchingEngine();
        }
    }

    /**
     * Ranks recipients for one donation.
     * $explainAll = true loads every recipient (admin view), so each one that is excluded is listed with its reason.
     * false loads only organisations that could plausibly match (verified, active, with capacity and inside the
     * bounding box of the largest pickup radius), which is what recipient-facing code and storage use.
     * Returns the engine result plus 'donation_row'; or ['unavailable' => text, 'donation_row' => ...]; or null if the donation does not exist.
     */
    public function rankDonation($donationId, $explainAll = false, $now = null)
    {
        $row = $this->loadDonation($donationId);
        if (!$row) {
            return null;
        }
        $now = $now ?? time();

        if (!in_array($row['lifecycle_status'], ['created', 'pending', 'matched'], true)) {
            return ['unavailable' => 'This donation is ' . str_replace('_', ' ', $row['lifecycle_status']) . ' and is no longer matched.', 'donation_row' => $row];
        }

        $donation = self::toEngineDonation($row);
        $recipientRows = $this->candidateRecipients($row, $explainAll);

        // Organisations that declined, or accepted and then withdrew, are not offered this donation again.
        $stmt = $this->conn->prepare("SELECT recipient_id FROM matches WHERE donation_id = ? AND status IN ('rejected', 'withdrawn')");
        $stmt->execute([(int)$donationId]);
        $declinedIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        $declined = [];
        $eligibleRows = [];
        foreach ($recipientRows as $r) {
            if (in_array((int)$r['id'], $declinedIds, true)) {
                $declined[] = ['recipient_id' => (int)$r['id'], 'name' => $r['organization_name'] ?: $r['display_name'], 'code' => 'declined', 'reason' => 'Declined or withdrew from this donation'];
            } else {
                $eligibleRows[] = $r;
            }
        }

        $result = $this->engine()->rank($donation, $this->toEngineRecipients($eligibleRows), $now);
        $result = $this->applyMlRanking($result);
        if ($declined) {
            $result['excluded'] = array_merge($result['excluded'], $declined);
            usort($result['excluded'], function ($a, $b) { return $a['recipient_id'] <=> $b['recipient_id']; });
        }
        $result['donation_row'] = $row;
        return $result;
    }

    /** Ranks and stores the top N as 'suggested' matches. Used when a donation is approved. */
    public function generateAndStore($donationId)
    {
        $result = $this->rankDonation($donationId, false);
        if (!$result || isset($result['unavailable'])) {
            return $result;
        }
        $topN = (int)($this->loadConfig()['persist_top_n'] ?? 10);
        $this->persist((int)$donationId, array_slice($result['ranked'], 0, max(1, $topN)));
        return $result;
    }

    /**
     * Stores ranked recipients as 'suggested' rows. Safe to call repeatedly:
     * suggestions that are no longer in the list are removed, existing ones are refreshed, a suggestion that was closed
     * because another organisation accepted ('expired') is reopened if the donation comes back on offer, and any row a
     * recipient has responded to (accepted, rejected, withdrawn, cancelled) is never touched.
     */
    public function persist($donationId, array $ranked)
    {
        $this->conn->beginTransaction();
        try {
            $keepIds = array_map(function ($r) { return (int)$r['recipient_id']; }, $ranked);
            if ($keepIds) {
                $placeholders = implode(',', array_fill(0, count($keepIds), '?'));
                $stmt = $this->conn->prepare("DELETE FROM matches WHERE donation_id = ? AND status = 'suggested' AND origin = 'algorithm' AND recipient_id NOT IN ($placeholders)");
                $stmt->execute(array_merge([$donationId], $keepIds));
            } else {
                $stmt = $this->conn->prepare("DELETE FROM matches WHERE donation_id = ? AND status = 'suggested' AND origin = 'algorithm'");
                $stmt->execute([$donationId]);
            }

            $insert = $this->conn->prepare(
                "INSERT INTO matches (donation_id, recipient_id, origin, status, rank_position, score, distance_km, score_breakdown)
                 VALUES (?, ?, 'algorithm', 'suggested', ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE
                    responded_at = IF(status = 'expired', NULL, responded_at),
                    status = IF(status IN ('suggested', 'expired'), 'suggested', status),
                    rank_position = IF(status = 'suggested', VALUES(rank_position), rank_position),
                    score = IF(status = 'suggested', VALUES(score), score),
                    distance_km = IF(status = 'suggested', VALUES(distance_km), distance_km),
                    score_breakdown = IF(status = 'suggested', VALUES(score_breakdown), score_breakdown)"
            );
            foreach ($ranked as $r) {
                $insert->execute([
                    $donationId, $r['recipient_id'], $r['rank'], $r['score'], round($r['distance_km'], 2),
                    json_encode([
                        'factors' => $r['factors'],
                        'reasons' => $r['reasons'],
                        'travel_minutes' => $r['travel_minutes'],
                        'scoring_method' => $r['scoring_method'] ?? 'heuristic_fallback',
                        'ml_probability' => $r['ml_probability'] ?? null,
                        'model_version' => $r['model_version'] ?? null,
                    ]),
                ]);
            }
            $this->conn->commit();
        } catch (Throwable $e) {
            $this->conn->rollBack();
            throw $e;
        }
    }

    /**
     * When a trained local ML model is configured, use its completion probability as the
     * primary ranking score. Existing hard eligibility filters run first and remain authoritative.
     * Any unavailable model/service leaves the tested deterministic ranking untouched.
     */
    private function applyMlRanking(array $result)
    {
        if (empty($result['ranked']) || !function_exists('curl_init')) {
            return $result;
        }
        $url = getenv('COMMUNITYPLATE_ML_URL');
        if (!$url) {
            $url = $_SERVER['COMMUNITYPLATE_ML_URL'] ?? ($_ENV['COMMUNITYPLATE_ML_URL'] ?? null);
        }
        if (!$url) {
            return $result;
        }

        $candidates = [];
        foreach ($result['ranked'] as $row) {
            $candidates[] = [
                'recipient_id' => (int)$row['recipient_id'],
                'factors' => $row['factors'],
            ];
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode(['candidates' => $candidates]),
            CURLOPT_CONNECTTIMEOUT => 1,
            CURLOPT_TIMEOUT => 2,
        ]);
        $body = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($body === false || $status !== 200) {
            return $result;
        }
        $payload = json_decode($body, true);
        if (!is_array($payload) || empty($payload['predictions']) || empty($payload['model_version'])) {
            return $result;
        }

        $probabilities = [];
        foreach ($payload['predictions'] as $prediction) {
            if (isset($prediction['recipient_id'], $prediction['probability'])
                && is_numeric($prediction['probability'])) {
                $probabilities[(int)$prediction['recipient_id']] = max(0, min(1, (float)$prediction['probability']));
            }
        }
        // Never mix model probabilities and legacy heuristic scores in one ranking.
        if (count($probabilities) !== count($result['ranked'])) {
            return $result;
        }

        foreach ($result['ranked'] as &$row) {
            $id = (int)$row['recipient_id'];
            if (!array_key_exists($id, $probabilities)) {
                continue;
            }
            $probability = $probabilities[$id];
            $row['ml_probability'] = round($probability, 4);
            $row['score'] = round($probability * 100, 2);
            $row['score_raw'] = $probability * 100;
            $row['scoring_method'] = 'machine_learning';
            $row['model_version'] = $payload['model_version'];
            $row['reasons'][] = sprintf('ML model estimates a %.1f%% chance of successful completion', $probability * 100);
        }
        unset($row);

        // Keep the legacy score only as a deterministic tie-break when probabilities are equal.
        usort($result['ranked'], function ($a, $b) {
            if (round($a['score'], 4) !== round($b['score'], 4)) {
                return $a['score'] > $b['score'] ? -1 : 1;
            }
            if (round($a['distance_km'], 3) !== round($b['distance_km'], 3)) {
                return $a['distance_km'] < $b['distance_km'] ? -1 : 1;
            }
            return $a['recipient_id'] <=> $b['recipient_id'];
        });
        foreach ($result['ranked'] as $index => &$row) {
            $row['rank'] = $index + 1;
            unset($row['score_raw']);
        }
        unset($row);
        $result['scoring_method'] = 'machine_learning';
        $result['model_version'] = $payload['model_version'];
        $result['training_rows'] = (int)($payload['training_rows'] ?? 0);
        return $result;
    }

    // ------------------------------------------------------------------ loading and mapping

    private function loadDonation($donationId)
    {
        $stmt = $this->conn->prepare(
            "SELECT d.*, fc.name AS category_name, don.business_name, don.address AS donor_address,
                    don.latitude AS donor_lat, don.longitude AS donor_lng
             FROM donations d
             JOIN donors don ON d.donor_id = don.id
             LEFT JOIN food_categories fc ON d.food_category_id = fc.id
             WHERE d.id = ?"
        );
        $stmt->execute([(int)$donationId]);
        return $stmt->fetch() ?: null;
    }

    private function candidateRecipients(array $donationRow, $explainAll)
    {
        if ($explainAll) {
            return $this->conn->query("SELECT * FROM recipients ORDER BY id")->fetchAll();
        }
        if ($donationRow['donor_lat'] === null || $donationRow['donor_lng'] === null
            || !DistanceCalculator::isValidCoordinate($donationRow['donor_lat'], $donationRow['donor_lng'])) {
            return [];
        }
        $maxRadius = $this->conn->query("SELECT MAX(max_radius_km) FROM recipients WHERE is_active = 1 AND is_verified = 1 AND capacity_meals >= 1 AND latitude IS NOT NULL")->fetchColumn();
        if ($maxRadius === null || $maxRadius === false) {
            return [];
        }
        $box = DistanceCalculator::boundingBox($donationRow['donor_lat'], $donationRow['donor_lng'], (float)$maxRadius);
        $lngCondition = $box['wraps'] ? '(longitude >= ? OR longitude <= ?)' : 'longitude BETWEEN ? AND ?';
        $stmt = $this->conn->prepare(
            "SELECT * FROM recipients
             WHERE is_active = 1 AND is_verified = 1 AND capacity_meals >= 1
               AND latitude BETWEEN ? AND ? AND $lngCondition
             ORDER BY id"
        );
        $stmt->execute([$box['minLat'], $box['maxLat'], $box['minLng'], $box['maxLng']]);
        return $stmt->fetchAll();
    }

    public static function toEngineDonation(array $row)
    {
        $meals = ($row['quantity_unit'] ?? null) === 'meals' && $row['quantity_value'] !== null ? (float)$row['quantity_value'] : null;
        return [
            'id' => (int)$row['id'],
            'lat' => $row['donor_lat'],
            'lng' => $row['donor_lng'],
            'quantity_meals' => $meals, // other units cannot be converted to meals honestly, so they stay "unknown"
            'diet_type' => $row['diet_type'] ?? null,
            'contains_nuts' => (int)$row['contains_nuts'],
            'contains_dairy' => (int)$row['contains_dairy'],
            'category_id' => $row['food_category_id'] !== null ? (int)$row['food_category_id'] : null,
            'deadline_ts' => strtotime(effectiveDeadline($row)),
        ];
    }

    private function toEngineRecipients(array $rows)
    {
        $history = $this->reliabilityHistory(array_map(function ($r) { return (int)$r['id']; }, $rows));
        $out = [];
        foreach ($rows as $r) {
            $out[] = $this->mapRecipient($r, $history[(int)$r['id']] ?? ['completed' => 0, 'resolved' => 0]);
        }
        return $out;
    }

    private function mapRecipient(array $r, array $h)
    {
        return [
            'id' => (int)$r['id'],
            'name' => $r['organization_name'] ?: $r['display_name'],
            'lat' => $r['latitude'], 'lng' => $r['longitude'],
            'capacity_meals' => (int)$r['capacity_meals'],
            'max_radius_km' => (float)$r['max_radius_km'],
            'diet_requirement' => $r['diet_requirement'],
            'requires_nut_free' => (int)$r['requires_nut_free'],
            'requires_dairy_free' => (int)$r['requires_dairy_free'],
            'preferred_category_id' => $r['preferred_category_id'] !== null ? (int)$r['preferred_category_id'] : null,
            'is_active' => (int)$r['is_active'], 'is_verified' => (int)$r['is_verified'],
            'completed_count' => $h['completed'], 'resolved_count' => $h['resolved'],
        ];
    }

    /** One recipients row in the shape the engine expects, including its pickup track record. */
    public function engineRecipient(array $row)
    {
        $history = $this->reliabilityHistory([(int)$row['id']]);
        return $this->mapRecipient($row, $history[(int)$row['id']] ?? ['completed' => 0, 'resolved' => 0]);
    }

    /**
     * "Recommended for you": open donations near this organisation that it is eligible for, best match first.
     * Each item: ['score', 'distance_km', 'reasons', 'factors', ..., 'donation' => row, 'can_accept' => bool,
     *             'field_rank' => this organisation's position among all eligible organisations, 'field_size' => how many are eligible].
     * Scoring depends only on the donation and this organisation, so one-recipient ranking gives the same score as the full ranking.
     */
    public function recommendationsFor(array $recipientRow, $limit = 20)
    {
        if ($recipientRow['latitude'] === null || $recipientRow['longitude'] === null || (int)$recipientRow['capacity_meals'] < 1
            || !(int)$recipientRow['is_verified'] || !(int)$recipientRow['is_active']) {
            return [];
        }
        $engine = $this->engine();
        $me = $this->engineRecipient($recipientRow);
        $now = time();

        $stmt = $this->conn->prepare("SELECT donation_id FROM matches WHERE recipient_id = ? AND status IN ('rejected', 'withdrawn')");
        $stmt->execute([(int)$recipientRow['id']]);
        $hidden = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

        $items = [];
        foreach (DonationFinder::nearby($this->conn, $recipientRow['latitude'], $recipientRow['longitude'], (float)$recipientRow['max_radius_km'], 60) as $row) {
            if (in_array((int)$row['id'], $hidden, true)) {
                continue;
            }
            $donation = self::toEngineDonation($row);
            $ranking = $engine->rank($donation, [$me], $now);
            $ranking = $this->applyMlRanking($ranking);
            if (!$ranking['ranked']) {
                continue;
            }
            $item = $ranking['ranked'][0];
            $item['donation'] = $row;
            $item['donation_summary'] = $ranking['donation'];
            $item['can_accept'] = $donation['quantity_meals'] === null || $me['capacity_meals'] >= $donation['quantity_meals'];
            $item['quantity_meals'] = $donation['quantity_meals'];
            $items[] = $item;
        }

        usort($items, function ($a, $b) {
            if (round($a['score'], 4) !== round($b['score'], 4)) return $a['score'] > $b['score'] ? -1 : 1;
            if (round($a['distance_km'], 3) !== round($b['distance_km'], 3)) return $a['distance_km'] < $b['distance_km'] ? -1 : 1;
            return $a['donation']['id'] <=> $b['donation']['id'];
        });
        $items = array_slice($items, 0, $limit);

        foreach ($items as &$item) {
            $full = $this->rankDonation((int)$item['donation']['id'], false, $now);
            $item['field_size'] = $full && isset($full['ranked']) ? count($full['ranked']) : 1;
            $item['field_rank'] = 1;
            if ($full && isset($full['ranked'])) {
                foreach ($full['ranked'] as $r) {
                    if ($r['recipient_id'] === (int)$recipientRow['id']) {
                        $item['field_rank'] = $r['rank'];
                    }
                }
            }
        }
        unset($item);
        return $items;
    }

    /**
     * Track record per recipient. completed = donations it accepted that reached 'completed' (plus legacy picked-up reservations).
     * failed = it accepted then withdrew, or accepted and the donation expired uncollected (plus legacy cancelled reservations).
     * A donor cancelling a donation is NOT counted against the organisation, and neither is declining before accepting.
     */
    public function reliabilityHistory(array $recipientIds)
    {
        if (!$recipientIds) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($recipientIds), '?'));
        $out = [];
        $add = function ($id, $completed, $failed) use (&$out) {
            $out[$id] = [
                'completed' => ($out[$id]['completed'] ?? 0) + $completed,
                'resolved' => ($out[$id]['resolved'] ?? 0) + $completed + $failed,
            ];
        };
        try {
            $stmt = $this->conn->prepare(
                "SELECT m.recipient_id,
                        SUM(m.status = 'accepted' AND d.lifecycle_status = 'completed') AS completed,
                        SUM(m.status = 'withdrawn' OR (m.status = 'accepted' AND d.lifecycle_status = 'expired')) AS failed
                 FROM matches m JOIN donations d ON d.id = m.donation_id
                 WHERE m.recipient_id IN ($placeholders) GROUP BY m.recipient_id"
            );
            $stmt->execute($recipientIds);
            foreach ($stmt->fetchAll() as $row) {
                $add((int)$row['recipient_id'], (int)$row['completed'], (int)$row['failed']);
            }
        } catch (PDOException $e) {
            error_log('match history unavailable: ' . $e->getMessage());
        }
        try {
            $stmt = $this->conn->prepare(
                "SELECT recipient_id, SUM(status = 'picked_up') AS completed, SUM(status = 'cancelled') AS failed
                 FROM reservations WHERE recipient_id IN ($placeholders) GROUP BY recipient_id"
            );
            $stmt->execute($recipientIds);
            foreach ($stmt->fetchAll() as $row) {
                $add((int)$row['recipient_id'], (int)$row['completed'], (int)$row['failed']);
            }
        } catch (PDOException $e) {
            error_log('reservation history unavailable: ' . $e->getMessage());
        }
        return $out;
    }
}

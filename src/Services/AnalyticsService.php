<?php
require_once __DIR__ . '/MatchingService.php';
require_once __DIR__ . '/../../config/helpers.php';

/**
 * Every number the admin dashboard and analytics page show, computed from the database. Nothing is estimated.
 *
 * Definitions (also shown on the analytics page):
 *  - finished donation       = completed + expired + cancelled (rejected ones never went live, in-progress ones are not finished)
 *  - completion rate         = completed / finished;   expired rate = expired / finished
 *  - pickup success rate     = of the pickups an organisation committed to that have an outcome:
 *                              completed / (completed + withdrawn + accepted-then-expired).
 *                              A donor cancelling, or declining before accepting, is not counted.
 *  - meals redistributed     = sum of quantity of COMPLETED donations measured in meals. Other units (kg, litres, items)
 *                              are reported separately and never converted; completed donations with no recorded quantity are counted, not guessed.
 *  - matching time           = from approval (first "pending") to the first acceptance, only for donations whose timeline has both.
 *  - match distance          = average stored distance of accepted matches.
 *  - active donor/recipient  = created a donation / accepted a donation within the last ACTIVE_WINDOW_DAYS days.
 * A rate whose denominator is 0 is null ("not enough data"), never 0%.
 */
class AnalyticsService
{
    const ACTIVE_WINDOW_DAYS = 30;
    const LIFECYCLE_STATES = ['created', 'pending', 'matched', 'accepted', 'pickup_scheduled', 'picked_up', 'delivered', 'completed', 'rejected', 'cancelled', 'expired'];
    const UNITS = ['meals', 'kg', 'litres', 'items'];

    private $conn;
    private $clock;

    public function __construct(PDO $conn, callable $clock = null)
    {
        $this->conn = $conn;
        $this->clock = $clock;
    }

    private function now()
    {
        return $this->clock ? (int)call_user_func($this->clock) : time();
    }

    // ------------------------------------------------------------------ pure helpers (unit-tested)

    /** numerator / denominator, or null when there is nothing to divide by. */
    public static function rate($numerator, $denominator)
    {
        return $denominator > 0 ? (float)($numerator / $denominator) : null; // always a float, even when the division is exact
    }

    public static function median(array $values)
    {
        $n = count($values);
        if ($n === 0) {
            return null;
        }
        sort($values);
        $mid = intdiv($n, 2);
        return (float)($n % 2 ? $values[$mid] : ($values[$mid - 1] + $values[$mid]) / 2);
    }

    /** The last $count calendar months ending with the month of $now: [['key' => '2026-10', 'label' => 'Oct 2026'], ...] oldest first. */
    public static function monthBuckets($now, $count = 12)
    {
        $first = new DateTime('@' . (int)$now);
        $first->setTimezone(new DateTimeZone(date_default_timezone_get()));
        $first->modify('first day of this month')->setTime(0, 0, 0);
        $buckets = [];
        for ($i = $count - 1; $i >= 0; $i--) {
            $d = clone $first;
            $d->modify("-$i months");
            $buckets[] = ['key' => $d->format('Y-m'), 'label' => $d->format('M Y'), 'start' => $d->format('Y-m-d H:i:s')];
        }
        return $buckets;
    }

    private function scalar($sql, array $params = [])
    {
        $stmt = $this->conn->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchColumn();
    }

    // ------------------------------------------------------------------ the metrics

    public function accounts()
    {
        $cutoff = date('Y-m-d H:i:s', $this->now() - self::ACTIVE_WINDOW_DAYS * 86400);
        return [
            'donors' => (int)$this->scalar('SELECT COUNT(*) FROM donors'),
            'recipients' => (int)$this->scalar('SELECT COUNT(*) FROM recipients'),
            'admins' => (int)$this->scalar('SELECT COUNT(*) FROM admins'),
            'verified_recipients' => (int)$this->scalar('SELECT COUNT(*) FROM recipients WHERE is_verified = 1 AND is_active = 1'),
            'active_donors' => (int)$this->scalar('SELECT COUNT(DISTINCT donor_id) FROM donations WHERE created_at >= ?', [$cutoff]),
            'active_recipients' => (int)$this->scalar("SELECT COUNT(DISTINCT recipient_id) FROM matches WHERE status = 'accepted' AND responded_at >= ?", [$cutoff]),
            'window_days' => self::ACTIVE_WINDOW_DAYS,
        ];
    }

    /** Count of donations in every lifecycle state (zero where none) plus handy groupings. */
    public function donationCounts()
    {
        $counts = array_fill_keys(self::LIFECYCLE_STATES, 0);
        foreach ($this->conn->query('SELECT lifecycle_status, COUNT(*) AS c FROM donations GROUP BY lifecycle_status') as $row) {
            $counts[$row['lifecycle_status']] = (int)$row['c'];
        }
        $finished = $counts['completed'] + $counts['expired'] + $counts['cancelled'];
        return [
            'by_state' => $counts,
            'total' => array_sum($counts),
            'awaiting_approval' => $counts['created'],
            'available' => $counts['pending'] + $counts['matched'],
            'not_yet_accepted' => $counts['created'] + $counts['pending'] + $counts['matched'],
            'in_progress' => $counts['accepted'] + $counts['pickup_scheduled'] + $counts['picked_up'] + $counts['delivered'],
            'completed' => $counts['completed'],
            'expired' => $counts['expired'],
            'cancelled' => $counts['cancelled'],
            'rejected' => $counts['rejected'],
            'finished' => $finished,
            'completion_rate' => self::rate($counts['completed'], $finished),
            'expired_rate' => self::rate($counts['expired'], $finished),
        ];
    }

    /** Food quantities by unit. Completed = reached people; offered = went live (not rejected, not still awaiting approval). */
    public function quantities()
    {
        $emptyUnits = array_fill_keys(self::UNITS, 0.0);
        $redistributed = $emptyUnits;
        $offered = $emptyUnits;
        foreach ($this->conn->query("SELECT quantity_unit, SUM(quantity_value) AS total FROM donations WHERE lifecycle_status = 'completed' AND quantity_unit IS NOT NULL GROUP BY quantity_unit") as $row) {
            $redistributed[$row['quantity_unit']] = (float)$row['total'];
        }
        foreach ($this->conn->query("SELECT quantity_unit, SUM(quantity_value) AS total FROM donations WHERE lifecycle_status NOT IN ('created', 'rejected') AND quantity_unit IS NOT NULL GROUP BY quantity_unit") as $row) {
            $offered[$row['quantity_unit']] = (float)$row['total'];
        }
        return [
            'redistributed' => $redistributed,
            'offered' => $offered,
            'completed_without_quantity' => (int)$this->scalar("SELECT COUNT(*) FROM donations WHERE lifecycle_status = 'completed' AND quantity_value IS NULL"),
            'offered_without_quantity' => (int)$this->scalar("SELECT COUNT(*) FROM donations WHERE lifecycle_status NOT IN ('created', 'rejected') AND quantity_value IS NULL"),
        ];
    }

    /** Outcomes of pickups organisations committed to. See the class comment for the exact definition. */
    public function pickups()
    {
        $row = $this->conn->query(
            "SELECT SUM(m.status = 'accepted' AND d.lifecycle_status = 'completed') AS completed,
                    SUM(m.status = 'withdrawn') AS withdrawn,
                    SUM(m.status = 'accepted' AND d.lifecycle_status = 'expired') AS expired_after_accept
             FROM matches m JOIN donations d ON d.id = m.donation_id"
        )->fetch();
        $completed = (int)$row['completed'];
        $failed = (int)$row['withdrawn'] + (int)$row['expired_after_accept'];
        return [
            'completed' => $completed,
            'withdrawn' => (int)$row['withdrawn'],
            'expired_after_accept' => (int)$row['expired_after_accept'],
            'resolved' => $completed + $failed,
            'success_rate' => self::rate($completed, $completed + $failed),
        ];
    }

    /** Approval to first acceptance, in minutes (average and median), for donations whose timeline has both steps. */
    public function matchingTime()
    {
        $rows = $this->conn->query(
            "SELECT TIMESTAMPDIFF(SECOND, p.t, a.t) AS secs
             FROM (SELECT donation_id, MIN(created_at) AS t FROM donation_status_history WHERE to_status = 'pending' GROUP BY donation_id) p
             JOIN (SELECT donation_id, MIN(created_at) AS t FROM donation_status_history WHERE to_status = 'accepted' GROUP BY donation_id) a ON a.donation_id = p.donation_id
             WHERE a.t >= p.t"
        )->fetchAll(PDO::FETCH_COLUMN);
        $minutes = array_map(function ($s) { return $s / 60; }, $rows);
        return [
            'count' => count($minutes),
            'average_minutes' => $minutes ? array_sum($minutes) / count($minutes) : null,
            'median_minutes' => self::median($minutes),
        ];
    }

    public function matchDistance()
    {
        $row = $this->conn->query("SELECT COUNT(*) AS n, AVG(distance_km) AS avg_km FROM matches WHERE status = 'accepted'")->fetch();
        return ['count' => (int)$row['n'], 'average_km' => $row['avg_km'] === null ? null : (float)$row['avg_km']];
    }

    /** Donations per category (rejected ones excluded), most common first. Donations with no category are grouped as "Not specified". */
    public function categories($limit = 8)
    {
        $stmt = $this->conn->query(
            "SELECT COALESCE(fc.name, 'Not specified') AS name, COUNT(*) AS c
             FROM donations d LEFT JOIN food_categories fc ON fc.id = d.food_category_id
             WHERE d.lifecycle_status <> 'rejected'
             GROUP BY COALESCE(fc.name, 'Not specified')
             ORDER BY c DESC, name ASC LIMIT " . (int)$limit
        );
        return array_map(function ($r) { return ['name' => $r['name'], 'count' => (int)$r['c']]; }, $stmt->fetchAll());
    }

    /** Donors ranked by completed donations, then by donations that went live, then id. */
    public function topDonors($limit = 5)
    {
        $stmt = $this->conn->query(
            "SELECT don.id, don.business_name,
                    COUNT(d.id) AS live,
                    SUM(d.lifecycle_status = 'completed') AS completed,
                    COALESCE(SUM(CASE WHEN d.lifecycle_status = 'completed' AND d.quantity_unit = 'meals' THEN d.quantity_value ELSE 0 END), 0) AS meals
             FROM donors don JOIN donations d ON d.donor_id = don.id
             WHERE d.lifecycle_status NOT IN ('created', 'rejected')
             GROUP BY don.id, don.business_name
             ORDER BY completed DESC, live DESC, don.id ASC LIMIT " . (int)$limit
        );
        return array_map(function ($r) {
            return ['id' => (int)$r['id'], 'name' => $r['business_name'], 'live' => (int)$r['live'], 'completed' => (int)$r['completed'], 'meals' => (float)$r['meals']];
        }, $stmt->fetchAll());
    }

    /** Organisations with at least one pickup outcome, ranked by the same smoothed reliability the matching engine uses. */
    public function reliableRecipients($limit = 5)
    {
        $service = new MatchingService($this->conn);
        $engine = $service->engine();
        $ids = array_map('intval', $this->conn->query('SELECT id FROM recipients')->fetchAll(PDO::FETCH_COLUMN));
        $history = $service->reliabilityHistory($ids);
        $names = [];
        foreach ($this->conn->query('SELECT id, COALESCE(organization_name, display_name) AS name FROM recipients') as $r) {
            $names[(int)$r['id']] = $r['name'];
        }
        $rows = [];
        foreach ($history as $id => $h) {
            if ($h['resolved'] < 1) {
                continue;
            }
            $rows[] = ['id' => $id, 'name' => $names[$id] ?? ('#' . $id), 'completed' => $h['completed'], 'resolved' => $h['resolved'], 'score' => $engine->reliabilityScore($h['completed'], $h['resolved'])];
        }
        usort($rows, function ($a, $b) {
            if (round($a['score'], 9) !== round($b['score'], 9)) return $a['score'] > $b['score'] ? -1 : 1;
            if ($a['resolved'] !== $b['resolved']) return $a['resolved'] > $b['resolved'] ? -1 : 1;
            return $a['id'] <=> $b['id'];
        });
        return array_slice($rows, 0, $limit);
    }

    /** Donations created, donations completed and meals completed for each of the last $months months (zeros filled in). */
    public function monthlyTrends($months = 12)
    {
        $buckets = self::monthBuckets($this->now(), $months);
        $since = $buckets[0]['start'];
        $created = $completed = $meals = [];
        $stmt = $this->conn->prepare("SELECT DATE_FORMAT(created_at, '%Y-%m') AS ym, COUNT(*) AS c FROM donations WHERE created_at >= ? GROUP BY ym");
        $stmt->execute([$since]);
        foreach ($stmt->fetchAll() as $r) { $created[$r['ym']] = (int)$r['c']; }
        $stmt = $this->conn->prepare("SELECT DATE_FORMAT(h.created_at, '%Y-%m') AS ym, COUNT(*) AS c,
                                             COALESCE(SUM(CASE WHEN d.quantity_unit = 'meals' THEN d.quantity_value ELSE 0 END), 0) AS meals
                                      FROM donation_status_history h JOIN donations d ON d.id = h.donation_id
                                      WHERE h.to_status = 'completed' AND h.created_at >= ? GROUP BY ym");
        $stmt->execute([$since]);
        foreach ($stmt->fetchAll() as $r) { $completed[$r['ym']] = (int)$r['c']; $meals[$r['ym']] = (float)$r['meals']; }

        $out = ['labels' => [], 'created' => [], 'completed' => [], 'meals' => []];
        foreach ($buckets as $b) {
            $out['labels'][] = $b['label'];
            $out['created'][] = $created[$b['key']] ?? 0;
            $out['completed'][] = $completed[$b['key']] ?? 0;
            $out['meals'][] = $meals[$b['key']] ?? 0.0;
        }
        return $out;
    }

    /** The ten headline numbers for the admin dashboard. */
    public function summary()
    {
        $accounts = $this->accounts();
        $donations = $this->donationCounts();
        $quantities = $this->quantities();
        $distance = $this->matchDistance();
        $pickups = $this->pickups();
        return [
            'total_users' => $accounts['donors'] + $accounts['recipients'],
            'active_donors' => $accounts['active_donors'],
            'active_recipients' => $accounts['active_recipients'],
            'window_days' => $accounts['window_days'],
            'total_donations' => $donations['total'],
            'completed_donations' => $donations['completed'],
            'pending_donations' => $donations['not_yet_accepted'],
            'awaiting_approval' => $donations['awaiting_approval'],
            'expired_donations' => $donations['expired'],
            'meals_redistributed' => $quantities['redistributed']['meals'],
            'average_match_distance_km' => $distance['average_km'],
            'pickup_success_rate' => $pickups['success_rate'],
            'pickups_resolved' => $pickups['resolved'],
        ];
    }

    public function overview()
    {
        return [
            'accounts' => $this->accounts(),
            'donations' => $this->donationCounts(),
            'quantities' => $this->quantities(),
            'pickups' => $this->pickups(),
            'matching_time' => $this->matchingTime(),
            'match_distance' => $this->matchDistance(),
            'categories' => $this->categories(),
            'top_donors' => $this->topDonors(),
            'reliable_recipients' => $this->reliableRecipients(),
            'trends' => $this->monthlyTrends(),
        ];
    }
}

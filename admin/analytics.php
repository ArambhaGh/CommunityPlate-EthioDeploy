<?php
require_once '../config/database.php';
require_once '../config/session.php';
require_once '../config/helpers.php';
require_once '../includes/layout.php';
require_once '../includes/charts.php';
require_once '../src/Services/AnalyticsService.php';

requireAdminLogin();
$conn = getDbConnection();
updateExpiredDonations($conn); // so "expired" reflects the current time

$a = (new AnalyticsService($conn))->overview();
$d = $a['donations']; $q = $a['quantities']; $p = $a['pickups']; $mt = $a['matching_time']; $md = $a['match_distance']; $t = $a['trends'];

function pct($rate) { return $rate === null ? 'n/a' : number_format($rate * 100, 0) . '%'; }
function minutes_text($m) {
    if ($m === null) return 'n/a';
    return $m < 90 ? number_format($m, 0) . ' min' : number_format($m / 60, 1) . ' h';
}

page_header('Analytics', [
    'Dashboard' => 'dashboard.php', 'All Donations' => 'donations.php', 'Donors' => 'donors.php',
    'Recipients' => 'recipients.php', 'Analytics' => 'analytics.php', 'Logout' => 'logout.php',
]);

$stateLabels = ['created' => 'Awaiting approval', 'pending' => 'Available', 'matched' => 'Matched', 'accepted' => 'Accepted', 'pickup_scheduled' => 'Pickup scheduled',
                'picked_up' => 'Picked up', 'delivered' => 'Delivered', 'completed' => 'Completed', 'rejected' => 'Rejected', 'cancelled' => 'Cancelled', 'expired' => 'Expired'];
$outcomeItems = [
    ['label' => 'Completed', 'value' => $d['completed']],
    ['label' => 'Expired', 'value' => $d['expired']],
    ['label' => 'Cancelled', 'value' => $d['cancelled']],
];
$categoryItems = array_map(function ($c) { return ['label' => $c['name'], 'value' => $c['count']]; }, $a['categories']);
?>
    <div class="container dashboard">
        <div class="dashboard-header"><h2>Analytics</h2></div>
        <p style="color:#666;">Every figure below is calculated from the database right now. A rate shows <strong>n/a</strong> when there is nothing to divide by, instead of a misleading 0%.</p>

        <h3>Donations</h3>
        <div class="stats-grid">
            <div class="stat-card"><h3><?php echo pct($d['completion_rate']); ?></h3><p>Completion rate <small>(<?php echo (int)$d['completed']; ?> of <?php echo (int)$d['finished']; ?> finished)</small></p></div>
            <div class="stat-card"><h3><?php echo pct($d['expired_rate']); ?></h3><p>Expired rate <small>(<?php echo (int)$d['expired']; ?> of <?php echo (int)$d['finished']; ?> finished)</small></p></div>
            <div class="stat-card"><h3><?php echo pct($p['success_rate']); ?></h3><p>Pickup success <small>(<?php echo (int)$p['completed']; ?> of <?php echo (int)$p['resolved']; ?>)</small></p></div>
            <div class="stat-card"><h3><?php echo minutes_text($mt['average_minutes']); ?></h3><p>Approval to acceptance, average <small>(median <?php echo minutes_text($mt['median_minutes']); ?>, <?php echo (int)$mt['count']; ?> donations)</small></p></div>
            <div class="stat-card"><h3><?php echo $md['average_km'] === null ? 'n/a' : e(number_format($md['average_km'], 1)) . ' km'; ?></h3><p>Donor to recipient distance <small>(<?php echo (int)$md['count']; ?> accepted matches)</small></p></div>
        </div>

        <h3>Food redistributed</h3>
        <div class="stats-grid">
            <div class="stat-card"><h3><?php echo e(chart_number($q['redistributed']['meals'])); ?></h3><p>Meals delivered <small>(of <?php echo e(chart_number($q['offered']['meals'])); ?> offered)</small></p></div>
            <?php foreach (['kg' => 'Kilograms', 'litres' => 'Litres', 'items' => 'Items'] as $unit => $label): if ($q['redistributed'][$unit] > 0 || $q['offered'][$unit] > 0): ?>
                <div class="stat-card"><h3><?php echo e(chart_number($q['redistributed'][$unit])); ?></h3><p><?php echo e($label); ?> delivered <small>(of <?php echo e(chart_number($q['offered'][$unit])); ?> offered)</small></p></div>
            <?php endif; endforeach; ?>
        </div>
        <?php if ($q['completed_without_quantity'] > 0): ?>
            <p style="color:#666;"><?php echo (int)$q['completed_without_quantity']; ?> completed donation(s) have no quantity recorded (older entries) and are not included in these totals.</p>
        <?php endif; ?>

        <h3>Donations per month</h3>
        <?php echo chart_bars($t['labels'], ['Created' => $t['created'], 'Completed' => $t['completed']], 'Donations created and completed per month'); ?>
        <?php echo chart_data_table($t['labels'], ['Created' => $t['created'], 'Completed' => $t['completed']], 'Donations created and completed per month'); ?>

        <h3>Meals delivered per month</h3>
        <?php echo chart_bars($t['labels'], ['Meals' => $t['meals']], 'Meals delivered per month'); ?>
        <?php echo chart_data_table($t['labels'], ['Meals' => $t['meals']], 'Meals delivered per month'); ?>

        <h3>How finished donations ended</h3>
        <?php echo chart_hbars($outcomeItems, 'Completed, expired and cancelled donations'); ?>

        <h3>Most common food categories</h3>
        <?php echo chart_hbars($categoryItems, 'Donations per food category'); ?>

        <h3>Where every donation is now</h3>
        <div style="overflow-x:auto;"><table class="data-table"><thead><tr><th>Stage</th><th>Donations</th></tr></thead><tbody>
            <?php foreach ($d['by_state'] as $state => $count): ?>
                <tr><td><?php echo e($stateLabels[$state] ?? $state); ?></td><td><?php echo (int)$count; ?></td></tr>
            <?php endforeach; ?>
            <tr><td><strong>Total</strong></td><td><strong><?php echo (int)$d['total']; ?></strong></td></tr>
        </tbody></table></div>

        <h3>Most active donors</h3>
        <?php if (!$a['top_donors']): ?><p>No donor has a live donation yet.</p><?php else: ?>
        <div style="overflow-x:auto;"><table class="data-table"><thead><tr><th>#</th><th>Donor</th><th>Completed</th><th>Live donations</th><th>Meals delivered</th></tr></thead><tbody>
            <?php foreach ($a['top_donors'] as $i => $r): ?>
                <tr><td><?php echo $i + 1; ?></td><td><?php echo e($r['name']); ?></td><td><?php echo (int)$r['completed']; ?></td><td><?php echo (int)$r['live']; ?></td><td><?php echo e(chart_number($r['meals'])); ?></td></tr>
            <?php endforeach; ?>
        </tbody></table></div>
        <?php endif; ?>

        <h3>Most reliable organisations</h3>
        <?php if (!$a['reliable_recipients']): ?><p>No organisation has a pickup outcome yet.</p><?php else: ?>
        <div style="overflow-x:auto;"><table class="data-table"><thead><tr><th>#</th><th>Organisation</th><th>Reliability</th><th>Completed</th><th>Outcomes</th></tr></thead><tbody>
            <?php foreach ($a['reliable_recipients'] as $i => $r): ?>
                <tr><td><?php echo $i + 1; ?></td><td><?php echo e($r['name']); ?></td><td><?php echo e(number_format($r['score'] * 100, 0)); ?>%</td><td><?php echo (int)$r['completed']; ?></td><td><?php echo (int)$r['resolved']; ?></td></tr>
            <?php endforeach; ?>
        </tbody></table></div>
        <p style="color:#666;">Reliability is the matching engine's smoothed completion rate, so an organisation with only one or two outcomes stays close to the neutral starting estimate. Read it together with the number of outcomes.</p>
        <?php endif; ?>

        <details style="margin-top:2rem;"><summary><strong>How each number is calculated</strong></summary>
            <ul>
                <li><strong>Finished donation:</strong> completed, expired or cancelled. Rejected donations never went live and in-progress ones are not finished.</li>
                <li><strong>Completion rate / expired rate:</strong> completed (or expired) divided by finished donations.</li>
                <li><strong>Pickup success:</strong> of the pickups organisations committed to that have an outcome, the share that completed. Withdrawing, or accepting and letting the food expire, counts as a failure. A donor cancelling does not.</li>
                <li><strong>Meals delivered:</strong> the quantity of completed donations recorded in meals. Kilograms, litres and items are shown separately and never converted; donations with no recorded quantity are counted above, not guessed.</li>
                <li><strong>Approval to acceptance:</strong> time from approval to the first acceptance, for donations whose timeline has both steps (older entries have none).</li>
                <li><strong>Distance:</strong> average stored distance of accepted matches.</li>
                <li><strong>Active donors / recipients:</strong> created a donation / accepted a donation in the last <?php echo (int)$a['accounts']['window_days']; ?> days.</li>
            </ul>
        </details>
    </div>
<?php page_footer(); ?>

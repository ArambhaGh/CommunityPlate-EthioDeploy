<?php
require_once '../config/database.php';
require_once '../config/session.php';
require_once '../config/helpers.php';
require_once '../config/recipient_auth.php';
require_once '../config/recipient_validation.php';
require_once '../includes/layout.php';
require_once '../src/Services/DonationFinder.php';
require_once '../src/Services/MatchingService.php';
require_once '../src/Services/DonationWorkflow.php';
require_once '../src/Services/Notifications.php';

$conn = getDbConnection();
$recipient = loadActiveRecipient($conn);
updateExpiredDonations($conn); // expire overdue donations first so every list below is current

$rid = (int)$recipient['id'];
$name = $recipient['organization_name'] ?: $recipient['display_name'];
$isVerified = (int)$recipient['is_verified'] === 1;
$hasLocation = $recipient['latitude'] !== null && $recipient['longitude'] !== null;
$ready = $isVerified && $hasLocation && (int)$recipient['capacity_meals'] >= 1;

// Donations this organisation has accepted and is carrying out.
$stmt = $conn->prepare(
    "SELECT d.*, don.business_name, don.address AS donor_address, don.phone AS donor_phone, p.scheduled_at, p.picked_up_at, p.delivered_at
     FROM matches m
     JOIN donations d ON d.id = m.donation_id
     JOIN donors don ON don.id = d.donor_id
     LEFT JOIN pickups p ON p.match_id = m.id
     WHERE m.recipient_id = ? AND m.status = 'accepted' AND d.lifecycle_status IN ('accepted', 'pickup_scheduled', 'picked_up', 'delivered')
     ORDER BY d.pickup_end_time"
);
$stmt->execute([$rid]);
$active = $stmt->fetchAll();

$stmt = $conn->prepare(
    "SELECT d.description, d.quantity, d.quantity_value, d.quantity_unit, don.business_name, p.delivered_at
     FROM matches m JOIN donations d ON d.id = m.donation_id JOIN donors don ON don.id = d.donor_id LEFT JOIN pickups p ON p.match_id = m.id
     WHERE m.recipient_id = ? AND m.status = 'accepted' AND d.lifecycle_status = 'completed' ORDER BY d.id DESC LIMIT 5"
);
$stmt->execute([$rid]);
$completed = $stmt->fetchAll();

$service = new MatchingService($conn);
$recommendations = $ready ? $service->recommendationsFor($recipient, 20) : [];
$nearby = (!$ready && $hasLocation) ? DonationFinder::nearby($conn, $recipient['latitude'], $recipient['longitude'], (float)$recipient['max_radius_km'], 30) : [];
$unlocated = $hasLocation ? DonationFinder::unlocatedCount($conn) : 0;
$notifications = notifications_recent($conn, 'recipient', $rid, 8);

$factorLabels = ['distance' => 'Distance', 'timeliness' => 'Timeliness', 'capacity' => 'Capacity', 'compatibility' => 'Food compatibility', 'reliability' => 'Reliability'];
$urgencyLabels = ['very_high' => 'Very high', 'high' => 'High', 'medium' => 'Medium', 'low' => 'Low'];

function post_button($action, $donationId, $label, $class = 'btn btn-small', $confirm = null)
{
    return '<form method="POST" action="action.php">' . csrf_field()
        . '<input type="hidden" name="donation_id" value="' . (int)$donationId . '"><input type="hidden" name="action" value="' . e($action) . '">'
        . '<button type="submit" class="' . e($class) . '"' . ($confirm ? ' onclick="return confirm(\'' . e($confirm) . '\')"' : '') . '>' . e($label) . '</button></form>';
}

$nav = ['Dashboard' => 'dashboard.php', 'My Profile' => 'profile.php', 'Leaderboard' => '../leaderboard.php', 'Logout' => 'logout.php'];
page_header('NGO Dashboard', $nav);
?>
    <div class="container dashboard">
        <div class="dashboard-header">
            <h2>Welcome, <?php echo e($name); ?></h2>
        </div>

        <?php echo render_flash(); ?>
        <?php if (!$isVerified): ?>
            <?php echo alert_html('info', 'Your organisation is awaiting administrator verification. You can browse nearby donations now; accepting them opens once you are verified.'); ?>
        <?php endif; ?>
        <?php if (!$hasLocation || (int)$recipient['capacity_meals'] < 1): ?>
            <?php echo alert_html('info', 'Please <a href="profile.php">complete your profile</a> (location and capacity) so donations can be matched to you.'); ?>
        <?php endif; ?>

        <div class="stats-grid">
            <div class="stat-card"><h3><?php echo $isVerified ? 'Verified' : 'Pending'; ?></h3><p>Verification</p></div>
            <div class="stat-card"><h3><?php echo (int)$recipient['capacity_meals']; ?></h3><p>Meals per pickup</p></div>
            <div class="stat-card"><h3><?php echo e(rtrim(rtrim(number_format((float)$recipient['max_radius_km'], 1, '.', ''), '0'), '.')); ?> km</h3><p>Pickup radius</p></div>
            <div class="stat-card"><h3><?php echo e(RECIPIENT_DIET_REQUIREMENTS[$recipient['diet_requirement']] ?? $recipient['diet_requirement']); ?></h3><p>Dietary requirement</p></div>
        </div>

        <?php echo render_notifications($notifications, 'action.php', '../'); ?>

        <h3>Your donations in progress</h3>
        <?php if (!$active): ?>
            <p>Nothing in progress. Accept a recommended donation below to get started.</p>
        <?php else: ?>
            <div class="donations-grid">
                <?php foreach ($active as $d): $state = $d['lifecycle_status'];
                    $minTs = max(time(), strtotime($d['pickup_start_time']));
                    $maxTs = min(strtotime($d['pickup_end_time']), strtotime(effectiveDeadline($d))); ?>
                    <div class="donation-card">
                        <h3><?php echo e($d['business_name']); ?></h3>
                        <p><?php echo lifecycleBadge($state); ?></p>
                        <p><?php echo e($d['description']); ?></p>
                        <p>
                            <?php if (formatQuantity($d) !== ''): ?><strong>Quantity:</strong> <?php echo e(formatQuantity($d)); ?><br><?php endif; ?>
                            <strong>Where:</strong> <?php echo e($d['donor_address']); ?><?php echo $d['donor_phone'] ? ' &middot; ' . e($d['donor_phone']) : ''; ?><br>
                            <strong>Collect between:</strong> <?php echo e(formatDate($d['pickup_start_time'])); ?> and <?php echo e(formatDate(effectiveDeadline($d))); ?>
                            <?php if ($d['scheduled_at']): ?><br><strong>Your pickup:</strong> <?php echo e(formatDate($d['scheduled_at'])); ?><?php endif; ?>
                        </p>
                        <div class="action-row">
                            <?php if (in_array($state, ['accepted', 'pickup_scheduled'], true) && $minTs <= $maxTs): ?>
                                <form method="POST" action="action.php"><?php echo csrf_field(); ?>
                                    <input type="hidden" name="donation_id" value="<?php echo (int)$d['id']; ?>"><input type="hidden" name="action" value="schedule">
                                    <label for="when-<?php echo (int)$d['id']; ?>" style="font-size:.85rem;"><?php echo $state === 'accepted' ? 'Pickup time' : 'Change pickup time'; ?></label>
                                    <input type="datetime-local" id="when-<?php echo (int)$d['id']; ?>" name="scheduled_at" required
                                           min="<?php echo date('Y-m-d\TH:i', $minTs); ?>" max="<?php echo date('Y-m-d\TH:i', $maxTs); ?>">
                                    <button type="submit" class="btn btn-small"><?php echo $state === 'accepted' ? 'Schedule pickup' : 'Reschedule'; ?></button>
                                </form>
                            <?php endif; ?>
                            <?php if ($state === 'pickup_scheduled') { echo post_button('picked_up', $d['id'], 'Mark as picked up', 'btn btn-small btn-success'); } ?>
                            <?php if ($state === 'picked_up') { echo post_button('delivered', $d['id'], 'Mark as delivered', 'btn btn-small btn-success'); } ?>
                            <?php if (in_array($state, ['accepted', 'pickup_scheduled'], true)) { echo post_button('withdraw', $d['id'], 'Withdraw', 'btn btn-small btn-danger', 'Withdraw from this donation? It goes back to other organisations and this counts against your reliability.'); } ?>
                        </div>
                        <?php if ($state === 'delivered'): ?><p style="color:#666;">Waiting for the donor to confirm (it completes automatically after <?php echo DonationWorkflow::AUTO_COMPLETE_HOURS; ?> hours).</p><?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <?php if ($ready): ?>
            <h3>Recommended for you</h3>
            <?php if (!$recommendations): ?>
                <p>No suitable donations within <?php echo e((float)$recipient['max_radius_km']); ?> km right now. Check back soon.</p>
            <?php else: ?>
                <p style="color:#666;">Ranked by how well each donation fits your organisation: distance, time left after travelling, your capacity, food category and your track record.</p>
                <div class="donations-grid">
                    <?php foreach ($recommendations as $item): $d = $item['donation']; ?>
                        <div class="donation-card">
                            <h3><?php echo e($d['business_name']); ?> <span class="score-pill" aria-label="Match score <?php echo e(number_format($item['score'], 0)); ?> percent"><?php echo e(number_format($item['score'], 0)); ?>%</span></h3>
                            <p style="color:#666;margin:0;">Ranked #<?php echo (int)$item['field_rank']; ?> of <?php echo (int)$item['field_size']; ?> eligible organisation<?php echo $item['field_size'] === 1 ? '' : 's'; ?></p>
                            <p><strong><?php echo e(number_format($item['distance_km'], 1)); ?> km away</strong> &middot; Urgency: <strong><?php echo e($urgencyLabels[$item['donation_summary']['urgency']] ?? ''); ?></strong></p>
                            <p><?php echo e($d['description']); ?></p>
                            <p>
                                <?php if (formatQuantity($d) !== ''): ?><strong>Quantity:</strong> <?php echo e(formatQuantity($d)); ?><?php endif; ?>
                                <?php echo donationExtraDetailsHtml($d); ?>
                                <br><strong>Available until:</strong> <?php echo e(formatDate(effectiveDeadline($d))); ?>
                            </p>
                            <p style="margin-bottom:.2rem;"><strong>Recommended because:</strong></p>
                            <ul style="margin:0;padding-left:1.1rem;">
                                <?php foreach ($item['reasons'] as $reason): ?><li>✓ <?php echo e($reason); ?></li><?php endforeach; ?>
                            </ul>
                            <details style="margin-top:.4rem;"><summary>How this score was calculated</summary>
                                <table class="data-table" style="margin-top:.4rem;"><thead><tr><th>Factor</th><th>Score</th><th>Weight</th><th>Points</th></tr></thead><tbody>
                                    <?php foreach ($item['factors'] as $fname => $f): ?>
                                        <tr><td><?php echo e($factorLabels[$fname] ?? $fname); ?></td><td><?php echo e(number_format($f['value'] * 100, 0)); ?>%</td><td><?php echo e(number_format($f['weight'] * 100, 0)); ?>%</td><td><?php echo e(number_format($f['points'], 1)); ?></td></tr>
                                    <?php endforeach; ?>
                                </tbody></table>
                            </details>
                            <div class="action-row">
                                <?php if ($item['can_accept']): ?>
                                    <?php echo post_button('accept', $d['id'], 'Accept donation', 'btn btn-small btn-success', 'Accept this donation? You will need to schedule a pickup before ' . formatDate(effectiveDeadline($d)) . '.'); ?>
                                <?php else: ?>
                                    <span style="color:#a33;">Needs a capacity of <?php echo e(rtrim(rtrim(number_format($item['quantity_meals'], 2, '.', ''), '0'), '.')); ?> meals (yours: <?php echo (int)$recipient['capacity_meals']; ?>). <a href="profile.php">Update capacity</a></span>
                                <?php endif; ?>
                                <?php echo post_button('decline', $d['id'], 'Not interested', 'btn btn-small btn-secondary'); ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        <?php else: ?>
            <h3>Available donations near you</h3>
            <?php if (!$hasLocation): ?>
                <p>Set your location in your profile to see donations in your area.</p>
            <?php elseif (!$nearby): ?>
                <p>No available donations within <?php echo e((float)$recipient['max_radius_km']); ?> km right now.</p>
            <?php else: ?>
                <p style="color:#666;">Sorted by distance. Personalised recommendations and the Accept button appear once your organisation is verified.</p>
                <div class="donations-grid">
                    <?php foreach ($nearby as $donation): ?>
                        <div class="donation-card">
                            <h3><?php echo e($donation['business_name']); ?></h3>
                            <p><strong><?php echo e(number_format($donation['distance_km'], 1)); ?> km away</strong></p>
                            <p><?php echo e($donation['description']); ?></p>
                            <p>
                                <?php if (formatQuantity($donation) !== ''): ?><strong>Quantity:</strong> <?php echo e(formatQuantity($donation)); ?><?php endif; ?>
                                <?php echo donationExtraDetailsHtml($donation); ?>
                                <br><strong>Available until:</strong> <?php echo e(formatDate(effectiveDeadline($donation))); ?>
                            </p>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        <?php endif; ?>
        <?php if ($unlocated > 0): ?>
            <p style="color: #666; margin-top: 1rem;"><?php echo (int)$unlocated; ?> available donation(s) have no location yet and cannot be shown by distance.</p>
        <?php endif; ?>

        <?php if ($completed): ?>
            <h3>Recently completed</h3>
            <ul>
                <?php foreach ($completed as $c): ?>
                    <li><?php echo e($c['business_name']); ?>: <?php echo e($c['description']); ?><?php echo formatQuantity($c) !== '' ? ' (' . e(formatQuantity($c)) . ')' : ''; ?></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </div>
<?php page_footer(); ?>

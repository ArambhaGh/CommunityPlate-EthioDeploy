<?php
require_once '../config/database.php';
require_once '../config/session.php';
require_once '../config/helpers.php';
require_once '../includes/layout.php';

requireAdminLogin();
$conn = getDbConnection();

$recipients = $conn->query(
    "SELECT id, COALESCE(organization_name, display_name) AS name, email, latitude, capacity_meals, max_radius_km,
            diet_requirement, is_verified, is_active, created_at
     FROM recipients
     ORDER BY is_verified ASC, created_at DESC"
)->fetchAll();

$messages = [
    'verify' => ['success', 'Organisation verified.'],
    'unverify' => ['success', 'Verification removed.'],
    'activate' => ['success', 'Account activated.'],
    'deactivate' => ['success', 'Account deactivated. It can no longer log in.'],
    'incomplete' => ['error', 'Not verified: the organisation has not set a location and capacity yet.'],
    'nochange' => ['info', 'Nothing to change.'],
];
$msg = isset($_GET['msg'], $messages[$_GET['msg']]) ? $messages[$_GET['msg']] : null;

page_header('Recipients', [
    'Dashboard' => 'dashboard.php', 'All Donations' => 'donations.php', 'Donors' => 'donors.php',
    'Recipients' => 'recipients.php', 'Analytics' => 'analytics.php', 'Flags' => 'flags.php', 'Logout' => 'logout.php',
]);

function recipient_action_form($id, $action, $label, $class = 'btn btn-small')
{
    return '<form method="POST" action="update_recipient.php" style="display:inline;">' . csrf_field()
        . '<input type="hidden" name="recipient_id" value="' . (int)$id . '">'
        . '<input type="hidden" name="action" value="' . e($action) . '">'
        . '<button type="submit" class="' . e($class) . '">' . e($label) . '</button></form> ';
}
?>
    <div class="container dashboard">
        <div class="dashboard-header"><h2>Recipient Organisations</h2></div>
        <?php if ($msg) { echo alert_html($msg[0], e($msg[1])); } ?>
        <?php if (!$recipients): ?>
            <p>No organisations have registered yet.</p>
        <?php else: ?>
            <div style="overflow-x: auto;">
            <table class="data-table">
                <thead>
                    <tr><th>Organisation</th><th>Email</th><th>Location</th><th>Capacity</th><th>Radius</th><th>Diet</th><th>Status</th><th>Actions</th></tr>
                </thead>
                <tbody>
                <?php foreach ($recipients as $r): ?>
                    <tr>
                        <td><?php echo e($r['name']); ?></td>
                        <td><?php echo e($r['email']); ?></td>
                        <td><?php echo $r['latitude'] !== null ? 'Set' : 'Missing'; ?></td>
                        <td><?php echo (int)$r['capacity_meals']; ?> meals</td>
                        <td><?php echo e(rtrim(rtrim(number_format((float)$r['max_radius_km'], 1, '.', ''), '0'), '.')); ?> km</td>
                        <td><?php echo e($r['diet_requirement']); ?></td>
                        <td>
                            <?php echo (int)$r['is_verified'] ? 'Verified' : 'Unverified'; ?>,
                            <?php echo (int)$r['is_active'] ? 'active' : 'deactivated'; ?>
                        </td>
                        <td>
                            <?php
                            echo (int)$r['is_verified']
                                ? recipient_action_form($r['id'], 'unverify', 'Unverify', 'btn btn-small btn-secondary')
                                : recipient_action_form($r['id'], 'verify', 'Verify', 'btn btn-small btn-success');
                            echo (int)$r['is_active']
                                ? recipient_action_form($r['id'], 'deactivate', 'Deactivate', 'btn btn-small btn-danger')
                                : recipient_action_form($r['id'], 'activate', 'Activate');
                            ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
        <?php endif; ?>
    </div>
<?php page_footer(); ?>

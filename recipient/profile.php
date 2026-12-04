<?php
require_once '../config/database.php';
require_once '../config/session.php';
require_once '../config/audit.php';
require_once '../config/recipient_auth.php';
require_once '../includes/recipient_fields.php';

$conn = getDbConnection();
$recipient = loadActiveRecipient($conn);
$categories = $conn->query("SELECT id, name FROM food_categories WHERE is_active = 1 ORDER BY id")->fetchAll();
$categoryIds = array_map('intval', array_column($categories, 'id'));

$errors = [];
$success = '';
// Start from what is stored; after a failed submit show what the user typed instead.
$values = $recipient;
$values['organization_name'] = $recipient['organization_name'] ?: $recipient['display_name'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_require();
    [$data, $errors] = validate_recipient_profile($_POST, $categoryIds);

    if (!$errors) {
        $stmt = $conn->prepare(
            "UPDATE recipients SET display_name = ?, organization_name = ?, phone = ?, address = ?, latitude = ?, longitude = ?,
                capacity_meals = ?, max_radius_km = ?, diet_requirement = ?, requires_nut_free = ?, requires_dairy_free = ?,
                preferred_category_id = ?
             WHERE id = ?"
        );
        $stmt->execute([
            substr($data['organization_name'], 0, 100), $data['organization_name'], $data['phone'], $data['address'],
            $data['latitude'], $data['longitude'], $data['capacity_meals'], $data['max_radius_km'], $data['diet_requirement'],
            $data['requires_nut_free'], $data['requires_dairy_free'], $data['preferred_category_id'], $recipient['id'],
        ]);
        audit_log('recipient.profile_update', 'recipient', (int)$recipient['id']);
        $success = 'Profile saved.';
        $values = array_merge($values, $data);
    } else {
        $values = array_merge($values, array_map(function ($v) { return is_string($v) ? $v : ''; }, $_POST));
    }
}

$nav = ['Dashboard' => 'dashboard.php', 'My Profile' => 'profile.php', 'Leaderboard' => '../leaderboard.php', 'Logout' => 'logout.php'];
page_header('Organisation Profile', $nav, '../', location_picker_head());
?>
    <div class="form-container">
        <h2>Organisation Profile</h2>
        <p style="text-align: center; color: #666;"><?php echo e($recipient['email']); ?></p>
        <?php foreach ($errors as $message): echo alert_html('error', e($message)); endforeach; ?>
        <?php if ($success) { echo alert_html('success', e($success)); } ?>
        <form method="POST" action="profile.php"><?php echo csrf_field(); ?>
            <?php render_recipient_profile_fields($values, $categories); ?>
            <button type="submit" class="btn">Save Profile</button>
        </form>
    </div>
<?php echo location_picker_scripts('../'); page_footer(); ?>

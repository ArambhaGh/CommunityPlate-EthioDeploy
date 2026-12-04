<?php
require_once '../config/database.php';
require_once '../config/session.php';
require_once '../config/audit.php';
require_once '../includes/recipient_fields.php';

if (isRecipientLoggedIn()) {
    redirect_to('recipient/dashboard.php');
}

$conn = getDbConnection();
$categories = $conn->query("SELECT id, name FROM food_categories WHERE is_active = 1 ORDER BY id")->fetchAll();
$categoryIds = array_map('intval', array_column($categories, 'id'));

$errors = [];
$success = '';
$old = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_require();
    $old = array_map(function ($v) { return is_string($v) ? $v : ''; }, $_POST);

    [$data, $errors] = validate_recipient_profile($_POST, $categoryIds);

    $email = trim($old['email'] ?? '');
    $password = $old['password'] ?? '';
    if (!is_valid_email($email)) {
        $errors[] = 'Please enter a valid email address.';
    }
    if (strlen($password) < 8) {
        $errors[] = 'Password must be at least 8 characters long.';
    } elseif ($password !== ($old['confirm_password'] ?? '')) {
        $errors[] = 'Passwords do not match.';
    }

    if (!$errors) {
        try {
            $stmt = $conn->prepare(
                "INSERT INTO recipients (display_name, email, password_hash, organization_name, phone, address,
                    latitude, longitude, capacity_meals, max_radius_km, diet_requirement,
                    requires_nut_free, requires_dairy_free, preferred_category_id)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            $stmt->execute([
                substr($data['organization_name'], 0, 100), $email, password_hash($password, PASSWORD_DEFAULT),
                $data['organization_name'], $data['phone'], $data['address'],
                $data['latitude'], $data['longitude'], $data['capacity_meals'], $data['max_radius_km'],
                $data['diet_requirement'], $data['requires_nut_free'], $data['requires_dairy_free'],
                $data['preferred_category_id'],
            ]);
            audit_log('recipient.register', 'recipient', (int)$conn->lastInsertId());
            $success = 'Registration successful! An administrator will verify your organisation. You can log in now.';
            $old = [];
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') { // duplicate email (UNIQUE constraint)
                $errors[] = 'Email already registered. Please login instead.';
            } else {
                throw $e;
            }
        }
    }
}

page_header('NGO Registration', ['Home' => '../index.php', 'Leaderboard' => '../leaderboard.php', 'Login' => 'login.php'], '../', location_picker_head());
?>
    <div class="form-container">
        <h2>Register Your Organisation</h2>
        <p style="text-align: center; color: #666;">Tell us where you are and what you can take, so we can recommend the best donations.</p>
        <?php foreach ($errors as $message): echo alert_html('error', e($message)); endforeach; ?>
        <?php if ($success) { echo alert_html('success', e($success)); } ?>
        <form method="POST" action="register.php"><?php echo csrf_field(); ?>
            <div class="form-group">
                <label for="email">Contact Email *</label>
                <input type="email" id="email" name="email" required maxlength="255" value="<?php echo e($old['email'] ?? ''); ?>">
            </div>
            <?php render_recipient_profile_fields($old, $categories); ?>
            <div class="form-group">
                <label for="password">Password * (at least 8 characters)</label>
                <input type="password" id="password" name="password" required minlength="8" autocomplete="new-password">
            </div>
            <div class="form-group">
                <label for="confirm_password">Confirm Password *</label>
                <input type="password" id="confirm_password" name="confirm_password" required minlength="8" autocomplete="new-password">
            </div>
            <button type="submit" class="btn">Register</button>
        </form>
        <p style="text-align: center; margin-top: 1rem;">Already registered? <a href="login.php">Login here</a></p>
    </div>
<?php echo location_picker_scripts('../'); page_footer(); ?>

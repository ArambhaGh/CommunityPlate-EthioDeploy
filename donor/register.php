<?php
require_once '../config/database.php';
require_once '../config/session.php';
require_once '../config/validation.php';
require_once '../config/audit.php';
require_once '../includes/location_picker.php';

$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_require();

    $businessName = post_string('business_name');
    $email = post_string('contact_email');
    $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
    $confirmPassword = is_string($_POST['confirm_password'] ?? null) ? $_POST['confirm_password'] : '';
    $address = post_string('address');
    $phone = post_string('phone');
    [$latitude, $longitude, $coordinateError] = parse_coordinates($_POST['latitude'] ?? '', $_POST['longitude'] ?? '');

    if ($businessName === '' || $email === '' || $password === '' || $address === '') {
        $error = 'Please fill in all required fields.';
    } elseif (strlen($businessName) > 255 || strlen($address) > 1000) {
        $error = 'Business name or address is too long.';
    } elseif (!is_valid_email($email)) {
        $error = 'Please enter a valid email address.';
    } elseif ($phone !== '' && !preg_match('/^[0-9+\-\s()]{7,20}$/', $phone)) {
        $error = 'Please enter a valid phone number.';
    } elseif ($coordinateError !== null) {
        $error = $coordinateError;
    } elseif ($password !== $confirmPassword) {
        $error = 'Passwords do not match.';
    } elseif (strlen($password) < 8) {
        $error = 'Password must be at least 8 characters long.';
    } else {
        $conn = getDbConnection();

        $stmt = $conn->prepare("SELECT id FROM donors WHERE contact_email = ?");
        $stmt->execute([$email]);

        if ($stmt->fetch()) {
            $error = 'Email already registered. Please login instead.';
        } else {
            $passwordHash = password_hash($password, PASSWORD_DEFAULT);

            $stmt = $conn->prepare(
                "INSERT INTO donors (business_name, contact_email, password_hash, address, phone, latitude, longitude)
                 VALUES (?, ?, ?, ?, ?, ?, ?)"
            );
            $stmt->execute([$businessName, $email, $passwordHash, $address, $phone, $latitude, $longitude]);
            audit_log('donor.register', 'donor', (int)$conn->lastInsertId());
            $success = 'Registration successful! You can now login.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Donor Registration - Community Plate</title>
    <link rel="stylesheet" href="../css/style.css">
    <?php echo location_picker_head(); ?>
</head>
<body>
    <header>
        <div class="container">
            <h1>🍽️ Community Plate</h1>
            <nav>
                <ul>
                    <li><a href="../index.php">Home</a></li>
                    <li><a href="../leaderboard.php">Leaderboard</a></li>
                    <li><a href="login.php">Login</a></li>
                </ul>
            </nav>
        </div>
    </header>

    <div class="form-container">
        <h2>Become a Donor</h2>
        <p style="text-align: center; color: #666;">Join our community of businesses making a difference!</p>
        
        <?php if ($error): ?>
            <div class="alert alert-error"><?php echo $error; ?></div>
        <?php endif; ?>
        
        <?php if ($success): ?>
            <div class="alert alert-success"><?php echo $success; ?></div>
        <?php endif; ?>
        
        <form method="POST" action="register.php"><?php echo csrf_field(); ?>
            <div class="form-group">
                <label for="business_name">Business Name *</label>
                <input type="text" id="business_name" name="business_name" required>
            </div>
            
            <div class="form-group">
                <label for="contact_email">Contact Email *</label>
                <input type="email" id="contact_email" name="contact_email" required>
            </div>
            
            <div class="form-group">
                <label for="phone">Phone Number</label>
                <input type="tel" id="phone" name="phone">
            </div>
            
            <div class="form-group">
                <label for="address">Business Address *</label>
                <textarea id="address" name="address" required></textarea>
            </div>
            
            <?php echo render_location_picker($_POST['latitude'] ?? '', $_POST['longitude'] ?? ''); ?>
            <div class="form-group">
                <label for="password">Password *</label>
                <input type="password" id="password" name="password" required>
            </div>
            
            <div class="form-group">
                <label for="confirm_password">Confirm Password *</label>
                <input type="password" id="confirm_password" name="confirm_password" required>
            </div>
            
            <button type="submit" class="btn">Register</button>
        </form>
        
        <p style="text-align: center; margin-top: 1rem;">
            Already have an account? <a href="login.php">Login here</a>
        </p>
    </div>

    <footer>
        <div class="container">
            <p>&copy; 2025 Community Plate. Reducing food waste, one meal at a time.</p>
        </div>
    </footer>
    <?php echo location_picker_scripts('../'); ?>
</body>
</html>

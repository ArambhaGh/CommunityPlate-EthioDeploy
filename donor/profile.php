<?php
require_once '../config/database.php';
require_once '../config/session.php';
require_once '../config/validation.php';
require_once '../config/audit.php';
require_once '../includes/layout.php';
require_once '../includes/location_picker.php';

requireDonorLogin();
$conn = getDbConnection();
$donorId = getDonorId();

$stmt = $conn->prepare('SELECT business_name, contact_email, address, phone, latitude, longitude FROM donors WHERE id = ?');
$stmt->execute([$donorId]);
$donor = $stmt->fetch();

$errors = [];
$success = '';
$values = $donor;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_require();
    $businessName = post_string('business_name');
    $address = post_string('address');
    $phone = post_string('phone');
    [$latitude, $longitude, $coordinateError] = parse_coordinates($_POST['latitude'] ?? '', $_POST['longitude'] ?? '');

    if ($businessName === '' || strlen($businessName) > 255) {
        $errors[] = 'Please enter your business name (up to 255 characters).';
    }
    if ($address === '' || strlen($address) > 1000) {
        $errors[] = 'Please enter your address (up to 1000 characters).';
    }
    if ($phone !== '' && !preg_match('/^[0-9+\-\s()]{7,20}$/', $phone)) {
        $errors[] = 'Please enter a valid phone number.';
    }
    if ($coordinateError !== null) {
        $errors[] = $coordinateError;
    }

    $values = array_merge($values, ['business_name' => $businessName, 'address' => $address, 'phone' => $phone,
        'latitude' => $_POST['latitude'] ?? '', 'longitude' => $_POST['longitude'] ?? '']);

    if (!$errors) {
        $stmt = $conn->prepare('UPDATE donors SET business_name = ?, address = ?, phone = ?, latitude = ?, longitude = ? WHERE id = ?');
        $stmt->execute([$businessName, $address, $phone, $latitude, $longitude, $donorId]);
        audit_log('donor.profile_update', 'donor', $donorId);
        $success = 'Profile saved.';
    }
}

$nav = ['Dashboard' => 'dashboard.php', 'New Donation' => 'new_donation.php', 'Profile' => 'profile.php', 'Leaderboard' => '../leaderboard.php', 'Logout' => 'logout.php'];
page_header('Donor Profile', $nav, '../', location_picker_head());
?>
    <div class="form-container">
        <h2>Your Profile</h2>
        <p style="text-align: center; color: #666;"><?php echo e($donor['contact_email']); ?></p>
        <?php if ($donor['latitude'] === null && !$success): ?>
            <?php echo alert_html('info', 'Add your location so nearby organisations can be matched to your donations.'); ?>
        <?php endif; ?>
        <?php foreach ($errors as $message): echo alert_html('error', e($message)); endforeach; ?>
        <?php if ($success) { echo alert_html('success', e($success)); } ?>
        <form method="POST" action="profile.php"><?php echo csrf_field(); ?>
            <div class="form-group">
                <label for="business_name">Business Name *</label>
                <input type="text" id="business_name" name="business_name" required maxlength="255" value="<?php echo e($values['business_name']); ?>">
            </div>
            <div class="form-group">
                <label for="phone">Phone Number</label>
                <input type="tel" id="phone" name="phone" maxlength="20" value="<?php echo e($values['phone']); ?>">
            </div>
            <div class="form-group">
                <label for="address">Business Address *</label>
                <textarea id="address" name="address" required maxlength="1000"><?php echo e($values['address']); ?></textarea>
            </div>
            <?php echo render_location_picker($values['latitude'] ?? '', $values['longitude'] ?? ''); ?>
            <button type="submit" class="btn">Save Profile</button>
        </form>
    </div>
<?php echo location_picker_scripts('../'); page_footer(); ?>

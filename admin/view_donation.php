<?php
require_once '../config/database.php';
require_once '../config/session.php';
require_once '../config/helpers.php';

requireAdminLogin();

$donationId = isset($_GET['id']) ? intval($_GET['id']) : 0;

$conn = getDbConnection();

$sql = "SELECT d.*, fc.name AS category_name, don.business_name, don.contact_email, don.address as donor_address
        FROM donations d
        JOIN donors don ON d.donor_id = don.id
        LEFT JOIN food_categories fc ON d.food_category_id = fc.id
        WHERE d.id = ?";
$stmt = $conn->prepare($sql);
$stmt->execute([$donationId]);
$donation = $stmt->fetch();

if (!$donation) {
    header('Location: dashboard.php');
    exit();
}

require_once '../src/Services/MatchingService.php';
require_once '../includes/match_results.php';
require_once '../includes/fulfilment_panel.php';
$matchResult = (new MatchingService($conn))->rankDonation((int)$donation['id'], true);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>View Donation - Community Plate Admin</title>
    <link rel="stylesheet" href="../css/style.css">
</head>
<body>
    <header>
        <div class="container">
            <h1>🍽️ Community Plate - Admin</h1>
            <nav>
                <ul>
                    <li><a href="dashboard.php">Dashboard</a></li>
                    <li><a href="donations.php">All Donations</a></li>
                    <li><a href="logout.php">Logout</a></li>
                </ul>
            </nav>
        </div>
    </header>

    <div class="container dashboard">
        <h2>Donation Details</h2>
        
        <div class="donation-card" style="max-width: 800px; margin: 2rem auto;">
            <?php echo lifecycleBadge($donation['lifecycle_status']); ?>
            
            <h3><?php echo sanitize($donation['business_name']); ?></h3>
            <p><strong>Contact:</strong> <?php echo sanitize($donation['contact_email']); ?></p>
            <p><strong>Address:</strong> <?php echo sanitize($donation['donor_address']); ?></p>
            
            <div class="description">
                <strong>Food:</strong> <?php echo sanitize($donation['description']); ?>
                <?php if (formatQuantity($donation) !== ''): ?>
                    <br><strong>Quantity:</strong> <?php echo sanitize(formatQuantity($donation)); ?>
                <?php endif; ?>
                <?php echo donationExtraDetailsHtml($donation); ?>
            </div>
            
            <?php 
            $dietaryLabels = getDietaryLabels($donation);
            if (!empty($dietaryLabels)):
            ?>
            <div class="dietary-tags">
                <?php foreach ($dietaryLabels as $label): ?>
                    <span class="dietary-tag"><?php echo $label; ?></span>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
            
            <div class="details">
                <p>🕐 <strong>Pickup Window:</strong><br>
                    <?php echo formatDate($donation['pickup_start_time']); ?> to<br>
                    <?php echo formatDate($donation['pickup_end_time']); ?>
                </p>
                <?php if ($donation['pickup_instructions']): ?>
                    <p>📝 <strong>Instructions:</strong> <?php echo sanitize($donation['pickup_instructions']); ?></p>
                <?php endif; ?>
            </div>
            
            <?php echo render_flash(); ?>
            <h3 style="margin-top: 2rem;">Progress</h3>
            <?php echo render_fulfilment_panel($conn, $donation, 'admin', 'donation_action.php'); ?>

            <h3 style="margin-top: 2rem;">Recommended recipients</h3>
            <?php echo render_match_results($matchResult, true); ?>

            <div style="margin-top: 2rem;">
                <?php if ($donation['status'] === 'pending'): ?>
                    <form method="POST" action="approve_donation.php" style="display: inline;"><?php echo csrf_field(); ?>
                        <input type="hidden" name="donation_id" value="<?php echo $donation['id']; ?>">
                        <button type="submit" class="btn btn-success">Approve</button>
                    </form>
                    <form method="POST" action="deny_donation.php" style="display: inline;"><?php echo csrf_field(); ?>
                        <input type="hidden" name="donation_id" value="<?php echo $donation['id']; ?>">
                        <button type="submit" class="btn btn-danger">Deny</button>
                    </form>
                <?php endif; ?>
                <a href="dashboard.php" class="btn btn-secondary">Back to Dashboard</a>
            </div>
        </div>
    </div>

    <footer>
        <div class="container">
            <p>&copy; 2025 Community Plate. Reducing food waste, one meal at a time.</p>
        </div>
    </footer>
</body>
</html>

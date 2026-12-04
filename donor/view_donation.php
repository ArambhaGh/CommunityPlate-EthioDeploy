<?php
require_once '../config/database.php';
require_once '../config/session.php';
require_once '../config/helpers.php';

requireDonorLogin();

$donationId = isset($_GET['id']) ? intval($_GET['id']) : 0;
$donorId = getDonorId();

$conn = getDbConnection();

$sql = "SELECT d.*, fc.name AS category_name, don.business_name FROM donations d
        JOIN donors don ON d.donor_id = don.id
        LEFT JOIN food_categories fc ON d.food_category_id = fc.id
        WHERE d.id = ? AND d.donor_id = ?";
$stmt = $conn->prepare($sql);
$stmt->execute([$donationId, $donorId]);
$donation = $stmt->fetch();

if (!$donation) {
    header('Location: dashboard.php');
    exit();
}

$reservationsSql = "SELECT r.*, rec.display_name, rec.email FROM reservations r
                    JOIN recipients rec ON r.recipient_id = rec.id
                    WHERE r.donation_id = ?
                    ORDER BY r.created_at DESC";
$stmt = $conn->prepare($reservationsSql);
$stmt->execute([$donationId]);
$reservations = $stmt->fetchAll();

$feedbackSql = "SELECT f.*, rec.display_name FROM feedback f
                JOIN recipients rec ON f.recipient_id = rec.id
                WHERE f.donation_id = ?
                ORDER BY f.created_at DESC";
$stmt = $conn->prepare($feedbackSql);
$stmt->execute([$donationId]);
$feedback = $stmt->fetchAll();

require_once '../src/Services/MatchingService.php';
require_once '../includes/match_results.php';
require_once '../includes/fulfilment_panel.php';
$matchResult = (new MatchingService($conn))->rankDonation((int)$donation['id'], false);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Donation Details - Community Plate</title>
    <link rel="stylesheet" href="../css/style.css">
</head>
<body>
    <header>
        <div class="container">
            <h1>🍽️ Community Plate</h1>
            <nav>
                <ul>
                    <li><a href="dashboard.php">Dashboard</a></li>
                    <li><a href="new_donation.php">New Donation</a></li>
                    <li><a href="profile.php">Profile</a></li>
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
            
            <?php if ($donation['average_rating'] > 0): ?>
                <div class="rating">
                    <?php 
                    $fullStars = floor($donation['average_rating']);
                    for ($i = 0; $i < $fullStars; $i++) echo '⭐';
                    echo ' ' . number_format($donation['average_rating'], 1) . ' (' . $donation['total_ratings'] . ' reviews)';
                    ?>
                </div>
            <?php endif; ?>
            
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
                <?php if ($donation['is_recurring']): ?>
                    <p>🔄 <strong>Recurring:</strong> <?php echo ucfirst($donation['recurrence_pattern']); ?></p>
                <?php endif; ?>
            </div>
        </div>

        <h3>Reservations (<?php echo count($reservations); ?>)</h3>
        <?php if (count($reservations) > 0): ?>
            <div class="data-table">
                <table>
                    <thead>
                        <tr>
                            <th>Recipient</th>
                            <th>Portion Size</th>
                            <th>Reserved Date</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($reservations as $res): ?>
                            <tr>
                                <td><?php echo sanitize($res['display_name']); ?></td>
                                <td><?php echo sanitize($res['portion_size']); ?></td>
                                <td><?php echo formatDate($res['created_at']); ?></td>
                                <td>
                                    <span class="status <?php echo $res['status'] === 'picked_up' ? 'available' : ($res['status'] === 'reserved' ? 'pending' : 'expired'); ?>">
                                        <?php echo ucfirst(str_replace('_', ' ', $res['status'])); ?>
                                    </span>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php else: ?>
            <p>No reservations yet.</p>
        <?php endif; ?>

        <?php echo render_flash(); ?>
        <h3>Progress</h3>
        <?php echo render_fulfilment_panel($conn, $donation, 'donor', 'action.php'); ?>

        <h3>Recommended recipients</h3>
        <p style="color: #666;">The organisations that fit this donation best right now, ranked by distance, time left, capacity, food fit and track record.</p>
        <?php echo render_match_results($matchResult, false, 5); ?>

        <h3>Feedback & Ratings</h3>
        <?php if (count($feedback) > 0): ?>
            <?php foreach ($feedback as $fb): ?>
                <div class="donation-card" style="max-width: 800px; margin: 1rem auto;">
                    <div class="rating">
                        <?php for ($i = 0; $i < $fb['rating']; $i++) echo '⭐'; ?>
                    </div>
                    <p><strong><?php echo sanitize($fb['display_name']); ?></strong> - <?php echo formatDate($fb['created_at']); ?></p>
                    <?php if ($fb['comment']): ?>
                        <p><?php echo sanitize($fb['comment']); ?></p>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        <?php else: ?>
            <p>No feedback yet.</p>
        <?php endif; ?>
    </div>

    <footer>
        <div class="container">
            <p>&copy; 2025 Community Plate. Reducing food waste, one meal at a time.</p>
        </div>
    </footer>
</body>
</html>

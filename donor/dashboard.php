<?php
require_once '../config/database.php';
require_once '../config/session.php';
require_once '../config/helpers.php';

requireDonorLogin();

$conn = getDbConnection();
$donorId = getDonorId();

// --- 1. GET DONOR DETAILS ---
$sql = "SELECT business_name, contact_email, address, latitude FROM donors WHERE id = ?";
$stmt = $conn->prepare($sql);
$stmt->execute([$donorId]);
$donor = $stmt->fetch();

// --- 2. GET TOTAL DONATIONS STAT ---
// Real totals: only donations that reached people (completed) count as delivered.
$stmt = $conn->prepare("SELECT COUNT(*) AS completed,
        COALESCE(SUM(CASE WHEN quantity_unit = 'meals' THEN quantity_value ELSE 0 END), 0) AS meals,
        SUM(quantity_value IS NULL) AS no_quantity
        FROM donations WHERE donor_id = ? AND lifecycle_status = 'completed'");
$stmt->execute([$donorId]);
$impact = $stmt->fetch();
$completedDonations = (int)$impact['completed'];
$mealsDelivered = (float)$impact['meals'];
$completedWithoutQuantity = (int)$impact['no_quantity'];

// --- 3. GET THIS MONTH STAT ---
$thisMonthSql = "SELECT COUNT(*) as total FROM donations 
                 WHERE donor_id = ? AND lifecycle_status NOT IN ('created', 'rejected') 
                 AND MONTH(created_at) = MONTH(CURRENT_DATE()) 
                 AND YEAR(created_at) = YEAR(CURRENT_DATE())";
$stmt = $conn->prepare($thisMonthSql);
$stmt->execute([$donorId]);
$thisMonthDonations = $stmt->fetch()['total'];


// --- 5. GET RECENT DONATIONS FOR TABLE ---
$donationsSql = "SELECT * FROM donations WHERE donor_id = ? ORDER BY created_at DESC LIMIT 20";
$stmt = $conn->prepare($donationsSql);
$stmt->execute([$donorId]);
$donations = $stmt->fetchAll();
require_once '../src/Services/Notifications.php';
updateExpiredDonations($conn);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Donor Dashboard - Community Plate</title>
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
                <li><a href="../leaderboard.php">Leaderboard</a></li>
                <li><a href="logout.php">Logout</a></li>
            </ul>
        </nav>
    </div>
</header>

<div class="container dashboard">
    <div class="dashboard-header">
        <div>
            <h2><?php echo sanitize($donor['business_name']); ?></h2>
            <p><?php echo sanitize($donor['contact_email']); ?></p>
        </div>
        <?php if ($donor['latitude'] === null): ?>
            <div class="alert alert-info" role="status">Add your location in your <a href="profile.php">profile</a> so nearby organisations can be matched to your donations.</div>
        <?php endif; ?>
        <a href="new_donation.php" class="btn">+ List New Donation</a>
    </div>

    <?php echo render_flash(); ?>
    <?php echo render_notifications(notifications_recent($conn, 'donor', (int)getDonorId(), 6), 'action.php', '../'); ?>

    <h3>Your Impact</h3>
    <div class="stats-grid">
        <div class="stat-card">
            <h3><?php echo $completedDonations; ?></h3>
            <p>Completed Donations</p>
        </div>
        <div class="stat-card">
            <h3><?php echo $thisMonthDonations; ?></h3>
            <p>Donations This Month</p>
        </div>
        <div class="stat-card">
            <h3><?php echo sanitize(rtrim(rtrim(number_format($mealsDelivered, 2, '.', ''), '0'), '.') ?: '0'); ?></h3>
            <p>Meals Delivered<?php echo $completedWithoutQuantity > 0 ? ' <small>(' . $completedWithoutQuantity . ' completed donation' . ($completedWithoutQuantity === 1 ? ' has' : 's have') . ' no quantity recorded)</small>' : ''; ?></p>
        </div>
    </div>

    <h3>Your Recent Donations</h3>

    <?php if (count($donations) > 0): ?>
        <div class="data-table">
            <table>
                <thead>
                <tr>
                    <th>Date Submitted</th>
                    <th>Description</th>
                    <th>Pickup Time</th>
                    <th>Status</th>
                    <th>Actions</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($donations as $donation): ?>
                    <tr>
                        <td><?php echo formatDate($donation['created_at']); ?></td>
                        <td><?php echo sanitize(substr($donation['description'], 0, 50)) . (strlen($donation['description']) > 50 ? '...' : ''); ?></td>
                        <td><?php echo formatDate($donation['pickup_start_time']); ?></td>
                        <td>
                            <?php echo lifecycleBadge($donation['lifecycle_status']); ?>
                        </td>
                        <td class="action-buttons">
                            <a href="view_donation.php?id=<?php echo $donation['id']; ?>" class="btn btn-small">View Details</a>
                            <?php if ($donation['status'] === 'pending'): ?>
                                <form method="POST" action="delete_donation.php" style="display: inline;"><?php echo csrf_field(); ?>
                                    <input type="hidden" name="donation_id" value="<?php echo $donation['id']; ?>">
                                    <button type="submit" class="btn btn-small btn-danger" onclick="return confirm('Delete this donation?')">Delete</button>
                                </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php else: ?>
        <p>You haven't made any donations yet. <a href="new_donation.php">Create your first donation!</a></p>
    <?php endif; ?>
</div>

<footer>
    <div class="container">
        <p>&copy; 2025 Community Plate. Reducing food waste, one meal at a time.</p>
    </div>
</footer>
</body>
</html>
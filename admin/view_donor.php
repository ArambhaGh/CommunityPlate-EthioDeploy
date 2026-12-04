<?php
require_once '../config/database.php';
require_once '../config/session.php';
require_once '../config/helpers.php';

requireAdminLogin();

$donorId = isset($_GET['id']) ? intval($_GET['id']) : 0;

$conn = getDbConnection();

$sql = "SELECT * FROM donors WHERE id = ?";
$stmt = $conn->prepare($sql);
$stmt->execute([$donorId]);
$donor = $stmt->fetch();

if (!$donor) {
    header('Location: donors.php');
    exit();
}

$donationsSql = "SELECT * FROM donations WHERE donor_id = ? ORDER BY created_at DESC";
$stmt = $conn->prepare($donationsSql);
$stmt->execute([$donorId]);
$donations = $stmt->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>View Donor - Community Plate Admin</title>
    <link rel="stylesheet" href="../css/style.css">
</head>
<body>
    <header>
        <div class="container">
            <h1>🍽️ Community Plate - Admin</h1>
            <nav>
                <ul>
                    <li><a href="dashboard.php">Dashboard</a></li>
                    <li><a href="donors.php">Donors</a></li>
                    <li><a href="recipients.php">Recipients</a></li>
                    <li><a href="analytics.php">Analytics</a></li>
                    <li><a href="logout.php">Logout</a></li>
                </ul>
            </nav>
        </div>
    </header>

    <div class="container dashboard">
        <h2>Donor Details</h2>
        
        <div class="donation-card" style="max-width: 800px; margin: 2rem auto;">
            <h3><?php echo sanitize($donor['business_name']); ?></h3>
            <p><strong>Email:</strong> <?php echo sanitize($donor['contact_email']); ?></p>
            <p><strong>Phone:</strong> <?php echo sanitize($donor['phone']); ?></p>
            <p><strong>Address:</strong> <?php echo sanitize($donor['address']); ?></p>
            <p><strong>Registered:</strong> <?php echo formatDate($donor['created_at']); ?></p>
        </div>

        <h3>Donation History</h3>
        <?php if (count($donations) > 0): ?>
            <div class="data-table">
                <table>
                    <thead>
                        <tr>
                            <th>Date</th>
                            <th>Description</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($donations as $donation): ?>
                            <tr>
                                <td><?php echo formatDate($donation['created_at']); ?></td>
                                <td><?php echo sanitize(substr($donation['description'], 0, 60)); ?></td>
                                <td>
                                    <?php echo lifecycleBadge($donation['lifecycle_status']); ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php else: ?>
            <p>No donations yet.</p>
        <?php endif; ?>
        
        <a href="donors.php" class="btn">Back to Donors</a>
    </div>

    <footer>
        <div class="container">
            <p>&copy; 2025 Community Plate. Reducing food waste, one meal at a time.</p>
        </div>
    </footer>
</body>
</html>

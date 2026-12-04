<?php
require_once '../config/database.php';
require_once '../config/session.php';
require_once '../config/helpers.php';
require_once '../src/Services/AnalyticsService.php';
require_once '../includes/layout.php';
require_once '../includes/charts.php';

requireAdminLogin();

$conn = getDbConnection();
updateExpiredDonations($conn);
processRecurringDonations($conn);

$pendingDonationsSql = "SELECT d.*, don.business_name, don.contact_email 
                        FROM donations d
                        JOIN donors don ON d.donor_id = don.id
                        WHERE d.status = 'pending'
                        ORDER BY d.created_at DESC";
$stmt = $conn->prepare($pendingDonationsSql);
$stmt->execute();
$pendingDonations = $stmt->fetchAll();

$summary = (new AnalyticsService($conn))->summary();

//

$pendingFlagsSql = "SELECT COUNT(*) as total FROM flags WHERE status = 'pending'";
$stmt = $conn->prepare($pendingFlagsSql);
$stmt->execute();
$pendingFlags = $stmt->fetch()['total'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Dashboard - Community Plate</title>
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
                    <li><a href="donors.php">Donors</a></li>
                    <li><a href="recipients.php">Recipients</a></li>
                    <li><a href="analytics.php">Analytics</a></li>
                    <li><a href="flags.php">Flags (<?php echo $pendingFlags; ?>)</a></li>
                    <li><a href="logout.php">Logout</a></li>
                </ul>
            </nav>
        </div>
    </header>

    <div class="container dashboard">
        <h2>Admin Dashboard</h2>
        
        <div class="stats-grid">
            <div class="stat-card"><h3><?php echo (int)$summary['total_users']; ?></h3><p>Registered users</p></div>
            <div class="stat-card"><h3><?php echo (int)$summary['active_donors']; ?></h3><p>Active donors <small>(last <?php echo (int)$summary['window_days']; ?> days)</small></p></div>
            <div class="stat-card"><h3><?php echo (int)$summary['active_recipients']; ?></h3><p>Active recipients <small>(accepted in last <?php echo (int)$summary['window_days']; ?> days)</small></p></div>
            <div class="stat-card"><h3><?php echo (int)$summary['total_donations']; ?></h3><p>Total donations</p></div>
            <div class="stat-card"><h3><?php echo (int)$summary['completed_donations']; ?></h3><p>Completed donations</p></div>
            <div class="stat-card"><h3><?php echo (int)$summary['pending_donations']; ?></h3><p>Pending donations <small>(<?php echo (int)$summary['awaiting_approval']; ?> awaiting approval)</small></p></div>
            <div class="stat-card"><h3><?php echo (int)$summary['expired_donations']; ?></h3><p>Expired donations</p></div>
            <div class="stat-card"><h3><?php echo e(chart_number($summary['meals_redistributed'])); ?></h3><p>Meals redistributed</p></div>
            <div class="stat-card"><h3><?php echo $summary['average_match_distance_km'] === null ? 'n/a' : e(number_format($summary['average_match_distance_km'], 1)) . ' km'; ?></h3><p>Average matching distance</p></div>
            <div class="stat-card"><h3><?php echo $summary['pickup_success_rate'] === null ? 'n/a' : e(number_format($summary['pickup_success_rate'] * 100, 0)) . '%'; ?></h3><p>Successful pickup rate <?php echo $summary['pickups_resolved'] > 0 ? '<small>(of ' . (int)$summary['pickups_resolved'] . ')</small>' : '<small>(no outcomes yet)</small>'; ?></p></div>
        </div>
        <p><a href="analytics.php" class="btn btn-small">Full analytics and charts</a></p>

        <h3>Pending Donation Approvals</h3>
        
        <?php if (count($pendingDonations) > 0): ?>
            <div class="data-table">
                <table>
                    <thead>
                        <tr>
                            <th>Date Submitted</th>
                            <th>Donor</th>
                            <th>Description</th>
                            <th>Pickup Time</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($pendingDonations as $donation): ?>
                            <tr>
                                <td><?php echo formatDate($donation['created_at']); ?></td>
                                <td><?php echo sanitize($donation['business_name']); ?></td>
                                <td><?php echo sanitize(substr($donation['description'], 0, 60)) . '...'; ?></td>
                                <td><?php echo formatDate($donation['pickup_start_time']); ?></td>
                                <td class="action-buttons">
                                    <form method="POST" action="approve_donation.php" style="display: inline;"><?php echo csrf_field(); ?>
                                        <input type="hidden" name="donation_id" value="<?php echo $donation['id']; ?>">
                                        <button type="submit" class="btn btn-small btn-success">Approve</button>
                                    </form>
                                    <form method="POST" action="deny_donation.php" style="display: inline;"><?php echo csrf_field(); ?>
                                        <input type="hidden" name="donation_id" value="<?php echo $donation['id']; ?>">
                                        <button type="submit" class="btn btn-small btn-danger" onclick="return confirm('Deny this donation?')">Deny</button>
                                    </form>
                                    <a href="view_donation.php?id=<?php echo $donation['id']; ?>" class="btn btn-small">View</a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php else: ?>
            <p>No pending donations at the moment.</p>
        <?php endif; ?>
    </div>

    <footer>
        <div class="container">
            <p>&copy; 2025 Community Plate. Reducing food waste, one meal at a time.</p>
        </div>
    </footer>
</body>
</html>

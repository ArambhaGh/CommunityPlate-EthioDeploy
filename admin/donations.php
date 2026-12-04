<?php
require_once '../config/database.php';
require_once '../config/session.php';
require_once '../config/helpers.php';

requireAdminLogin();

$conn = getDbConnection();

$allowedStatuses = ['all', 'pending', 'approved', 'expired', 'denied'];
$statusFilter = (isset($_GET['status']) && in_array($_GET['status'], $allowedStatuses, true)) ? $_GET['status'] : 'all';

if ($statusFilter !== 'all') {
    $sql = "SELECT d.*, don.business_name FROM donations d
            JOIN donors don ON d.donor_id = don.id
            WHERE d.status = ?
            ORDER BY d.created_at DESC";
    $stmt = $conn->prepare($sql);
    $stmt->execute([$statusFilter]);
} else {
    $sql = "SELECT d.*, don.business_name FROM donations d
            JOIN donors don ON d.donor_id = don.id
            ORDER BY d.created_at DESC";
    $stmt = $conn->prepare($sql);
    $stmt->execute();
}
$donations = $stmt->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Donations - Community Plate</title>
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
                    <li><a href="flags.php">Flags</a></li>
                    <li><a href="logout.php">Logout</a></li>
                </ul>
            </nav>
        </div>
    </header>

    <div class="container dashboard">
        <h2>Manage All Donations</h2>
        
        <div class="filters">
            <form method="GET">
                <label>Filter by Status: </label>
                <select name="status" onchange="this.form.submit()">
                    <option value="all" <?php echo $statusFilter === 'all' ? 'selected' : ''; ?>>All</option>
                    <option value="pending" <?php echo $statusFilter === 'pending' ? 'selected' : ''; ?>>Pending</option>
                    <option value="approved" <?php echo $statusFilter === 'approved' ? 'selected' : ''; ?>>Approved</option>
                    <option value="expired" <?php echo $statusFilter === 'expired' ? 'selected' : ''; ?>>Expired</option>
                    <option value="denied" <?php echo $statusFilter === 'denied' ? 'selected' : ''; ?>>Denied</option>
                </select>
            </form>
        </div>
        
        <div class="data-table">
            <table>
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Date</th>
                        <th>Donor</th>
                        <th>Description</th>
                        <th>Pickup Time</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($donations as $donation): ?>
                        <tr>
                            <td><?php echo $donation['id']; ?></td>
                            <td><?php echo formatDate($donation['created_at']); ?></td>
                            <td><?php echo sanitize($donation['business_name']); ?></td>
                            <td><?php echo sanitize(substr($donation['description'], 0, 40)) . '...'; ?></td>
                            <td><?php echo formatDate($donation['pickup_start_time']); ?></td>
                            <td>
                                <?php echo lifecycleBadge($donation['lifecycle_status']); ?>
                            </td>
                            <td class="action-buttons">
                                <a href="view_donation.php?id=<?php echo $donation['id']; ?>" class="btn btn-small">View</a>
                                <form method="POST" action="delete_donation_admin.php" style="display: inline;"><?php echo csrf_field(); ?>
                                    <input type="hidden" name="donation_id" value="<?php echo $donation['id']; ?>">
                                    <button type="submit" class="btn btn-small btn-danger" onclick="return confirm('Delete this donation?')">Delete</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <footer>
        <div class="container">
            <p>&copy; 2025 Community Plate. Reducing food waste, one meal at a time.</p>
        </div>
    </footer>
</body>
</html>

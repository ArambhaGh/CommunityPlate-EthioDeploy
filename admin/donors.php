<?php
require_once '../config/database.php';
require_once '../config/session.php';
require_once '../config/helpers.php';

requireAdminLogin();

$conn = getDbConnection();

$sql = "SELECT d.*, COUNT(dn.id) as total_donations 
        FROM donors d
        LEFT JOIN donations dn ON d.id = dn.donor_id AND dn.status = 'approved'
        GROUP BY d.id
        ORDER BY total_donations DESC";
$stmt = $conn->prepare($sql);
$stmt->execute();
$donors = $stmt->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Donors - Community Plate</title>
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
        <h2>Manage Donors</h2>
        
        <div class="data-table">
            <table>
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Business Name</th>
                        <th>Email</th>
                        <th>Phone</th>
                        <th>Total Donations</th>
                        <th>Registered</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($donors as $donor): ?>
                        <tr>
                            <td><?php echo $donor['id']; ?></td>
                            <td><?php echo sanitize($donor['business_name']); ?></td>
                            <td><?php echo sanitize($donor['contact_email']); ?></td>
                            <td><?php echo sanitize($donor['phone']); ?></td>
                            <td><?php echo $donor['total_donations']; ?></td>
                            <td><?php echo formatDate($donor['created_at']); ?></td>
                            <td class="action-buttons">
                                <a href="view_donor.php?id=<?php echo $donor['id']; ?>" class="btn btn-small">View</a>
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

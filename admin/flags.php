<?php
require_once '../config/database.php';
require_once '../config/session.php';
require_once '../config/helpers.php';

requireAdminLogin();

$conn = getDbConnection();

$sql = "SELECT * FROM flags ORDER BY created_at DESC";
$stmt = $conn->prepare($sql);
$stmt->execute();
$flags = $stmt->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Flags - Community Plate</title>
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
        <h2>Reported Issues & Flags</h2>
        
        <?php if (count($flags) > 0): ?>
            <div class="data-table">
                <table>
                    <thead>
                        <tr>
                            <th>Date</th>
                            <th>Reporter Type</th>
                            <th>Flagged Type</th>
                            <th>Flagged ID</th>
                            <th>Reason</th>
                            <th>Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($flags as $flag): ?>
                            <tr>
                                <td><?php echo formatDate($flag['created_at']); ?></td>
                                <td><?php echo ucfirst($flag['reporter_type']); ?></td>
                                <td><?php echo ucfirst($flag['flagged_type']); ?></td>
                                <td><?php echo $flag['flagged_id']; ?></td>
                                <td><?php echo sanitize($flag['reason']); ?></td>
                                <td>
                                    <span class="status <?php echo $flag['status'] === 'pending' ? 'pending' : 'available'; ?>">
                                        <?php echo ucfirst($flag['status']); ?>
                                    </span>
                                </td>
                                <td class="action-buttons">
                                    <?php if ($flag['status'] === 'pending'): ?>
                                        <form method="POST" action="resolve_flag.php" style="display: inline;"><?php echo csrf_field(); ?>
                                            <input type="hidden" name="flag_id" value="<?php echo $flag['id']; ?>">
                                            <button type="submit" class="btn btn-small btn-success">Mark Resolved</button>
                                        </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php else: ?>
            <p>No flags reported.</p>
        <?php endif; ?>
    </div>

    <footer>
        <div class="container">
            <p>&copy; 2025 Community Plate. Reducing food waste, one meal at a time.</p>
        </div>
    </footer>
</body>
</html>

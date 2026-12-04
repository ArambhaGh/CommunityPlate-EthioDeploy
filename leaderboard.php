<?php
require_once 'config/database.php';
require_once 'config/helpers.php';

$conn = getDbConnection();
$topDonors = getTopDonors($conn, 10)->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Leaderboard - Community Plate</title>
    <link rel="stylesheet" href="css/style.css">
</head>
<body>
    <header>
        <div class="container">
            <h1>🍽️ Community Plate</h1>
            <nav>
                <ul>
                    <li><a href="index.php">Home</a></li>
                    <li><a href="leaderboard.php">Leaderboard</a></li>
                    <li><a href="donor/login.php">Donor Portal</a></li>
                    <li><a href="recipient/login.php">NGO Portal</a></li>
                </ul>
            </nav>
        </div>
    </header>

    <div class="container">
        <h2 style="margin: 2rem 0; text-align: center; color: #667eea;">🏆 Top Community Donors</h2>
        
        <div class="leaderboard-table">
            <table>
                <thead>
                    <tr>
                        <th>Rank</th>
                        <th>Business Name</th>
                        <th>Location</th>
                        <th>Completed Donations</th>
                        <th>Meals Delivered</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$topDonors): ?>
                        <tr><td colspan="5">No donation has been completed yet. Be the first!</td></tr>
                    <?php endif; ?>
                    <?php 
                    $rank = 1;
                    foreach ($topDonors as $donor): 
                    ?>
                        <tr>
                            <td><span class="rank">#<?php echo $rank; ?></span></td>
                            <td><?php echo sanitize($donor['business_name']); ?></td>
                            <td><?php echo sanitize($donor['address']); ?></td>
                            <td><strong><?php echo $donor['total_donations']; ?></strong></td>
                            <td><?php echo $donor['meals'] > 0 ? sanitize(rtrim(rtrim(number_format((float)$donor['meals'], 2, '.', ''), '0'), '.')) . ' meals' : '&mdash;'; ?></td>
                        </tr>
                    <?php 
                        $rank++;
                    endforeach; 
                    ?>
                </tbody>
            </table>
        </div>
        
        <div style="text-align: center; margin: 3rem 0;">
            <p>Want to see your business here?</p>
            <a href="donor/register.php" class="btn">Become a Donor</a>
        </div>
    </div>

    <footer>
        <div class="container">
            <p>&copy; 2025 Community Plate. Reducing food waste, one meal at a time.</p>
        </div>
    </footer>
</body>
</html>

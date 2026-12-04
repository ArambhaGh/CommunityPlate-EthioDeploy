<?php
require_once 'config/database.php';
require_once 'config/session.php';
require_once 'config/validation.php';
require_once 'config/audit.php';

$error = '';
$success = '';

// Fixed whitelist: the key is what the form may send, the value is the real table name.
$flaggableTables = ['donation' => 'donations', 'donor' => 'donors', 'recipient' => 'recipients'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_require();

    $flaggedType = post_string('flagged_type');
    $flaggedId = (int)post_string('flagged_id');
    $reason = post_string('reason');

    $reporterType = 'anonymous';
    $reporterId = null;
    if (isRecipientLoggedIn()) {
        $reporterType = 'recipient';
        $reporterId = getRecipientId();
    } elseif (isDonorLoggedIn()) {
        $reporterType = 'donor';
        $reporterId = getDonorId();
    }

    // Basic abuse limit: at most 5 reports per session per hour.
    $recentReports = array_filter($_SESSION['flag_times'] ?? [], function ($t) {
        return $t > time() - 3600;
    });

    if (!isset($flaggableTables[$flaggedType])) {
        $error = 'Please choose what you are reporting.';
    } elseif ($flaggedId <= 0) {
        $error = 'Please enter a valid item ID.';
    } elseif (strlen($reason) < 5 || strlen($reason) > 1000) {
        $error = 'Please describe the issue (5 to 1000 characters).';
    } elseif (count($recentReports) >= 5) {
        $error = 'You have submitted several reports recently. Please try again later.';
    } else {
        $conn = getDbConnection();

        $check = $conn->prepare("SELECT 1 FROM " . $flaggableTables[$flaggedType] . " WHERE id = ?");
        $check->execute([$flaggedId]);

        if (!$check->fetchColumn()) {
            $error = 'No item with that ID exists.';
        } else {
            $stmt = $conn->prepare(
                "INSERT INTO flags (reporter_type, reporter_id, flagged_type, flagged_id, reason)
                 VALUES (?, ?, ?, ?, ?)"
            );
            $stmt->execute([$reporterType, $reporterId, $flaggedType, $flaggedId, $reason]);
            audit_log('flag.create', $flaggedType, $flaggedId);
            $recentReports[] = time();
            $_SESSION['flag_times'] = array_values($recentReports);
            $success = 'Thank you for your report. An admin will review it shortly.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Report Issue - Community Plate</title>
    <link rel="stylesheet" href="css/style.css">
</head>
<body>
    <header>
        <div class="container">
            <h1>🍽️ Community Plate</h1>
            <nav>
                <ul>
                    <li><a href="index.php">Home</a></li>
                </ul>
            </nav>
        </div>
    </header>

    <div class="form-container">
        <h2>Report an Issue</h2>
        
        <?php if ($error): ?>
            <div class="alert alert-error"><?php echo $error; ?></div>
        <?php endif; ?>
        
        <?php if ($success): ?>
            <div class="alert alert-success"><?php echo $success; ?></div>
            <p style="text-align: center;">
                <a href="index.php" class="btn">Back to Home</a>
            </p>
        <?php else: ?>
            <form method="POST" action="flag_content.php"><?php echo csrf_field(); ?>
                <div class="form-group">
                    <label for="flagged_type">What are you reporting? *</label>
                    <select id="flagged_type" name="flagged_type" required>
                        <option value="donation">A Donation Listing</option>
                        <option value="donor">A Donor</option>
                        <option value="recipient">A Recipient</option>
                    </select>
                </div>
                
                <div class="form-group">
                    <label for="flagged_id">Item ID *</label>
                    <input type="number" id="flagged_id" name="flagged_id" required placeholder="Enter the ID number">
                </div>
                
                <div class="form-group">
                    <label for="reason">Reason for Reporting *</label>
                    <textarea id="reason" name="reason" required placeholder="Please describe the issue..."></textarea>
                </div>
                
                <button type="submit" class="btn">Submit Report</button>
                <a href="index.php" class="btn btn-secondary">Cancel</a>
            </form>
        <?php endif; ?>
    </div>

    <footer>
        <div class="container">
            <p>&copy; 2025 Community Plate. Reducing food waste, one meal at a time.</p>
        </div>
    </footer>
</body>
</html>

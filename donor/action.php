<?php
require_once '../config/database.php';
require_once '../config/session.php';
require_once '../config/audit.php';
require_once '../src/Services/DonationWorkflow.php';
require_once '../src/Services/Notifications.php';

requireDonorLogin();
$conn = getDbConnection();
$donorId = (int)getDonorId();

$back = 'donor/dashboard.php';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_require();
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    $donationId = isset($_POST['donation_id']) ? (int)$_POST['donation_id'] : 0;
    $workflow = new DonationWorkflow($conn);
    if ($donationId > 0) {
        $back = 'donor/view_donation.php?id=' . $donationId;
    }

    // Ownership ("is this MY donation?") is checked inside DonationWorkflow.
    try {
        switch ($action) {
            case 'picked_up':
                $workflow->markPickedUp($donationId, 'donor', $donorId);
                flash_set('success', 'Marked as picked up.');
                break;
            case 'complete':
                $workflow->complete($donationId, 'donor', $donorId);
                flash_set('success', 'Thank you. The donation is complete.');
                break;
            case 'cancel':
                $workflow->cancel($donationId, 'donor', $donorId);
                flash_set('success', 'The donation was cancelled.');
                break;
            case 'mark_read':
                notifications_mark_all_read($conn, 'donor', $donorId);
                $back = 'donor/dashboard.php';
                break;
            default:
                flash_set('error', 'Unknown action.');
                $action = null;
        }
        if ($action && $action !== 'mark_read') {
            audit_log('donation.' . $action, 'donation', $donationId);
        }
    } catch (WorkflowException $e) {
        flash_set('error', $e->getMessage());
    }
}

redirect_to($back);

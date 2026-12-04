<?php
require_once '../config/database.php';
require_once '../config/session.php';
require_once '../config/audit.php';
require_once '../src/Services/DonationWorkflow.php';

requireAdminLogin();
$conn = getDbConnection();

$back = 'admin/donations.php';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_require();
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    $donationId = isset($_POST['donation_id']) ? (int)$_POST['donation_id'] : 0;
    $adminId = (int)getAdminId();
    $workflow = new DonationWorkflow($conn);
    if ($donationId > 0) {
        $back = 'admin/view_donation.php?id=' . $donationId;
    }

    try {
        switch ($action) {
            case 'cancel':
                $workflow->cancel($donationId, 'admin', $adminId);
                flash_set('success', 'Donation cancelled.');
                break;
            case 'complete':
                $workflow->complete($donationId, 'admin', $adminId);
                flash_set('success', 'Donation marked complete.');
                break;
            case 'rematch':
                $count = $workflow->rematch($donationId);
                flash_set('success', $count === null ? 'This donation is not open for matching.' : "Matching re-run: $count eligible organisation(s).");
                break;
            default:
                flash_set('error', 'Unknown action.');
                $action = null;
        }
        if ($action) {
            audit_log('donation.' . $action, 'donation', $donationId);
        }
    } catch (WorkflowException $e) {
        flash_set('error', $e->getMessage());
    }
}

redirect_to($back);

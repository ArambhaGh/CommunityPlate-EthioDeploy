<?php
require_once '../config/database.php';
require_once '../config/session.php';
require_once '../config/audit.php';
require_once '../config/recipient_auth.php';
require_once '../src/Services/DonationWorkflow.php';
require_once '../src/Services/Notifications.php';

$conn = getDbConnection();
$recipient = loadActiveRecipient($conn);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_require();
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    $donationId = isset($_POST['donation_id']) ? (int)$_POST['donation_id'] : 0;
    $recipientId = (int)$recipient['id'];
    $workflow = new DonationWorkflow($conn);

    // Fixed whitelist. Who may do what is enforced inside DonationWorkflow, not here.
    try {
        switch ($action) {
            case 'accept':
                $workflow->accept($donationId, $recipientId);
                flash_set('success', 'Donation accepted. Now schedule a pickup time.');
                break;
            case 'decline':
                $workflow->decline($donationId, $recipientId);
                flash_set('success', 'Got it. You will not be shown this donation again.');
                break;
            case 'withdraw':
                $workflow->withdraw($donationId, $recipientId);
                flash_set('success', 'You withdrew from this donation. It is available to other organisations again.');
                break;
            case 'schedule':
                $when = $workflow->schedulePickup($donationId, $recipientId, is_string($_POST['scheduled_at'] ?? null) ? $_POST['scheduled_at'] : '');
                flash_set('success', 'Pickup scheduled for ' . formatDate($when) . '.');
                break;
            case 'picked_up':
                $workflow->markPickedUp($donationId, 'recipient', $recipientId);
                flash_set('success', 'Marked as picked up.');
                break;
            case 'delivered':
                $workflow->markDelivered($donationId, $recipientId);
                flash_set('success', 'Marked as delivered. The donor will be asked to confirm.');
                break;
            case 'mark_read':
                notifications_mark_all_read($conn, 'recipient', $recipientId);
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

redirect_to('recipient/dashboard.php');

<?php
require_once '../config/database.php';
require_once '../config/session.php';
require_once '../config/audit.php';
require_once '../src/Services/DonationWorkflow.php';

requireAdminLogin();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_require();
    $donationId = isset($_POST['donation_id']) ? (int)$_POST['donation_id'] : 0;
    $conn = getDbConnection();
    $workflow = new DonationWorkflow($conn);

    try {
        $stmt = $conn->prepare('SELECT lifecycle_status FROM donations WHERE id = ?');
        $stmt->execute([$donationId]);
        $state = $stmt->fetchColumn();
        if ($state === 'created') {
            $workflow->adminReject($donationId, (int)getAdminId());       // never approved: reject it
            audit_log('donation.deny', 'donation', $donationId);
        } elseif ($state !== false) {
            $workflow->cancel($donationId, 'admin', (int)getAdminId(), 'withdrawn by admin'); // already live: retract it
            audit_log('donation.deny', 'donation', $donationId);
        }
    } catch (WorkflowException $e) {
        // already finished, or no such donation: nothing to do
    }
}

redirect_to('admin/dashboard.php');

<?php
require_once '../config/database.php';
require_once '../config/session.php';
require_once '../config/audit.php';
require_once '../src/Services/DonationWorkflow.php';

requireAdminLogin();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_require();
    $donationId = isset($_POST['donation_id']) ? (int)$_POST['donation_id'] : 0;

    if ($donationId > 0) {
        try {
            // Approves, then ranks eligible organisations and stores the suggestions (see DonationWorkflow::adminApprove).
            (new DonationWorkflow(getDbConnection()))->adminApprove($donationId, (int)getAdminId());
            audit_log('donation.approve', 'donation', $donationId);
        } catch (WorkflowException $e) {
            redirect_to('admin/dashboard.php?msg=not-updated');
        }
    }
}

redirect_to('admin/dashboard.php?msg=approved');

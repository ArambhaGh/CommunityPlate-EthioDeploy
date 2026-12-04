<?php
require_once '../config/database.php';
require_once '../config/session.php';
require_once '../config/audit.php';

requireDonorLogin();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_require();
    $donationId = isset($_POST['donation_id']) ? (int)$_POST['donation_id'] : 0;

    $conn = getDbConnection();
    // Ownership and state are part of the WHERE clause: donors can only delete their own pending donations.
    $stmt = $conn->prepare("DELETE FROM donations WHERE id = ? AND donor_id = ? AND status = 'pending'");
    $stmt->execute([$donationId, getDonorId()]);
    if ($stmt->rowCount() > 0) {
        audit_log('donation.delete', 'donation', $donationId);
    }
}

redirect_to('donor/dashboard.php');

<?php
require_once '../config/database.php';
require_once '../config/session.php';
require_once '../config/audit.php';

requireAdminLogin();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_require();
    $donationId = isset($_POST['donation_id']) ? (int)$_POST['donation_id'] : 0;

    $conn = getDbConnection();
    // Capture what is being removed so the audit row still explains it afterwards.
    $stmt = $conn->prepare("SELECT donor_id, status, LEFT(description, 120) AS description FROM donations WHERE id = ?");
    $stmt->execute([$donationId]);
    $donation = $stmt->fetch();

    if ($donation) {
        $stmt = $conn->prepare("DELETE FROM donations WHERE id = ?");
        $stmt->execute([$donationId]);
        audit_log('donation.delete', 'donation', $donationId, $donation);
    }
}

redirect_to('admin/donations.php');

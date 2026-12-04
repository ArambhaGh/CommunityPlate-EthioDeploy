<?php
require_once __DIR__ . '/session.php';

// Logged-in recipient row, or redirect. Re-checks is_active on every request so an admin's
// deactivation takes effect immediately instead of when the session expires.
function loadActiveRecipient(PDO $conn)
{
    requireRecipientLogin();
    $stmt = $conn->prepare('SELECT * FROM recipients WHERE id = ?');
    $stmt->execute([getRecipientId()]);
    $recipient = $stmt->fetch();
    if (!$recipient || !(int)$recipient['is_active']) {
        logoutSession();
        redirect_to('recipient/login.php?deactivated=1');
    }
    return $recipient;
}

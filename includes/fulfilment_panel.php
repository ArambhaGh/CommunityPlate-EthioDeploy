<?php
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/../config/helpers.php';
require_once __DIR__ . '/../src/Services/DonationWorkflow.php';

/**
 * What has happened to a donation after matching, who has it, and what the viewer can do next.
 * $viewerRole is 'donor' (the owner) or 'admin'. $actionUrl is the handler the buttons post to.
 */
function render_fulfilment_panel(PDO $conn, array $donation, $viewerRole, $actionUrl)
{
    $state = $donation['lifecycle_status'];
    $stmt = $conn->prepare("SELECT r.id, COALESCE(r.organization_name, r.display_name) AS name, r.phone, r.address, p.scheduled_at, p.picked_up_at, p.delivered_at
                            FROM matches m JOIN recipients r ON r.id = m.recipient_id LEFT JOIN pickups p ON p.match_id = m.id
                            WHERE m.donation_id = ? AND m.status = 'accepted' LIMIT 1");
    $stmt->execute([$donation['id']]);
    $accepted = $stmt->fetch();

    $form = function ($action, $label, $class = 'btn btn-small', $confirm = null) use ($donation, $actionUrl) {
        return '<form method="POST" action="' . e($actionUrl) . '">' . csrf_field()
            . '<input type="hidden" name="donation_id" value="' . (int)$donation['id'] . '"><input type="hidden" name="action" value="' . e($action) . '">'
            . '<button type="submit" class="' . e($class) . '"' . ($confirm ? ' onclick="return confirm(\'' . e($confirm) . '\')"' : '') . '>' . e($label) . '</button></form>';
    };

    $html = '<div class="fulfilment"><p><strong>Status:</strong> ' . lifecycleBadge($state) . '</p>';
    if ($accepted) {
        $html .= '<p><strong>Accepted by:</strong> ' . e($accepted['name']);
        if ($accepted['phone']) {
            $html .= ' &middot; ' . e($accepted['phone']);
        }
        $html .= '</p>';
        if ($accepted['scheduled_at']) {
            $html .= '<p><strong>Pickup scheduled for:</strong> ' . e(formatDate($accepted['scheduled_at'])) . '</p>';
        }
        if ($accepted['picked_up_at']) {
            $html .= '<p><strong>Picked up:</strong> ' . e(formatDate($accepted['picked_up_at'])) . '</p>';
        }
        if ($accepted['delivered_at']) {
            $html .= '<p><strong>Delivered:</strong> ' . e(formatDate($accepted['delivered_at'])) . '</p>';
        }
    }

    $actions = '';
    if ($state === 'pickup_scheduled' && $viewerRole === 'donor') {
        $actions .= $form('picked_up', 'Confirm food was picked up', 'btn btn-small btn-success');
    }
    if ($state === 'delivered') {
        $actions .= $form('complete', 'Confirm everything went well', 'btn btn-small btn-success');
    }
    if ($viewerRole === 'admin' && in_array($state, DonationWorkflow::OPEN_STATES, true)) {
        $actions .= $form('rematch', 'Re-run matching', 'btn btn-small');
    }
    if (in_array($state, DonationWorkflow::CANCELLABLE_STATES, true) && $state !== 'created') {
        $actions .= $form('cancel', $viewerRole === 'admin' ? 'Cancel donation' : 'Cancel this donation', 'btn btn-small btn-danger', 'Cancel this donation? Anyone who accepted it will be told.');
    }
    if ($actions !== '') {
        $html .= '<div class="action-row">' . $actions . '</div>';
    }
    if ($state === 'delivered') {
        $html .= '<p style="color:#666;font-size:.9rem;">If nobody confirms, it completes automatically ' . DonationWorkflow::AUTO_COMPLETE_HOURS . ' hours after delivery.</p>';
    }

    $stmt = $conn->prepare('SELECT to_status, actor_role, note, created_at FROM donation_status_history WHERE donation_id = ? ORDER BY created_at, id');
    $stmt->execute([$donation['id']]);
    $history = $stmt->fetchAll();
    if ($history) {
        $html .= '<h4>Timeline</h4><ol class="timeline" style="list-style:none;">';
        foreach ($history as $h) {
            $html .= '<li><strong>' . e(DonationWorkflow::label($h['to_status'])) . '</strong>'
                . ($h['note'] ? ' &mdash; ' . e($h['note']) : '')
                . ' <span class="when">' . e(formatDate($h['created_at'])) . ' &middot; ' . e($h['actor_role']) . '</span></li>';
        }
        $html .= '</ol>';
    }
    return $html . '</div>';
}

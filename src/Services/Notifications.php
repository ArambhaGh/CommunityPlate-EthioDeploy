<?php
require_once __DIR__ . '/../../includes/layout.php';
require_once __DIR__ . '/../../config/helpers.php';

// In-app notifications for donors and recipients (rows are written by DonationWorkflow).

function notifications_column($role)
{
    return $role === 'donor' ? 'donor_id' : 'recipient_id'; // whitelist: the column name never comes from user input
}

function notifications_recent(PDO $conn, $role, $id, $limit = 8)
{
    $column = notifications_column($role);
    $stmt = $conn->prepare("SELECT id, type, message, link, is_read, created_at FROM notifications WHERE $column = ? ORDER BY created_at DESC, id DESC LIMIT " . (int)$limit);
    $stmt->execute([(int)$id]);
    return $stmt->fetchAll();
}

function notifications_mark_all_read(PDO $conn, $role, $id)
{
    $column = notifications_column($role);
    $stmt = $conn->prepare("UPDATE notifications SET is_read = 1 WHERE $column = ? AND is_read = 0");
    $stmt->execute([(int)$id]);
}

/** $actionUrl is the role's action handler (e.g. "action.php"); $root is the relative path to the project root. */
function render_notifications(array $items, $actionUrl, $root)
{
    if (!$items) {
        return '';
    }
    $unread = count(array_filter($items, function ($n) { return !(int)$n['is_read']; }));
    $html = '<h3>Notifications' . ($unread ? ' <span class="score-pill" aria-label="' . $unread . ' unread">' . $unread . '</span>' : '') . '</h3><ul class="notification-list">';
    foreach ($items as $n) {
        $message = e($n['message']);
        if (!empty($n['link'])) {
            $message = '<a href="' . e($root . $n['link']) . '">' . $message . '</a>';
        }
        $html .= '<li class="' . ((int)$n['is_read'] ? '' : 'unread') . '">' . $message . '<span class="when">' . e(formatDate($n['created_at'])) . '</span></li>';
    }
    $html .= '</ul>';
    if ($unread) {
        $html .= '<form method="POST" action="' . e($actionUrl) . '">' . csrf_field() . '<input type="hidden" name="action" value="mark_read"><button type="submit" class="btn btn-small">Mark all as read</button></form>';
    }
    return $html;
}

<?php
// Shared page frame for the newer pages (recipient area, profiles, admin recipients).
// $root is the relative path back to the project root, e.g. '../'.

function page_header($title, array $navItems, $root = '../', $extraHead = '')
{
    $safeTitle = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
    echo "<!DOCTYPE html>\n<html lang=\"en\">\n<head>\n    <meta charset=\"UTF-8\">\n";
    echo "    <meta name=\"viewport\" content=\"width=device-width, initial-scale=1.0\">\n";
    echo "    <title>$safeTitle - Community Plate</title>\n";
    echo "    <link rel=\"stylesheet\" href=\"{$root}css/style.css\">\n$extraHead</head>\n<body>\n";
    echo "    <header>\n        <div class=\"container\">\n            <h1>🍽️ Community Plate</h1>\n            <nav aria-label=\"Main\">\n                <ul>\n";
    foreach ($navItems as $label => $href) {
        echo '                    <li><a href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . "</a></li>\n";
    }
    echo "                </ul>\n            </nav>\n        </div>\n    </header>\n";
}

function page_footer()
{
    echo "    <footer>\n        <div class=\"container\">\n            <p>&copy; 2025 Community Plate. Reducing food waste, one meal at a time.</p>\n        </div>\n    </footer>\n</body>\n</html>\n";
}

// $message is inserted as HTML: pass only trusted markup or already-escaped text.
function alert_html($type, $message)
{
    $type = in_array($type, ['error', 'success', 'info'], true) ? $type : 'info';
    return '<div class="alert alert-' . $type . '" role="' . ($type === 'error' ? 'alert' : 'status') . '">' . $message . '</div>';
}

function e($value)
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

// The one-shot message left by a handler (see flash_set), or an empty string.
function render_flash()
{
    $flash = flash_take();
    return $flash ? alert_html($flash['type'], e($flash['message'])) : '';
}

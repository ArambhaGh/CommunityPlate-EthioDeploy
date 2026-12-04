<?php
require_once __DIR__ . '/layout.php';

// Renders a MatchingService::rankDonation() result: ranked table, per-row score breakdown, and (optionally)
// the organisations that were excluded and why. Everything is escaped here.
function render_match_results($result, $showExcluded = false, $limit = null)
{
    $urgencyLabels = ['very_high' => 'Very high', 'high' => 'High', 'medium' => 'Medium', 'low' => 'Low'];
    $factorLabels = ['distance' => 'Distance', 'timeliness' => 'Timeliness', 'capacity' => 'Capacity', 'compatibility' => 'Food compatibility', 'reliability' => 'Reliability'];

    if ($result === null) {
        return '';
    }
    if (isset($result['unavailable'])) {
        return '<p>' . e($result['unavailable']) . '</p>';
    }

    $d = $result['donation'];
    $ranked = $limit ? array_slice($result['ranked'], 0, $limit) : $result['ranked'];

    $html = '<p>';
    $html .= !empty($d['quantity_meals']) ? '<strong>' . e(rtrim(rtrim(number_format($d['quantity_meals'], 2, '.', ''), '0'), '.')) . ' meals</strong> &middot; ' : '';
    $html .= 'Expires in <strong>' . e($d['time_left_text']) . '</strong> &middot; Urgency: <strong>' . e($urgencyLabels[$d['urgency']] ?? $d['urgency']) . '</strong></p>';

    if (!$ranked) {
        $html .= '<p>No eligible recipients right now.</p>';
    } else {
        $html .= '<div style="overflow-x:auto;"><table class="data-table"><thead><tr><th>#</th><th>Organisation</th><th>Match</th><th>Distance</th><th>Capacity</th><th>Food fit</th><th>Why recommended</th></tr></thead><tbody>';
        foreach ($ranked as $r) {
            $pct = max(0, min(100, $r['score']));
            $html .= '<tr><td>' . (int)$r['rank'] . '</td><td>' . e($r['name']) . '</td>';
            $html .= '<td><strong>' . e(number_format($r['score'], 0)) . '%</strong>'
                . '<div role="img" aria-label="Match score ' . e(number_format($r['score'], 0)) . ' percent" style="background:#e5e5e5;border-radius:4px;width:90px;height:8px;margin-top:4px;">'
                . '<div style="background:#2e7d32;border-radius:4px;width:' . e(number_format($pct, 0)) . '%;height:8px;"></div></div></td>';
            $html .= '<td>' . e(number_format($r['distance_km'], 1)) . ' km</td><td>' . (int)$r['capacity_meals'] . ' meals</td><td>' . e($r['compatibility_label']) . '</td>';
            $html .= '<td><ul style="margin:0;padding-left:1.1rem;">';
            foreach ($r['reasons'] as $reason) {
                $html .= '<li>✓ ' . e($reason) . '</li>';
            }
            $html .= '</ul><details style="margin-top:.4rem;"><summary>How this score was calculated</summary><table class="data-table" style="margin-top:.4rem;"><thead><tr><th>Factor</th><th>Score</th><th>Weight</th><th>Points</th></tr></thead><tbody>';
            foreach ($r['factors'] as $name => $f) {
                $html .= '<tr><td>' . e($factorLabels[$name] ?? $name) . '</td><td>' . e(number_format($f['value'] * 100, 0)) . '%</td><td>' . e(number_format($f['weight'] * 100, 0)) . '%</td><td>' . e(number_format($f['points'], 1)) . '</td></tr>';
            }
            $html .= '<tr><td colspan="3"><strong>Total</strong></td><td><strong>' . e(number_format($r['score'], 1)) . '</strong></td></tr></tbody></table></details></td></tr>';
        }
        $html .= '</tbody></table></div>';
    }

    if ($showExcluded && $result['excluded']) {
        $html .= '<details style="margin-top:1rem;"><summary>' . count($result['excluded']) . ' organisation(s) not eligible for this donation</summary><ul>';
        foreach ($result['excluded'] as $x) {
            $html .= '<li><strong>' . e($x['name']) . '</strong>: ' . e($x['reason']) . '</li>';
        }
        $html .= '</ul></details>';
    }
    return $html;
}

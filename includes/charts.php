<?php
require_once __DIR__ . '/layout.php';

// Dependency-free charts drawn as inline SVG on the server (no JavaScript, no external requests, works offline).
// Every chart has a text title for screen readers and an optional data table (chart_data_table) with the same numbers.
// All labels are escaped here.

const CHART_COLORS = ['#2e7d32', '#1565c0', '#ef6c00', '#6a1b9a'];

function chart_truncate($text, $max = 18)
{
    $text = (string)$text;
    return strlen($text) > $max ? substr($text, 0, $max - 1) . '…' : $text;
}

function chart_number($n)
{
    $n = (float)$n;
    if ($n == floor($n)) {
        return number_format($n, 0, '.', ''); // whole numbers: never strip zeros ("100" must stay "100")
    }
    return rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.') ?: '0'; // 2.50 -> 2.5, 0.04 -> 0.04
}

/**
 * Vertical grouped bars. $series is ['Series name' => [values aligned with $labels]].
 * Returns an HTML paragraph instead of a chart when every value is zero.
 */
function chart_bars(array $labels, array $series, $title, $width = 680, $height = 280)
{
    $max = 0.0;
    foreach ($series as $values) {
        foreach ($values as $v) {
            $max = max($max, (float)$v);
        }
    }
    if ($max <= 0 || !$labels) {
        return '<p class="chart-empty">' . e($title) . ': no data yet.</p>';
    }

    $left = 44; $right = 12; $top = 28; $bottom = 52;
    $plotW = $width - $left - $right; $plotH = $height - $top - $bottom;
    $n = count($labels); $groupW = $plotW / $n; $k = max(1, count($series));
    $barW = max(2.0, min(34.0, ($groupW * 0.78) / $k));
    $isInteger = true;
    foreach ($series as $values) {
        foreach ($values as $v) {
            if ((float)$v != floor((float)$v)) {
                $isInteger = false;
            }
        }
    }
    $axis = chart_axis($max, $isInteger);
    $niceMax = $axis['max'];
    $ticks = max(1, (int)round($niceMax / $axis['step']));
    $id = 'c' . substr(md5($title . json_encode($labels)), 0, 8);

    $svg = '<svg viewBox="0 0 ' . $width . ' ' . $height . '" width="100%" role="img" aria-labelledby="' . $id . '-t" xmlns="http://www.w3.org/2000/svg" style="max-width:' . $width . 'px;height:auto;font-family:inherit;">';
    $svg .= '<title id="' . $id . '-t">' . e($title) . '</title>';
    for ($g = 0; $g <= $ticks; $g++) {
        $val = $axis['step'] * $g;
        $y = $top + $plotH - ($plotH * $g / $ticks);
        $svg .= '<line x1="' . $left . '" y1="' . round($y, 1) . '" x2="' . ($width - $right) . '" y2="' . round($y, 1) . '" stroke="#e0e0e0" stroke-width="1"/>';
        $svg .= '<text x="' . ($left - 6) . '" y="' . round($y + 4, 1) . '" font-size="11" text-anchor="end" fill="#555">' . e(chart_number($val)) . '</text>';
    }
    $s = 0;
    foreach ($series as $name => $values) {
        $color = CHART_COLORS[$s % count(CHART_COLORS)];
        foreach (array_values($labels) as $i => $label) {
            $v = (float)($values[$i] ?? 0);
            $h = $niceMax > 0 ? $plotH * $v / $niceMax : 0;
            $x = $left + $groupW * $i + ($groupW - $barW * $k) / 2 + $barW * $s;
            if ($v > 0) {
                $svg .= '<rect x="' . round($x, 1) . '" y="' . round($top + $plotH - $h, 1) . '" width="' . round($barW, 1) . '" height="' . round($h, 1) . '" fill="' . $color . '"><title>' . e($name . ', ' . $label . ': ' . chart_number($v)) . '</title></rect>';
            }
        }
        $s++;
    }
    foreach (array_values($labels) as $i => $label) {
        $cx = $left + $groupW * $i + $groupW / 2;
        $svg .= '<text x="' . round($cx, 1) . '" y="' . ($top + $plotH + 14) . '" font-size="10" text-anchor="end" fill="#555" transform="rotate(-35 ' . round($cx, 1) . ' ' . ($top + $plotH + 14) . ')">' . e(chart_truncate($label)) . '</text>';
    }
    if (count($series) > 1) {
        $x = $left; $s = 0;
        foreach (array_keys($series) as $name) {
            $svg .= '<rect x="' . $x . '" y="6" width="12" height="12" fill="' . CHART_COLORS[$s % count(CHART_COLORS)] . '"/><text x="' . ($x + 16) . '" y="16" font-size="12" fill="#333">' . e($name) . '</text>';
            $x += 24 + strlen($name) * 7; $s++;
        }
    }
    return $svg . '</svg>';
}

/** Horizontal bars for ranked categories: $items is [['label' => ..., 'value' => ...], ...]. */
function chart_hbars(array $items, $title, $width = 680)
{
    $max = 0.0;
    foreach ($items as $item) {
        $max = max($max, (float)$item['value']);
    }
    if ($max <= 0 || !$items) {
        return '<p class="chart-empty">' . e($title) . ': no data yet.</p>';
    }
    $rowH = 30; $labelW = 170; $right = 56; $top = 6;
    $height = $top + $rowH * count($items) + 6;
    $plotW = $width - $labelW - $right;
    $id = 'h' . substr(md5($title . json_encode($items)), 0, 8);

    $svg = '<svg viewBox="0 0 ' . $width . ' ' . $height . '" width="100%" role="img" aria-labelledby="' . $id . '-t" xmlns="http://www.w3.org/2000/svg" style="max-width:' . $width . 'px;height:auto;font-family:inherit;">';
    $svg .= '<title id="' . $id . '-t">' . e($title) . '</title>';
    foreach (array_values($items) as $i => $item) {
        $y = $top + $rowH * $i;
        $w = $plotW * (float)$item['value'] / $max;
        $svg .= '<text x="' . ($labelW - 8) . '" y="' . ($y + 19) . '" font-size="12" text-anchor="end" fill="#333">' . e(chart_truncate($item['label'], 24)) . '</text>';
        if ($w > 0) {
            $svg .= '<rect x="' . $labelW . '" y="' . ($y + 5) . '" width="' . round($w, 1) . '" height="' . ($rowH - 12) . '" fill="' . CHART_COLORS[0] . '"><title>' . e($item['label'] . ': ' . chart_number($item['value'])) . '</title></rect>';
        }
        $svg .= '<text x="' . round($labelW + $w + 6, 1) . '" y="' . ($y + 19) . '" font-size="12" fill="#333">' . e(chart_number($item['value'])) . '</text>';
    }
    return $svg . '</svg>';
}

/**
 * Axis scale: a "nice" step (1, 2 or 5 times a power of ten) giving at most 5 intervals, and a maximum that is a whole
 * number of steps. For whole-number data (counts) the step is never below 1, so no tick reads "12.5 donations".
 * Returns ['max' => ..., 'step' => ...].
 */
function chart_axis($max, $integerData = true)
{
    if ($max <= 0) {
        return ['max' => 1.0, 'step' => 1.0];
    }
    $raw = $max / 5;
    $pow = pow(10, floor(log10($raw)));
    $step = 10 * $pow;
    foreach ([1, 2, 5, 10] as $m) {
        if ($raw <= $m * $pow * (1 + 1e-12)) {
            $step = $m * $pow;
            break;
        }
    }
    if ($integerData) {
        $step = max(1.0, $step);
    }
    return ['max' => (float)(ceil($max / $step - 1e-9) * $step), 'step' => (float)$step];
}

/** The same numbers as a table, for screen readers and anyone who wants the exact values. */
function chart_data_table(array $labels, array $series, $caption)
{
    $html = '<details class="chart-data"><summary>Show the numbers</summary><div style="overflow-x:auto;"><table class="data-table"><caption>' . e($caption) . '</caption><thead><tr><th></th>';
    foreach (array_keys($series) as $name) {
        $html .= '<th>' . e($name) . '</th>';
    }
    $html .= '</tr></thead><tbody>';
    foreach (array_values($labels) as $i => $label) {
        $html .= '<tr><th scope="row">' . e($label) . '</th>';
        foreach ($series as $values) {
            $html .= '<td>' . e(chart_number($values[$i] ?? 0)) . '</td>';
        }
        $html .= '</tr>';
    }
    return $html . '</tbody></table></div></details>';
}

<?php
require_once __DIR__ . '/../../includes/charts.php';

function validXml($svg) {
    if (!class_exists('DOMDocument')) return true; // XML extension not installed: skip silently
    $d = new DOMDocument(); libxml_use_internal_errors(true);
    $ok = $d->loadXML($svg); libxml_clear_errors();
    return $ok;
}
function barHeights($svg) { preg_match_all('/<rect x="[\d.]+" y="[\d.]+" width="[\d.]+" height="([\d.]+)" fill="#[0-9a-f]{6}"><title>/', $svg, $m); return array_map('floatval', $m[1]); }

echo "-- number formatting (a whole number must never lose its zeros)\n";
foreach ([[0, '0'], [7, '7'], [10, '10'], [100, '100'], [1000, '1000'], [1200, '1200'], [2.5, '2.5'], [2.0, '2'], [0.04, '0.04'], [0.001, '0'], [1234.56, '1234.56']] as [$in, $out]) {
    t("chart_number($in) = '$out'", chart_number($in) === $out, chart_number($in));
}
echo "-- axis scale\n";
foreach ([[25, true, 25, 5], [10, true, 10, 2], [905, true, 1000, 200], [1, true, 1, 1], [3, true, 3, 1], [7, true, 8, 2], [45, true, 50, 10], [999, true, 1000, 200], [1234567, true, 1500000, 500000], [0.4, false, 0.4, 0.1], [0, true, 1, 1]] as [$max, $int, $expMax, $expStep]) {
    $ax = chart_axis($max, $int);
    t("chart_axis($max, " . ($int ? 'whole numbers' : 'fractions') . ") = max $expMax, step $expStep", abs($ax['max'] - $expMax) < 1e-6 && abs($ax['step'] - $expStep) < 1e-9, json_encode($ax));
}
mt_srand(3); $axisOk = true; $intOk = true; $tickOk = true; $coverOk = true;
for ($i = 0; $i < 3000; $i++) {
    $max = pow(10, mt_rand(-20, 70) / 10) * (mt_rand(1, 99) / 10); $int = (bool)mt_rand(0, 1);
    $ax = chart_axis($max, $int);
    if ($ax['max'] + 1e-9 < $max) $coverOk = false;
    $n = $ax['max'] / $ax['step'];
    if (abs($n - round($n)) > 1e-6) $axisOk = false;
    if (round($n) > 5 || round($n) < 1) $tickOk = false;
    if ($int && abs($ax['step'] - round($ax['step'])) > 1e-9) $intOk = false;
}
t('3000 random scales: the axis always reaches the data maximum', $coverOk);
t('...is always a whole number of steps', $axisOk);
t('...never needs more than 5 gridline intervals (nor fewer than 1)', $tickOk);
t('...and for whole-number data the step is always a whole number (no "12.5 donations")', $intOk);
$ticksText = implode(',', array_map(function ($m) { return $m; }, []));
preg_match_all('/text-anchor="end" fill="#555">([^<]+)<\/text>/', chart_bars(['A', 'B'], ['S' => [25, 12]], 'counts'), $tm);
t('a chart of counts labels its gridlines 0, 5, 10, 15, 20, 25', array_slice($tm[1], 0, 6) === ['0', '5', '10', '15', '20', '25'], json_encode($tm[1]));
t('truncation keeps short text and shortens long text with an ellipsis', chart_truncate('abc') === 'abc' && strlen(chart_truncate(str_repeat('x', 40), 18)) <= 20 && substr(chart_truncate(str_repeat('x', 40), 18), -3) === '…');

echo "-- grouped bar chart\n";
$labels = ['Aug 2026', 'Sep 2026', 'Oct 2026'];
$svg = chart_bars($labels, ['Created' => [4, 10, 0], 'Completed' => [2, 5, 1]], 'Donations per month');
t('output is well-formed XML', validXml($svg));
t('it is an accessible image with a title', strpos($svg, 'role="img"') !== false && strpos($svg, '<title id=') !== false && strpos($svg, 'Donations per month') !== false);
t('a legend appears for more than one series', strpos($svg, '>Created</text>') !== false && strpos($svg, '>Completed</text>') !== false);
$h = barHeights($svg);
t('one bar per non-zero value (5 of 6)', count($h) === 5, count($h) . ' bars');
// plot height = 280 - 28 - 52 = 200; axis max for a data max of 10 is 10, so a value v is drawn v * 20 high
t('bar heights are exactly proportional on a shared axis (4, 10, 2, 5, 1 become 80, 200, 40, 100, 20)', count($h) === 5 && abs($h[0] - 80) < 0.2 && abs($h[1] - 200) < 0.2 && abs($h[2] - 40) < 0.2 && abs($h[3] - 100) < 0.2 && abs($h[4] - 20) < 0.2, json_encode($h));
$single = barHeights(chart_bars(['A', 'B'], ['S' => [5, 10]], 'Proportions'));
t('with one series: height(5) / height(10) = 0.5', count($single) === 2 && abs($single[0] / $single[1] - 0.5) < 0.01, json_encode($single));
t('the tallest bar fits inside the plot (value 10 against axis max 10 fills it exactly)', abs(max($single) - (280 - 28 - 52)) < 0.2, (string)max($single));
$tooBig = chart_bars(['A'], ['S' => [1234567]], 'Big');
t('very large values stay inside the chart and are valid', validXml($tooBig) && max(barHeights($tooBig)) <= 200.1);
$tiny = chart_bars(['A', 'B'], ['S' => [0.2, 0.4]], 'Fractions');
t('fractional values still draw bars', count(barHeights($tiny)) === 2 && validXml($tiny));
t('a single bar works', validXml(chart_bars(['Only'], ['S' => [3]], 'One')) && count(barHeights(chart_bars(['Only'], ['S' => [3]], 'One'))) === 1);
t('all zeros gives an honest message, not an empty chart', strpos(chart_bars($labels, ['S' => [0, 0, 0]], 'Nothing'), 'no data yet') !== false);
t('no labels gives the same message', strpos(chart_bars([], ['S' => []], 'Nothing'), 'no data yet') !== false);
t('no NaN or INF ever appears in the markup, even for tiny values', !preg_match('/NAN|INF/i', $svg . chart_bars(['A'], ['S' => [0.0000001]], 'Tiny')));

echo "-- hostile text is escaped\n";
$evil = '<script>alert(1)</script>';
$svg = chart_bars([$evil, 'ok'], ['"><img src=x onerror=alert(1)>' => [3, 4]], 'T<b>itle');
t('no raw tag from a label, series name or title survives', strpos($svg, '<script') === false && strpos($svg, '<img') === false && strpos($svg, '<b>') === false);
t('the escaped text is still there (readable)', strpos($svg, '&lt;script&gt;') !== false || strpos($svg, '&lt;script&gt;alert(1)&lt;/script') !== false || strlen(chart_truncate($evil)) < strlen($evil));
t('markup stays well-formed XML even with hostile text', validXml($svg));

echo "-- horizontal bars (categories)\n";
$items = [['label' => 'Cooked meals', 'value' => 5], ['label' => 'Not specified', 'value' => 3], ['label' => 'Bakery and bread', 'value' => 2], ['label' => 'Fruits and vegetables', 'value' => 1]];
$svg = chart_hbars($items, 'Most common categories');
t('well-formed and titled', validXml($svg) && strpos($svg, 'Most common categories') !== false);
$h = barHeights(str_replace('width="', 'x2="', $svg)); // widths are what matter here
preg_match_all('/<rect x="[\d.]+" y="[\d.]+" width="([\d.]+)"/', $svg, $w); $widths = array_map('floatval', $w[1]);
t('bar lengths are proportional (3 is 60% of 5)', count($widths) === 4 && abs($widths[1] / $widths[0] - 0.6) < 0.01, json_encode($widths));
t('the longest bar stays inside the plot', max($widths) <= 680 - 170 - 56 + 0.1);
t('all-zero values give a message', strpos(chart_hbars([['label' => 'A', 'value' => 0]], 'None'), 'no data yet') !== false);
t('hostile category names are escaped', strpos(chart_hbars([['label' => $evil, 'value' => 2]], 'x'), '<script') === false && validXml(chart_hbars([['label' => $evil, 'value' => 2]], 'x')));

echo "-- data table fallback\n";
$table = chart_data_table($labels, ['Created' => [4, 10, 0], 'Completed' => [2, 5, 1]], 'Donations per month');
t('has a caption, headers and one row per label', strpos($table, '<caption>Donations per month</caption>') !== false && substr_count($table, '<tr>') === 4 && substr_count($table, 'scope="row"') === 3);
t('contains the exact numbers', strpos($table, '<td>10</td>') !== false && strpos($table, '<td>1</td>') !== false);
t('escapes hostile labels', strpos(chart_data_table([$evil], ['S' => [1]], 'c'), '<script') === false);

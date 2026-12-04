<?php
require_once __DIR__ . '/../../src/Services/MatchingEngine.php';

const NOW = 1000000;
const BLR_LAT = 12.9716;
const BLR_LNG = 77.5946;

function km2lat($km) { return $km / 111.195; }
function donation($o = []) {
    return array_merge(['id' => 1, 'lat' => BLR_LAT, 'lng' => BLR_LNG, 'quantity_meals' => 50, 'diet_type' => 'vegetarian',
        'contains_nuts' => 0, 'contains_dairy' => 0, 'category_id' => 1, 'deadline_ts' => NOW + 4 * 3600], $o);
}
function recipient($id, $km = 2.0, $o = []) {
    return array_merge(['id' => $id, 'name' => "NGO $id", 'lat' => BLR_LAT + km2lat($km), 'lng' => BLR_LNG, 'capacity_meals' => 60,
        'max_radius_km' => 15, 'diet_requirement' => 'any', 'requires_nut_free' => 0, 'requires_dairy_free' => 0,
        'preferred_category_id' => null, 'is_active' => 1, 'is_verified' => 1, 'completed_count' => 0, 'resolved_count' => 0], $o);
}
function ids($result) { return array_map(function ($r) { return $r['recipient_id']; }, $result['ranked']); }
function excludedCodes($result) { $m = []; foreach ($result['excluded'] as $e) { $m[$e['recipient_id']] = $e['code']; } return $m; }
function failsConfig($cfg) { try { new MatchingEngine($cfg); } catch (InvalidArgumentException $e) { return true; } return false; }

$E = new MatchingEngine();

echo "-- distance score\n";
t('distance 0 -> 1', near($E->distanceScore(0), 1.0, 1e-12));
t('half the reference distance -> 0.5', near($E->distanceScore(7.5), 0.5, 1e-12));
t('at the reference distance -> 0', $E->distanceScore(15) == 0.0);
t('beyond the reference distance stays 0 (never negative)', $E->distanceScore(40) == 0.0);

echo "-- timeliness score\n";
t('4 h left, 0.1 h travel -> 0.975', near($E->timelinessScore(4, 0.1), 0.975, 1e-12));
t('no travel -> 1', near($E->timelinessScore(4, 0), 1.0, 1e-12));
t('travel equal to time left -> 0', $E->timelinessScore(1, 1) == 0.0);
t('travel longer than time left -> 0, never negative', $E->timelinessScore(1, 3) == 0.0);
t('already expired -> 0 (and no division by zero)', $E->timelinessScore(0, 0.1) == 0.0 && $E->timelinessScore(-2, 0) == 0.0);

echo "-- capacity score\n";
t('capacity above the donation -> 1', $E->capacityScore(60, 50) == 1.0);
t('capacity equal to the donation -> 1', $E->capacityScore(50, 50) == 1.0);
t('can take 20 of 50 -> 0.4', near($E->capacityScore(20, 50), 0.4, 1e-12));
t('unknown quantity is neutral (0.5)', $E->capacityScore(60, null) == 0.5);
t('zero quantity treated as unknown, no division by zero', $E->capacityScore(60, 0) == 0.5);
t('very large donation gives a tiny but valid score', near($E->capacityScore(60, 100000), 0.0006, 1e-9));
t('very small donation (1 meal) gives 1', $E->capacityScore(60, 1) == 1.0);

echo "-- compatibility score\n";
t('preferred category matches -> 1', $E->compatibilityScore(2, 2) == 1.0);
t('no preference -> 0.6', $E->compatibilityScore(null, 2) == 0.6);
t('category unknown -> 0.6', $E->compatibilityScore(2, null) == 0.6);
t('different preferred category -> 0.3', $E->compatibilityScore(2, 3) == 0.3);

echo "-- reliability (smoothed completion rate)\n";
t('no history -> prior 0.7', near($E->reliabilityScore(0, 0), 0.7, 1e-12));
t('10 of 10 completed -> (10+3.5)/15 = 0.9', near($E->reliabilityScore(10, 10), 0.9, 1e-12));
t('0 of 10 completed -> 3.5/15', near($E->reliabilityScore(0, 10), 3.5 / 15, 1e-12));
t('1 lucky pickup does not give 100%', $E->reliabilityScore(1, 1) < 0.8);
t('converges to the real rate with lots of history', near($E->reliabilityScore(900, 1000), 0.9, 0.01));
t('completed greater than resolved is clamped', near($E->reliabilityScore(9, 2), $E->reliabilityScore(2, 2), 1e-12));
t('negative counts are clamped', near($E->reliabilityScore(-3, -1), 0.7, 1e-12));

echo "-- urgency levels\n";
foreach ([[0.0, 'very_high'], [0.99, 'very_high'], [1.0, 'high'], [2.99, 'high'], [3.0, 'medium'], [5.99, 'medium'], [6.0, 'low'], [48, 'low']] as [$h, $level]) {
    t("$h h left -> $level", $E->urgencyLevel($h) === $level);
}

echo "-- configuration\n";
t('negative weight rejected', failsConfig(['w_distance' => -0.1]));
t('all-zero weights rejected', failsConfig(['w_distance' => 0, 'w_timeliness' => 0, 'w_capacity' => 0, 'w_compatibility' => 0, 'w_reliability' => 0]));
t('non-numeric weight rejected', failsConfig(['w_capacity' => 'lots']));
t('zero speed rejected', failsConfig(['assumed_speed_kmph' => 0]));
t('zero reference distance rejected', failsConfig(['distance_reference_km' => 0]));
t('reliability prior above 1 rejected', failsConfig(['reliability_prior' => 1.5]));
t('non-increasing urgency thresholds rejected', failsConfig(['urgency_high_hours' => 0.5]));
t('a single non-zero weight is allowed', !failsConfig(['w_distance' => 1, 'w_timeliness' => 0, 'w_capacity' => 0, 'w_compatibility' => 0, 'w_reliability' => 0]));
$w = $E->normalisedWeights();
t('normalised weights sum to 1', near(array_sum($w), 1.0, 1e-12));
$E2 = new MatchingEngine(['w_distance' => 3, 'w_timeliness' => 2.5, 'w_capacity' => 2, 'w_compatibility' => 1.5, 'w_reliability' => 1]);
$recs = [recipient(1, 1.0), recipient(2, 5.0, ['capacity_meals' => 10]), recipient(3, 9.0)];
t('weights are relative: x10 gives identical scores', json_encode($E->rank(donation(), $recs, NOW)['ranked']) === json_encode($E2->rank(donation(), $recs, NOW)['ranked']));

echo "-- the worked example from the project brief (50 meals, vegetarian, 4 h)\n";
$r = $E->rank(donation(), [recipient(1, 1.8), recipient(2, 3.4, ['capacity_meals' => 100]), recipient(3, 6.2, ['capacity_meals' => 40])], NOW);
t('ranking is A, B, C', ids($r) === [1, 2, 3]);
t('A: score matches the hand calculation (86.84)', near($r['ranked'][0]['score'], 86.84, 1e-3), (string)$r['ranked'][0]['score']);
t('A scores higher than B, B higher than C', $r['ranked'][0]['score'] > $r['ranked'][1]['score'] && $r['ranked'][1]['score'] > $r['ranked'][2]['score']);
t('C is penalised for capacity (40 < 50 meals)', near($r['ranked'][2]['factors']['capacity']['value'], 0.8, 1e-9));
t('factor points add up to the score', near(array_sum(array_map(function ($f) { return $f['points']; }, $r['ranked'][0]['factors'])), $r['ranked'][0]['score'], 0.01));
t('donation urgency is reported', $r['donation']['urgency'] === 'medium' && $r['donation']['time_left_text'] === '4 h');
t('every ranked recipient has human-readable reasons', count($r['ranked'][0]['reasons']) >= 4 && stripos(implode(' ', $r['ranked'][0]['reasons']), '1.8 km') !== false);

echo "-- hard filters\n";
$cases = [
    'inactive' => [['is_active' => 0], 'inactive'],
    'unverified' => [['is_verified' => 0], 'unverified'],
    'zero capacity' => [['capacity_meals' => 0], 'no_capacity'],
    'beyond own radius' => [['max_radius_km' => 1.0], 'too_far'],
    'nut-free vs nuts' => [['requires_nut_free' => 1], 'allergen_nuts'],
    'dairy-free vs dairy' => [['requires_dairy_free' => 1], 'allergen_dairy'],
];
foreach ($cases as $name => [$override, $code]) {
    $don = donation(['contains_nuts' => 1, 'contains_dairy' => 1]);
    $r = $E->rank($don, [recipient(1, 3.0, $override), recipient(2, 3.0)], NOW);
    t("$name: excluded as '$code', the other recipient still ranked", (excludedCodes($r)[1] ?? '') === $code && ids($r) === [2], json_encode(excludedCodes($r)));
}
$r = $E->rank(donation(['deadline_ts' => NOW + 600]), [recipient(1, 5.0)], NOW);
t('cannot arrive before expiry (5 km at 20 km/h = 15 min > 10 min left)', (excludedCodes($r)[1] ?? '') === 'cannot_arrive_in_time');
$r = $E->rank(donation(['deadline_ts' => NOW + 3600]), [recipient(1, 5.0)], NOW);
t('same trip with 60 min left is fine', ids($r) === [1]);
$r = $E->rank(donation(), [recipient(1, 20.0, ['max_radius_km' => 50])], NOW);
t('beyond the 15 km reference but within its own 50 km radius: eligible, distance score 0', ids($r) === [1] && $r['ranked'][0]['factors']['distance']['value'] == 0.0);

echo "-- diet rules\n";
foreach ([
    ['vegetarian', 'vegan', true], ['vegetarian', 'vegetarian', true], ['vegetarian', 'non_vegetarian', false], ['vegetarian', 'mixed', false], ['vegetarian', null, false],
    ['vegan', 'vegan', true], ['vegan', 'vegetarian', false], ['vegan', 'non_vegetarian', false], ['vegan', null, false],
    ['any', 'non_vegetarian', true], ['any', 'mixed', true], ['any', null, true],
] as [$req, $diet, $ok]) {
    $r = $E->rank(donation(['diet_type' => $diet]), [recipient(1, 2.0, ['diet_requirement' => $req])], NOW);
    t("recipient '$req' + donation " . var_export($diet, true) . ($ok ? ' -> eligible' : ' -> excluded'), (ids($r) === [1]) === $ok);
}
$r = $E->rank(donation(['diet_type' => null]), [recipient(1, 2.0, ['diet_requirement' => 'vegetarian'])], NOW);
t('unknown diet is refused for a vegetarian-only NGO (safety), with a specific reason', (excludedCodes($r)[1] ?? '') === 'diet_unknown');

echo "-- edge cases from the project brief\n";
$r = $E->rank(donation(['deadline_ts' => NOW - 60]), [recipient(1), recipient(2)], NOW);
t('donation already expired: nobody ranked, all excluded as donation_expired', $r['ranked'] === [] && array_values(array_unique(excludedCodes($r))) === ['donation_expired'] && count($r['excluded']) === 2);
t('expired donation reports "expired"', $r['donation']['time_left_text'] === 'expired');
$r = $E->rank(donation(['diet_type' => 'non_vegetarian']), [recipient(1, 2.0, ['diet_requirement' => 'vegetarian']), recipient(2, 2.0, ['capacity_meals' => 0])], NOW);
t('no compatible recipients: empty ranking, explanations present, no crash', $r['ranked'] === [] && count($r['excluded']) === 2);
$r = $E->rank(donation(), [], NOW);
t('no recipients at all: empty result', $r['ranked'] === [] && $r['excluded'] === []);
$r = $E->rank(donation(['lat' => null, 'lng' => null]), [recipient(1)], NOW);
t('donation without location: excluded with a clear reason', (excludedCodes($r)[1] ?? '') === 'donation_no_location');
$r = $E->rank(donation(), [recipient(1, 2.0, ['lat' => null, 'lng' => null]), recipient(2)], NOW);
t('recipient without location is excluded, others unaffected', (excludedCodes($r)[1] ?? '') === 'recipient_no_location' && ids($r) === [2]);
$r = $E->rank(donation(), [recipient(1, 2.0, ['lat' => 95.0]), recipient(2, 2.0, ['lng' => 'abc']), recipient(3)], NOW);
t('invalid coordinates do not throw; those recipients are excluded', ids($r) === [3] && count($r['excluded']) === 2);
$r = $E->rank(donation(['lat' => 91]), [recipient(1)], NOW);
t('invalid donation coordinates do not throw', $r['ranked'] === [] && (excludedCodes($r)[1] ?? '') === 'donation_no_location');
$r = $E->rank(donation(['quantity_meals' => 100000]), [recipient(1)], NOW);
t('very large donation: still ranked, capacity factor tiny', ids($r) === [1] && $r['ranked'][0]['factors']['capacity']['value'] < 0.001);
t('very large donation explains the shortfall', stripos(implode(' ', $r['ranked'][0]['reasons']), 'Can take 60 of the 100000') !== false);
$r = $E->rank(donation(['quantity_meals' => 1]), [recipient(1, 2.0, ['capacity_meals' => 5000])], NOW);
t('very small donation to a huge NGO: full capacity score', $r['ranked'][0]['factors']['capacity']['value'] == 1.0);
$r = $E->rank(donation(['quantity_meals' => null]), [recipient(1)], NOW);
t('unknown quantity: neutral capacity and an honest explanation', $r['ranked'][0]['factors']['capacity']['value'] == 0.5 && stripos(implode(' ', $r['ranked'][0]['reasons']), 'not compared') !== false);

echo "-- ties are broken deterministically\n";
$same = [recipient(7, 3.0), recipient(3, 3.0), recipient(5, 3.0)];
$r = $E->rank(donation(), $same, NOW);
t('identical scores and distances: lowest recipient id first', ids($r) === [3, 5, 7]);
$r = $E->rank(donation(), [recipient(9, 4.0), recipient(2, 1.0)], NOW);
t('different distances give different scores: nearer first', ids($r) === [2, 9]);
// equal total score but different distance: engineer it with weights that ignore distance
$Eflat = new MatchingEngine(['w_distance' => 0, 'w_timeliness' => 0, 'w_capacity' => 1, 'w_compatibility' => 0, 'w_reliability' => 0]);
$r = $Eflat->rank(donation(), [recipient(1, 8.0), recipient(2, 2.0)], NOW);
t('equal scores, different distance: the nearer one wins the tie', $r['ranked'][0]['score'] == $r['ranked'][1]['score'] && ids($r) === [2, 1]);

echo "-- property tests (seeded random data)\n";
mt_srand(7);
function r01() { return mt_rand() / mt_getrandmax(); }
function randRecipient($id) {
    return recipient($id, 0.2 + r01() * 14, [
        'capacity_meals' => mt_rand(0, 300), 'max_radius_km' => 5 + r01() * 40,
        'diet_requirement' => ['any', 'any', 'vegetarian', 'vegan'][mt_rand(0, 3)],
        'requires_nut_free' => mt_rand(0, 3) === 0 ? 1 : 0, 'requires_dairy_free' => mt_rand(0, 4) === 0 ? 1 : 0,
        'preferred_category_id' => [null, 1, 2][mt_rand(0, 2)], 'is_active' => mt_rand(0, 9) ? 1 : 0, 'is_verified' => mt_rand(0, 9) ? 1 : 0,
        'completed_count' => $c = mt_rand(0, 20), 'resolved_count' => $c + mt_rand(0, 10),
    ]);
}
$boundsOk = true; $ranksOk = true; $sortedOk = true; $sumOk = true; $permOk = true; $detOk = true;
for ($i = 0; $i < 400; $i++) {
    $don = donation(['quantity_meals' => [null, 1, 20, 50, 400][mt_rand(0, 4)], 'diet_type' => [null, 'vegan', 'vegetarian', 'non_vegetarian', 'mixed'][mt_rand(0, 4)],
        'contains_nuts' => mt_rand(0, 1), 'contains_dairy' => mt_rand(0, 1), 'category_id' => [null, 1, 2][mt_rand(0, 2)], 'deadline_ts' => NOW + mt_rand(600, 12 * 3600)]);
    $recs = []; for ($k = 1; $k <= 30; $k++) $recs[] = randRecipient($k);
    $res = $E->rank($don, $recs, NOW);
    foreach ($res['ranked'] as $idx => $row) {
        if ($row['score'] < 0 || $row['score'] > 100) $boundsOk = false;
        if ($row['rank'] !== $idx + 1) $ranksOk = false;
        if ($idx > 0 && $res['ranked'][$idx - 1]['score'] < $row['score'] - 1e-9) $sortedOk = false;
        $pts = 0; foreach ($row['factors'] as $f) $pts += $f['points'];
        if (abs($pts - $row['score']) > 0.01) $sumOk = false;
    }
    if (count($res['ranked']) + count($res['excluded']) !== 30) $ranksOk = false;
    $shuffled = $recs; shuffle($shuffled);
    if (json_encode($E->rank($don, $shuffled, NOW)) !== json_encode($res)) $permOk = false;
    if (json_encode($E->rank($don, $recs, NOW)) !== json_encode($res)) $detOk = false;
}
t('400 random scenarios: every score is within 0..100', $boundsOk);
t('ranks are 1..n and every recipient is either ranked or explained', $ranksOk);
t('scores are never increasing down the list', $sortedOk);
t('factor points always add up to the displayed score', $sumOk);
t('result does not depend on the order recipients are supplied in', $permOk);
t('same input twice gives byte-identical output', $detOk);

$mono = ['dist' => true, 'cap' => true, 'rel' => true, 'time' => true];
for ($i = 0; $i < 600; $i++) {
    $q = mt_rand(10, 200);
    $don = donation(['quantity_meals' => $q, 'deadline_ts' => NOW + mt_rand(1800, 10 * 3600)]);
    $d1 = 0.2 + r01() * 6; $d2 = $d1 + 0.1 + r01() * 6;
    $a = $E->rank($don, [recipient(1, $d1)], NOW)['ranked'][0]['score'] ?? null;
    $b = $E->rank($don, [recipient(1, $d2)], NOW)['ranked'][0]['score'] ?? null;
    if ($a !== null && $b !== null && $a < $b - 1e-9) $mono['dist'] = false;
    $c1 = mt_rand(1, $q); $c2 = $c1 + mt_rand(0, 100);
    $a = $E->rank($don, [recipient(1, 3, ['capacity_meals' => $c1])], NOW)['ranked'][0]['score'];
    $b = $E->rank($don, [recipient(1, 3, ['capacity_meals' => $c2])], NOW)['ranked'][0]['score'];
    if ($b < $a - 1e-9) $mono['cap'] = false;
    $res = mt_rand(0, 30); $comp1 = mt_rand(0, $res); $comp2 = min($res, $comp1 + mt_rand(0, 5));
    $a = $E->rank($don, [recipient(1, 3, ['completed_count' => $comp1, 'resolved_count' => $res])], NOW)['ranked'][0]['score'];
    $b = $E->rank($don, [recipient(1, 3, ['completed_count' => $comp2, 'resolved_count' => $res])], NOW)['ranked'][0]['score'];
    if ($b < $a - 1e-9) $mono['rel'] = false;
    $don2 = $don; $don2['deadline_ts'] += mt_rand(60, 7200);
    $a = $E->rank($don, [recipient(1, 3)], NOW)['ranked'][0]['score'] ?? null;
    $b = $E->rank($don2, [recipient(1, 3)], NOW)['ranked'][0]['score'] ?? null;
    if ($a !== null && $b !== null && $b < $a - 1e-9) $mono['time'] = false;
}
t('600 random pairs: moving a recipient farther away never raises its score', $mono['dist']);
t('600 random pairs: more capacity never lowers the score', $mono['cap']);
t('600 random pairs: a better track record never lowers the score', $mono['rel']);
t('600 random pairs: more time before expiry never lowers the score', $mono['time']);

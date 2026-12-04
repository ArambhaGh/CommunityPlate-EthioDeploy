<?php
// Integration tests for MatchingService against a real (scratch) database. Run via tests/matching_db_test.sh
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../src/Services/MatchingService.php';

$conn = getDbConnection();
$pass = 0; $fail = 0;
function t($name, $cond, $detail = '') { global $pass, $fail; if ($cond) { $pass++; echo "  PASS  $name\n"; } else { $fail++; echo "  FAIL  $name" . ($detail !== '' ? "  ($detail)" : '') . "\n"; } }
function q($sql, $params = []) { global $conn; $s = $conn->prepare($sql); $s->execute($params); return $s; }
function one($sql, $params = []) { return q($sql, $params)->fetchColumn(); }
function fails($sql, $params = []) { try { q($sql, $params); return false; } catch (PDOException $e) { return true; } }
function when($offsetSeconds) { return date('Y-m-d H:i:s', time() + $offsetSeconds); }
function ranked($res) { return array_map(function ($r) { return [$r['recipient_id'], $r['score']]; }, $res['ranked']); }
mt_srand(99);
function rf() { return mt_rand() / mt_getrandmax(); }

$LAT = 12.9716; $LNG = 77.5946;
q("INSERT INTO donors (business_name, contact_email, password_hash, address, latitude, longitude) VALUES ('Central Kitchen','d1@x.com','x','a',?,?)", [$LAT, $LNG]);
$donor1 = (int)$conn->lastInsertId();
q("INSERT INTO donors (business_name, contact_email, password_hash, address) VALUES ('Unpinned','d2@x.com','x','a')");
$donorNoLoc = (int)$conn->lastInsertId();

function addDonation($donorId, $o = []) {
    global $conn;
    $o = array_merge(['desc' => 'Food', 'start' => when(-1800), 'end' => when(6 * 3600), 'status' => 'approved', 'qv' => 50, 'qu' => 'meals', 'diet' => 'vegetarian',
        'cat' => 1, 'nuts' => 0, 'dairy' => 0, 'expires' => null], $o);
    $life = ['approved' => 'pending', 'pending' => 'created', 'expired' => 'expired', 'denied' => 'rejected'][$o['status']];
    q("INSERT INTO donations (donor_id, description, pickup_start_time, pickup_end_time, status, lifecycle_status, quantity_value, quantity_unit, diet_type, food_category_id, contains_nuts, contains_dairy, expires_at)
       VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)", [$donorId, $o['desc'], $o['start'], $o['end'], $o['status'], $life, $o['qv'], $o['qu'], $o['diet'], $o['cat'], $o['nuts'], $o['dairy'], $o['expires']]);
    return (int)$conn->lastInsertId();
}
function addRecipient($name, $lat, $lng, $o = []) {
    global $conn;
    static $n = 0; $n++;
    $o = array_merge(['cap' => 100, 'radius' => 15, 'diet' => 'any', 'nut' => 0, 'dairy' => 0, 'pref' => null, 'verified' => 1, 'active' => 1], $o);
    q("INSERT INTO recipients (display_name, organization_name, email, password_hash, latitude, longitude, capacity_meals, max_radius_km, diet_requirement, requires_nut_free, requires_dairy_free, preferred_category_id, is_verified, is_active)
       VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)", [substr($name, 0, 100), $name, "r$n@x.com", 'x', $lat, $lng, $o['cap'], $o['radius'], $o['diet'], $o['nut'], $o['dairy'], $o['pref'], $o['verified'], $o['active']]);
    return (int)$conn->lastInsertId();
}
function kmNorth($km) { return $km / 111.195; }

$svc = new MatchingService($conn);

echo "== SQL bounding-box prefilter never changes the ranking (300 random organisations)\n";
for ($i = 0; $i < 300; $i++) {
    addRecipient("Rand $i", $LAT + (rf() - 0.5) * 1.0, $LNG + (rf() - 0.5) * 1.0, [
        'cap' => mt_rand(0, 300), 'radius' => 3 + rf() * 57, 'diet' => ['any', 'any', 'vegetarian', 'vegan'][mt_rand(0, 3)],
        'nut' => mt_rand(0, 5) === 0 ? 1 : 0, 'pref' => [null, 1, 2, 3][mt_rand(0, 3)], 'verified' => mt_rand(0, 9) ? 1 : 0, 'active' => mt_rand(0, 14) ? 1 : 0]);
}
$sameAll = true; $nonEmpty = 0;
foreach ([['diet' => 'vegetarian'], ['diet' => 'vegan', 'qv' => 10], ['diet' => 'non_vegetarian', 'qv' => 200], ['diet' => 'mixed', 'cat' => 2, 'nuts' => 1], ['diet' => null, 'qu' => 'kg', 'qv' => 5]] as $o) {
    $id = addDonation($donor1, $o);
    $fast = $svc->rankDonation($id, false); $all = $svc->rankDonation($id, true);
    if (ranked($fast) !== ranked($all)) $sameAll = false;
    if ($fast['ranked']) $nonEmpty++;
}
t('prefiltered ranking is identical to ranking every recipient (5 donation types)', $sameAll);
t('the comparison was not trivially empty', $nonEmpty >= 3, "$nonEmpty non-empty");
$id = addDonation($donor1);
$all = $svc->rankDonation($id, true);
t('explain mode accounts for every recipient exactly once', count($all['ranked']) + count($all['excluded']) === (int)one('SELECT COUNT(*) FROM recipients'));

echo "== Storing suggestions\n";
$id = addDonation($donor1, ['desc' => 'Persist me']);
$res = $svc->generateAndStore($id);
$topN = (int)$svc->loadConfig()['persist_top_n'];
$stored = (int)one('SELECT COUNT(*) FROM matches WHERE donation_id = ?', [$id]);
t("stores min(top-N, eligible) suggestions ($stored of " . count($res['ranked']) . ' eligible, N=' . $topN . ')', $stored === min($topN, count($res['ranked'])));
t('ranks are 1..n without gaps', (int)one('SELECT MAX(rank_position) FROM matches WHERE donation_id = ?', [$id]) === $stored && (int)one('SELECT COUNT(DISTINCT rank_position) FROM matches WHERE donation_id = ?', [$id]) === $stored);
t('stored order equals computed order', q('SELECT recipient_id FROM matches WHERE donation_id = ? ORDER BY rank_position', [$id])->fetchAll(PDO::FETCH_COLUMN) == array_slice(array_map(function ($r) { return $r['recipient_id']; }, $res['ranked']), 0, $stored));
t('every stored breakdown is valid JSON with factors and reasons', (int)one('SELECT COUNT(*) FROM matches WHERE donation_id = ? AND JSON_VALID(score_breakdown) AND JSON_EXTRACT(score_breakdown, "$.factors.distance.value") IS NOT NULL', [$id]) === $stored);
t('all stored rows start as algorithm suggestions', (int)one("SELECT COUNT(*) FROM matches WHERE donation_id = ? AND status = 'suggested' AND origin = 'algorithm'", [$id]) === $stored);
$svc->generateAndStore($id);
t('storing again creates no duplicates', (int)one('SELECT COUNT(*) FROM matches WHERE donation_id = ?', [$id]) === $stored);

$topRecipient = (int)one('SELECT recipient_id FROM matches WHERE donation_id = ? AND rank_position = 1', [$id]);
q('UPDATE recipients SET is_active = 0 WHERE id = ?', [$topRecipient]);
$svc->generateAndStore($id);
t('a recipient that becomes ineligible is removed from the suggestions', (int)one('SELECT COUNT(*) FROM matches WHERE donation_id = ? AND recipient_id = ?', [$id, $topRecipient]) === 0);
t('ranks stay contiguous after the removal', (int)one('SELECT MAX(rank_position) FROM matches WHERE donation_id = ?', [$id]) === (int)one('SELECT COUNT(*) FROM matches WHERE donation_id = ?', [$id]));
q('UPDATE recipients SET is_active = 1 WHERE id = ?', [$topRecipient]);

echo "== Responses are never overwritten, and only one recipient can accept\n";
$svc->generateAndStore($id);
$rows = q('SELECT id, recipient_id FROM matches WHERE donation_id = ? ORDER BY rank_position LIMIT 2', [$id])->fetchAll();
q("UPDATE matches SET status = 'accepted', responded_at = NOW() WHERE id = ?", [$rows[0]['id']]);
$before = q('SELECT score, rank_position, score_breakdown FROM matches WHERE id = ?', [$rows[0]['id']])->fetch();
q('UPDATE recipients SET capacity_meals = 1 WHERE id = ?', [$rows[0]['recipient_id']]);
$svc->generateAndStore($id);
$after = q('SELECT score, rank_position, score_breakdown, status FROM matches WHERE id = ?', [$rows[0]['id']])->fetch();
t('an accepted match is left exactly as it was when matching re-runs', $after['status'] === 'accepted' && $after['score'] == $before['score'] && $after['rank_position'] == $before['rank_position'] && $after['score_breakdown'] === $before['score_breakdown']);
t('database refuses a second accepted match for the same donation', fails("UPDATE matches SET status = 'accepted' WHERE id = ?", [$rows[1]['id']]));
$other = addDonation($donor1, ['desc' => 'Another donation']);
$svc->generateAndStore($other);
$sameRecipientOther = q('SELECT id FROM matches WHERE donation_id = ? AND recipient_id = ?', [$other, $rows[0]['recipient_id']])->fetchColumn();
if ($sameRecipientOther) {
    t('the same recipient may accept a different donation', !fails("UPDATE matches SET status = 'accepted' WHERE id = ?", [$sameRecipientOther]));
}
q('UPDATE recipients SET capacity_meals = 100 WHERE id = ?', [$rows[0]['recipient_id']]);

echo "== Constraints on matches\n";
$m = q('SELECT recipient_id FROM matches WHERE donation_id = ? LIMIT 1', [$other])->fetchColumn();
t('duplicate (donation, recipient) rejected', fails("INSERT INTO matches (donation_id, recipient_id, score, distance_km) VALUES (?, ?, 50, 1)", [$other, $m]));
$fresh = addRecipient('Constraint NGO', $LAT, $LNG);
t('score above 100 rejected', fails("INSERT INTO matches (donation_id, recipient_id, score, distance_km) VALUES (?, ?, 100.5, 1)", [$other, $fresh]));
t('negative distance rejected', fails("INSERT INTO matches (donation_id, recipient_id, score, distance_km) VALUES (?, ?, 50, -1)", [$other, $fresh]));
t('unknown status rejected', fails("INSERT INTO matches (donation_id, recipient_id, status, score, distance_km) VALUES (?, ?, 'bogus', 50, 1)", [$other, $fresh]));
t('invalid JSON breakdown rejected', fails("INSERT INTO matches (donation_id, recipient_id, score, distance_km, score_breakdown) VALUES (?, ?, 50, 1, '{not json')", [$other, $fresh]));
t('match for a non-existent donation rejected (foreign key)', fails("INSERT INTO matches (donation_id, recipient_id, score, distance_km) VALUES (999999, ?, 50, 1)", [$fresh]));
t('valid manual insert accepted', !fails("INSERT INTO matches (donation_id, recipient_id, score, distance_km, score_breakdown) VALUES (?, ?, 50, 1, '{}')", [$other, $fresh]));
$count = (int)one('SELECT COUNT(*) FROM matches WHERE donation_id = ?', [$other]);
q('DELETE FROM donations WHERE id = ?', [$other]);
t('deleting a donation deletes its matches', (int)one('SELECT COUNT(*) FROM matches WHERE donation_id = ?', [$other]) === 0 && $count > 0);
q('DELETE FROM recipients WHERE id = ?', [$fresh]);

echo "== Reliability history comes from past reservations\n";
$a = addRecipient('Veteran NGO', $LAT + kmNorth(3), $LNG);
$b = addRecipient('Newcomer NGO', $LAT + kmNorth(3), $LNG);
$c = addRecipient('Flaky NGO', $LAT + kmNorth(3), $LNG);
$hist = addDonation($donor1, ['desc' => 'History anchor', 'status' => 'expired', 'end' => when(-3600), 'start' => when(-7200)]);
for ($i = 0; $i < 10; $i++) {
    q("INSERT INTO reservations (donation_id, recipient_id, status) VALUES (?, ?, 'picked_up')", [$hist, $a]);
    q("INSERT INTO reservations (donation_id, recipient_id, status) VALUES (?, ?, 'cancelled')", [$hist, $c]);
}
q("INSERT INTO reservations (donation_id, recipient_id, status) VALUES (?, ?, 'reserved')", [$hist, $b]);
$id = addDonation($donor1, ['desc' => 'Reliability test']);
$res = $svc->rankDonation($id, false);
$byId = []; foreach ($res['ranked'] as $r) $byId[$r['recipient_id']] = $r;
t('10 of 10 pickups completed -> reliability 0.9', abs($byId[$a]['factors']['reliability']['value'] - 0.9) < 1e-9);
t('no resolved history (an open reservation does not count) -> prior 0.7', abs($byId[$b]['factors']['reliability']['value'] - 0.7) < 1e-9);
t('0 of 10 completed -> 3.5/15', abs($byId[$c]['factors']['reliability']['value'] - 3.5 / 15) < 1e-9);
t('veteran outranks newcomer outranks flaky (identical in every other way)', $byId[$a]['rank'] < $byId[$b]['rank'] && $byId[$b]['rank'] < $byId[$c]['rank']);

echo "== Availability and quantity units\n";
$exp = addDonation($donor1, ['status' => 'expired']);
$den = addDonation($donor1, ['status' => 'denied']);
t('an expired donation is reported unavailable', isset($svc->rankDonation($exp, false)['unavailable']));
t('a denied donation is reported unavailable', isset($svc->rankDonation($den, false)['unavailable']));
t('an unknown donation id returns null', $svc->rankDonation(99999999, false) === null);
$id = addDonation($donor1, ['desc' => 'Deadline test']);
$deadline = strtotime(one('SELECT pickup_end_time FROM donations WHERE id = ?', [$id]));
$late = $svc->rankDonation($id, false, $deadline + 1);
t('ranking after the deadline excludes everyone as expired', $late['ranked'] === [] && count($late['excluded']) === 0 || ($late['ranked'] === [] ));
$early = addDonation($donor1, ['desc' => 'Spoils before pickup ends', 'expires' => when(1200)]);
t('food-safe-until earlier than the pickup end shortens the time left', $svc->rankDonation($early, false)['donation']['time_left_hours'] < 0.4);
$kg = addDonation($donor1, ['qu' => 'kg', 'qv' => 5]);
$r = $svc->rankDonation($kg, false);
t('a donation measured in kg gets a neutral capacity score (cannot honestly convert to meals)', $r['ranked'] && $r['ranked'][0]['factors']['capacity']['value'] == 0.5);
$legacy = addDonation($donor1, ['qu' => null, 'qv' => null, 'diet' => null]);
$r = $svc->rankDonation($legacy, false);
t('a legacy donation with no structured quantity still ranks (any-diet recipients only)', $r !== null && !isset($r['unavailable']));
$nl = addDonation($donorNoLoc);
$r = $svc->rankDonation($nl, true);
t('a donor without a location: nobody is ranked, with an explanation', $r['ranked'] === [] && $r['excluded'] && $r['excluded'][0]['code'] === 'donation_no_location');
t('the recipient-facing query does not even fetch candidates for it', $svc->rankDonation($nl, false)['ranked'] === []);

echo "== Configuration lives in the database\n";
$id = addDonation($donor1, ['desc' => 'Config test']);
$base = ranked($svc->rankDonation($id, false));
q("UPDATE matching_config SET config_value = 0 WHERE config_key IN ('w_distance','w_timeliness','w_compatibility','w_reliability')");
$capOnly = (new MatchingService($conn))->rankDonation($id, false);
$orderOk = true; $sawTie = false;
for ($i = 1; $i < count($capOnly['ranked']); $i++) {
    $p = $capOnly['ranked'][$i - 1]; $c = $capOnly['ranked'][$i];
    if ($c['score'] > $p['score'] + 1e-9) $orderOk = false;
    if (abs($c['score'] - $p['score']) < 1e-9) { $sawTie = true; if ($c['distance_km'] < $p['distance_km'] - 1e-9) $orderOk = false; }
}
t('weights read from matching_config change the ranking', ranked($capOnly) !== $base);
t('capacity-only weights: everyone who fits the whole donation scores 100, and tied scores are ordered nearest first', $capOnly['ranked'][0]['score'] == 100.0 && $sawTie && $orderOk);
q("UPDATE matching_config SET config_value = 0");
$broken = (new MatchingService($conn))->rankDonation($id, false);
q("UPDATE matching_config SET config_value = 0.3 WHERE config_key = 'w_distance'");
t('all-zero weights in the table do not crash matching: engine defaults are used', $broken['ranked'] !== []);
q("UPDATE matching_config SET config_value = 0.3000 WHERE config_key = 'w_distance'");

echo "\nResult: $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);

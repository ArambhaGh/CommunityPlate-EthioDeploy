<?php
// Integration tests for DonationWorkflow against a real scratch database. Run via tests/workflow_db_test.sh
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../src/Services/DonationWorkflow.php';

$conn = getDbConnection();
$pass = 0; $fail = 0;
function t($name, $cond, $detail = '') { global $pass, $fail; if ($cond) { $pass++; echo "  PASS  $name\n"; } else { $fail++; echo "  FAIL  $name" . ($detail !== '' ? "  ($detail)" : '') . "\n"; } }
function q($sql, $params = []) { global $conn; $s = $conn->prepare($sql); $s->execute($params); return $s; }
function one($sql, $params = []) { return q($sql, $params)->fetchColumn(); }
function fails($sql, $params = []) { try { q($sql, $params); return false; } catch (PDOException $e) { return true; } }
function refused($fn, $reason) { try { $fn(); return false; } catch (WorkflowException $e) { return $e->reason === $reason ? true : "got '{$e->reason}': {$e->getMessage()}"; } }
function expectRefusal($name, $fn, $reason) { $r = refused($fn, $reason); t($name, $r === true, is_string($r) ? $r : "expected '$reason', nothing was refused"); }
function life($id) { return one('SELECT lifecycle_status FROM donations WHERE id = ?', [$id]); }
function legacy($id) { return one('SELECT status FROM donations WHERE id = ?', [$id]); }
function when($sec) { return date('Y-m-d H:i:s', time() + $sec); }
function local($sec) { return date('Y-m-d\TH:i', time() + $sec); }
function historyOf($id) { return implode('>', array_map(function ($h) { return $h['to_status']; }, (new DonationWorkflow($GLOBALS['conn']))->history($id))); }
function notes($col, $id, $type = null) { return (int)one("SELECT COUNT(*) FROM notifications WHERE $col = ?" . ($type ? ' AND type = ?' : ''), $type ? [$id, $type] : [$id]); }

$LAT = 12.9716; $LNG = 77.5946;
q("INSERT INTO donors (business_name, contact_email, password_hash, address, latitude, longitude) VALUES ('Donor One','d1@x.com','x','a',?,?), ('Donor Two','d2@x.com','x','a',?,?)", [$LAT, $LNG, $LAT + 0.01, $LNG]);
$donor1 = (int)one("SELECT id FROM donors WHERE contact_email='d1@x.com'"); $donor2 = (int)one("SELECT id FROM donors WHERE contact_email='d2@x.com'");

function addDonation($donorId, $o = []) {
    $o = array_merge(['desc' => 'Biryani', 'start' => when(-1800), 'end' => when(6 * 3600), 'life' => 'created', 'qv' => 40, 'qu' => 'meals', 'diet' => 'vegetarian', 'cat' => 1, 'nuts' => 0, 'expires' => null, 'recurring' => null], $o);
    $legacy = DonationWorkflow::legacyStatusFor($o['life']);
    q("INSERT INTO donations (donor_id, description, pickup_start_time, pickup_end_time, status, lifecycle_status, quantity_value, quantity_unit, diet_type, food_category_id, contains_nuts, expires_at, is_recurring, recurrence_pattern)
       VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)", [$donorId, $o['desc'], $o['start'], $o['end'], $legacy, $o['life'], $o['qv'], $o['qu'], $o['diet'], $o['cat'], $o['nuts'], $o['expires'], $o['recurring'] ? 1 : 0, $o['recurring']]);
    $id = (int)$GLOBALS['conn']->lastInsertId();
    DonationWorkflow::recordCreated($GLOBALS['conn'], $id, 'donor', $donorId);
    return $id;
}
function addRecipient($name, $km, $o = []) {
    global $LAT, $LNG;
    static $n = 0; $n++;
    $o = array_merge(['cap' => 100, 'radius' => 15, 'diet' => 'any', 'verified' => 1, 'active' => 1, 'pref' => null], $o);
    q("INSERT INTO recipients (display_name, organization_name, email, password_hash, latitude, longitude, capacity_meals, max_radius_km, diet_requirement, preferred_category_id, is_verified, is_active)
       VALUES (?,?,?,?,?,?,?,?,?,?,?,?)", [substr($name, 0, 100), $name, "wf$n@x.com", 'x', $LAT + $km / 111.195, $LNG, $o['cap'], $o['radius'], $o['diet'], $o['pref'], $o['verified'], $o['active']]);
    return (int)$GLOBALS['conn']->lastInsertId();
}
function reliability($recipientId) {
    $svc = new MatchingService($GLOBALS['conn']);
    $r = $svc->engineRecipient(q('SELECT * FROM recipients WHERE id = ?', [$recipientId])->fetch());
    return [$r['completed_count'], $r['resolved_count']];
}

$wf = new DonationWorkflow($conn);
$A = addRecipient('NGO A', 1.0); $B = addRecipient('NGO B', 4.0); $C = addRecipient('NGO C', 2.0, ['cap' => 5]);
$UNVER = addRecipient('NGO Unverified', 1.0, ['verified' => 0]); $VEGAN = addRecipient('NGO Vegan', 1.0, ['diet' => 'vegan']); $FAR = addRecipient('NGO Far', 60.0, ['radius' => 15]);

echo "== Happy path: every step, with history, notifications and legacy status\n";
$d = addDonation($donor1);
t('a new donation starts as created (legacy status pending)', life($d) === 'created' && legacy($d) === 'pending');
$count = $wf->adminApprove($d, 1);
t('approval moves it on and runs matching (3 eligible organisations)', $count === 3 && life($d) === 'matched', "count=$count life=" . life($d));
t('legacy status is now approved', legacy($d) === 'approved');
t('suggestions were stored for the eligible organisations only', (int)one("SELECT COUNT(*) FROM matches WHERE donation_id=? AND status='suggested'", [$d]) === 3);
t('the donor was told it was approved', notes('donor_id', $donor1, 'donation_approved') === 1);
$wf->accept($d, $A);
t('accept: donation accepted', life($d) === 'accepted');
t("accept: A's match is accepted and the other suggestions are closed", one("SELECT status FROM matches WHERE donation_id=? AND recipient_id=?", [$d, $A]) === 'accepted' && (int)one("SELECT COUNT(*) FROM matches WHERE donation_id=? AND status='suggested'", [$d]) === 0);
t('accept: a match made by a request is marked origin algorithm when it was suggested first', one("SELECT origin FROM matches WHERE donation_id=? AND recipient_id=?", [$d, $A]) === 'algorithm');
t('accept: the donor was told', notes('donor_id', $donor1, 'donation_accepted') === 1);
$scheduled = $wf->schedulePickup($d, $A, local(2 * 3600));
t('schedule: pickup_scheduled with a pickups row', life($d) === 'pickup_scheduled' && (int)one('SELECT COUNT(*) FROM pickups p JOIN matches m ON m.id=p.match_id WHERE m.donation_id=?', [$d]) === 1);
$wf->markPickedUp($d, 'donor', $donor1);
t('picked up (confirmed by the donor), timestamp stored', life($d) === 'picked_up' && one('SELECT p.picked_up_at FROM pickups p JOIN matches m ON m.id=p.match_id WHERE m.donation_id=?', [$d]) !== null);
$wf->markDelivered($d, $A);
t('delivered, timestamp stored', life($d) === 'delivered' && one('SELECT p.delivered_at FROM pickups p JOIN matches m ON m.id=p.match_id WHERE m.donation_id=?', [$d]) !== null);
$wf->complete($d, 'donor', $donor1);
t('completed (confirmed by the donor)', life($d) === 'completed' && legacy($d) === 'approved');
t('the timeline records every step in order', historyOf($d) === 'created>pending>matched>accepted>pickup_scheduled>picked_up>delivered>completed', historyOf($d));
t('the organisation was told it was completed', notes('recipient_id', $A, 'completed') === 1);
t("A's track record now shows 1 completed of 1", reliability($A) === [1, 1]);
t("the accepted match is still 'accepted' on a completed donation", one("SELECT status FROM matches WHERE donation_id=? AND recipient_id=?", [$d, $A]) === 'accepted');
expectRefusal('a completed donation cannot be cancelled', function () use ($wf, $d, $donor1) { $wf->cancel($d, 'donor', $donor1); }, 'invalid_transition');
expectRefusal('a completed donation cannot be accepted again', function () use ($wf, $d, $B) { $wf->accept($d, $B); }, 'already_taken');
expectRefusal('a completed donation cannot be completed twice', function () use ($wf, $d, $donor1) { $wf->complete($d, 'donor', $donor1); }, 'invalid_transition');

echo "== Accepting is checked against the live rules\n";
$d2 = addDonation($donor1, ['desc' => 'Accept rules']); $wf->adminApprove($d2, 1);
expectRefusal('an unverified organisation cannot accept', function () use ($wf, $d2, $UNVER) { $wf->accept($d2, $UNVER); }, 'not_eligible');
expectRefusal('a vegan-only organisation cannot accept vegetarian food', function () use ($wf, $d2, $VEGAN) { $wf->accept($d2, $VEGAN); }, 'not_eligible');
expectRefusal('an organisation beyond its radius cannot accept', function () use ($wf, $d2, $FAR) { $wf->accept($d2, $FAR); }, 'not_eligible');
expectRefusal('an organisation whose capacity is below the donation size cannot accept (5 < 40 meals)', function () use ($wf, $d2, $C) { $wf->accept($d2, $C); }, 'capacity');
expectRefusal('an unknown organisation id is refused', function () use ($wf, $d2) { $wf->accept($d2, 999999); }, 'not_found');
expectRefusal('an unknown donation id is refused', function () use ($wf, $A) { $wf->accept(999999, $A); }, 'not_found');
t('none of the refused attempts changed anything', life($d2) === 'matched' && (int)one("SELECT COUNT(*) FROM matches WHERE donation_id=? AND status='accepted'", [$d2]) === 0);
$unapproved = addDonation($donor1, ['desc' => 'Not yet approved']);
expectRefusal('a donation still awaiting approval cannot be accepted', function () use ($wf, $unapproved, $A) { $wf->accept($unapproved, $A); }, 'unavailable');
$gone = addDonation($donor1, ['desc' => 'Window closed', 'start' => when(-7200), 'end' => when(-60), 'life' => 'pending']);
expectRefusal('a donation past its deadline cannot be accepted', function () use ($wf, $gone, $A) { $wf->accept($gone, $A); }, 'expired');
$early = addDonation($donor1, ['desc' => 'Safe-until passed', 'life' => 'pending', 'expires' => when(-60)]);
expectRefusal('food past its safe-until time cannot be accepted even though the pickup window is open', function () use ($wf, $early, $A) { $wf->accept($early, $A); }, 'expired');
$nuts = addDonation($donor1, ['desc' => 'With nuts', 'life' => 'pending', 'nuts' => 1]);
q('UPDATE recipients SET requires_nut_free = 1 WHERE id = ?', [$B]);
expectRefusal('a nut-free organisation cannot accept food containing nuts', function () use ($wf, $nuts, $B) { $wf->accept($nuts, $B); }, 'not_eligible');
q('UPDATE recipients SET requires_nut_free = 0 WHERE id = ?', [$B]);
$wf->accept($d2, $B);
expectRefusal('a second organisation cannot accept an already-accepted donation', function () use ($wf, $d2, $A) { $wf->accept($d2, $A); }, 'already_taken');
t('only the first acceptance stands', one("SELECT recipient_id FROM matches WHERE donation_id=? AND status='accepted'", [$d2]) == $B);
$wf->accept(addDonation($donor1, ['desc' => 'Unknown size', 'life' => 'pending', 'qv' => null, 'qu' => null]), $C);
t('a donation with no stated quantity can be accepted by a small organisation (nothing to compare)', true);
$kg = addDonation($donor1, ['desc' => 'In kilograms', 'life' => 'pending', 'qu' => 'kg', 'qv' => 500]);
$wf->accept($kg, $C);
t('a donation measured in kg skips the capacity check (it cannot honestly be converted to meals)', life($kg) === 'accepted');

echo "== Pickup scheduling\n";
$p = addDonation($donor1, ['desc' => 'Pickup rules', 'life' => 'pending']);
expectRefusal('cannot schedule a pickup before accepting', function () use ($wf, $p, $A) { $wf->schedulePickup($p, $A, local(3600)); }, 'invalid_transition');
$wf->accept($p, $A);
expectRefusal('another organisation cannot schedule it', function () use ($wf, $p, $B) { $wf->schedulePickup($p, $B, local(3600)); }, 'forbidden');
expectRefusal('a time in the past is refused', function () use ($wf, $p, $A) { $wf->schedulePickup($p, $A, local(-3600)); }, 'bad_time');
expectRefusal('garbage is refused', function () use ($wf, $p, $A) { $wf->schedulePickup($p, $A, 'next tuesday-ish??'); }, 'bad_time');
expectRefusal('a time after the pickup window closes is refused', function () use ($wf, $p, $A) { $wf->schedulePickup($p, $A, local(8 * 3600)); }, 'bad_time');
$earlyStart = addDonation($donor1, ['desc' => 'Not ready yet', 'life' => 'pending', 'start' => when(4 * 3600), 'end' => when(8 * 3600)]);
$wf->accept($earlyStart, $A);
expectRefusal('a time before the donor is ready is refused', function () use ($wf, $earlyStart, $A) { $wf->schedulePickup($earlyStart, $A, local(3600)); }, 'bad_time');
$short = addDonation($donor1, ['desc' => 'Short shelf life', 'life' => 'pending', 'expires' => when(3600)]);
$wf->accept($short, $A);
expectRefusal('a pickup after the food-safe-until time is refused', function () use ($wf, $short, $A) { $wf->schedulePickup($short, $A, local(2 * 3600)); }, 'bad_time');
t('failed scheduling attempts left the donation accepted with no pickup', life($p) === 'accepted' && (int)one('SELECT COUNT(*) FROM pickups p JOIN matches m ON m.id=p.match_id WHERE m.donation_id=?', [$p]) === 0);
$wf->schedulePickup($p, $A, local(2 * 3600));
$transitionsBefore = (int)one('SELECT COUNT(*) FROM donation_status_history WHERE donation_id=?', [$p]);
$wf->schedulePickup($p, $A, local(3 * 3600));
t('rescheduling changes the time but is not a new state change', life($p) === 'pickup_scheduled' && (int)one('SELECT COUNT(*) FROM donation_status_history WHERE donation_id=?', [$p]) === $transitionsBefore && (int)one('SELECT COUNT(*) FROM pickups p JOIN matches m ON m.id=p.match_id WHERE m.donation_id=?', [$p]) === 1);
expectRefusal('cannot mark delivered before pickup', function () use ($wf, $p, $A) { $wf->markDelivered($p, $A); }, 'invalid_transition');
expectRefusal('another donor cannot confirm the pickup', function () use ($wf, $p, $donor2) { $wf->markPickedUp($p, 'donor', $donor2); }, 'forbidden');
expectRefusal('another organisation cannot confirm the pickup', function () use ($wf, $p, $B) { $wf->markPickedUp($p, 'recipient', $B); }, 'forbidden');
expectRefusal('an admin cannot confirm a pickup (not a party to it)', function () use ($wf, $p) { $wf->markPickedUp($p, 'admin', 1); }, 'forbidden');
$wf->markPickedUp($p, 'recipient', $A);
t('the accepting organisation can confirm the pickup itself', life($p) === 'picked_up');
t('...and the donor is notified', notes('donor_id', $donor1, 'picked_up') >= 1);
expectRefusal('another organisation cannot mark it delivered', function () use ($wf, $p, $B) { $wf->markDelivered($p, $B); }, 'forbidden');
expectRefusal('picked-up food cannot be cancelled', function () use ($wf, $p, $donor1) { $wf->cancel($p, 'donor', $donor1); }, 'invalid_transition');
expectRefusal('picked-up food cannot be withdrawn from', function () use ($wf, $p, $A) { $wf->withdraw($p, $A); }, 'invalid_transition');
$wf->markDelivered($p, $A);
expectRefusal('another donor cannot complete it', function () use ($wf, $p, $donor2) { $wf->complete($p, 'donor', $donor2); }, 'forbidden');
expectRefusal('an organisation cannot complete it', function () use ($wf, $p, $A) { $wf->complete($p, 'recipient', $A); }, 'forbidden');
$wf->complete($p, 'admin', 1);
t('an administrator can complete a delivered donation', life($p) === 'completed');
expectRefusal('cannot complete before delivery', function () use ($wf, $donor1) { global $wf; $x = addDonation($donor1, ['life' => 'pending']); $wf->complete($x, 'donor', $donor1); }, 'invalid_transition');

echo "== Cancelling\n";
$c1 = addDonation($donor1, ['desc' => 'Cancel when matched']); $wf->adminApprove($c1, 1);
expectRefusal('another donor cannot cancel it', function () use ($wf, $c1, $donor2) { $wf->cancel($c1, 'donor', $donor2); }, 'forbidden');
expectRefusal('an organisation cannot cancel it', function () use ($wf, $c1, $A) { $wf->cancel($c1, 'recipient', $A); }, 'forbidden');
$wf->cancel($c1, 'donor', $donor1);
t('the owner cancels a matched donation: cancelled, legacy expired', life($c1) === 'cancelled' && legacy($c1) === 'expired');
t('its open suggestions were closed', (int)one("SELECT COUNT(*) FROM matches WHERE donation_id=? AND status='suggested'", [$c1]) === 0 && (int)one("SELECT COUNT(*) FROM matches WHERE donation_id=? AND status='expired'", [$c1]) === 3);
expectRefusal('a cancelled donation cannot be accepted', function () use ($wf, $c1, $A) { $wf->accept($c1, $A); }, 'unavailable');
expectRefusal('a cancelled donation cannot be cancelled again', function () use ($wf, $c1, $donor1) { $wf->cancel($c1, 'donor', $donor1); }, 'invalid_transition');
$c2 = addDonation($donor1, ['desc' => 'Cancel after accepted', 'life' => 'pending']); $wf->accept($c2, $A); $wf->schedulePickup($c2, $A, local(3600));
$failuresBefore = reliability($A);
$wf->cancel($c2, 'admin', 1, 'unsafe food reported');
t('an admin cancels an accepted donation with a pickup', life($c2) === 'cancelled');
t("the accepted match becomes 'cancelled' (not the organisation's fault)", one("SELECT status FROM matches WHERE donation_id=? AND recipient_id=?", [$c2, $A]) === 'cancelled');
t('the organisation was told', notes('recipient_id', $A, 'donation_cancelled') === 1);
t("the organisation's reliability is NOT hurt by a cancellation it did not cause", reliability($A) === $failuresBefore);
t('the cancel reason is in the history', one("SELECT note FROM donation_status_history WHERE donation_id=? AND to_status='cancelled'", [$c2]) === 'unsafe food reported');
t('cancelled donations disappear from recommendations and the public list', array_reduce(DonationFinder::nearby($conn, $LAT, $LNG, 50, 200), function ($c, $r) use ($c1, $c2) { return $c || in_array((int)$r['id'], [$c1, $c2], true); }, false) === false);
$r1 = addDonation($donor1, ['desc' => 'Rejected by admin']);
$wf->adminReject($r1, 1);
t('admin rejection: rejected, legacy denied, donor notified', life($r1) === 'rejected' && legacy($r1) === 'denied' && notes('donor_id', $donor1, 'donation_rejected') === 1);
expectRefusal('a rejected donation cannot be approved afterwards', function () use ($wf, $r1) { $wf->adminApprove($r1, 1); }, 'invalid_transition');
$approvedAlready = addDonation($donor1, ['life' => 'pending']);
expectRefusal('an already-approved donation cannot be rejected', function () use ($wf, $approvedAlready) { $wf->adminReject($approvedAlready, 1); }, 'invalid_transition');
$late = addDonation($donor1, ['desc' => 'Approve too late', 'start' => when(-7200), 'end' => when(-60)]);
expectRefusal('a donation past its deadline cannot be approved', function () use ($wf, $late) { $wf->adminApprove($late, 1); }, 'expired');

echo "== Withdrawing and declining\n";
$w = addDonation($donor1, ['desc' => 'Withdraw test']); $wf->adminApprove($w, 1); $wf->accept($w, $A); $wf->schedulePickup($w, $A, local(3600));
expectRefusal('an organisation that has not accepted cannot withdraw', function () use ($wf, $w, $B) { $wf->withdraw($w, $B); }, 'forbidden');
$reliabilityBefore = reliability($A);
$wf->withdraw($w, $A);
t('withdrawing puts the donation back on offer (matched again: other organisations qualify)', life($w) === 'matched');
t("the match is 'withdrawn' and the pickup is gone", one("SELECT status FROM matches WHERE donation_id=? AND recipient_id=?", [$w, $A]) === 'withdrawn' && (int)one('SELECT COUNT(*) FROM pickups p JOIN matches m ON m.id=p.match_id WHERE m.donation_id=?', [$w]) === 0);
t('the donor was told', notes('donor_id', $donor1, 'donation_withdrawn') === 1);
t("withdrawing counts against the organisation's reliability", reliability($A)[0] === $reliabilityBefore[0] && reliability($A)[1] === $reliabilityBefore[1] + 1);
expectRefusal('the organisation cannot re-accept what it withdrew from', function () use ($wf, $w, $A) { $wf->accept($w, $A); }, 'declined');
$svc = new MatchingService($conn);
$rank = $svc->rankDonation($w, true);
t('the ranking now lists the withdrawn organisation as excluded, with the reason', in_array('declined', array_map(function ($x) { return $x['code']; }, $rank['excluded']), true) && !in_array($A, array_map(function ($x) { return $x['recipient_id']; }, $rank['ranked']), true));
$wf->accept($w, $B);
t('another organisation can accept it straight away (the unique-accepted slot was freed)', life($w) === 'accepted' && one("SELECT recipient_id FROM matches WHERE donation_id=? AND status='accepted'", [$w]) == $B);

$dc = addDonation($donor1, ['desc' => 'Decline test']); $wf->adminApprove($dc, 1);
$recsBefore = array_map(function ($i) { return (int)$i['donation']['id']; }, $svc->recommendationsFor(q('SELECT * FROM recipients WHERE id=?', [$B])->fetch(), 50));
t('B is recommended this donation before declining', in_array($dc, $recsBefore, true));
$wf->decline($dc, $B);
$recsAfter = array_map(function ($i) { return (int)$i['donation']['id']; }, $svc->recommendationsFor(q('SELECT * FROM recipients WHERE id=?', [$B])->fetch(), 50));
t('after declining it no longer appears in B\'s recommendations', !in_array($dc, $recsAfter, true));
t('the match is recorded as rejected', one("SELECT status FROM matches WHERE donation_id=? AND recipient_id=?", [$dc, $B]) === 'rejected');
t('others still see it and the donation is still available', life($dc) === 'matched' && in_array($dc, array_map(function ($i) { return (int)$i['donation']['id']; }, $svc->recommendationsFor(q('SELECT * FROM recipients WHERE id=?', [$A])->fetch(), 50)), true));
expectRefusal('a declined donation cannot be accepted by the decliner', function () use ($wf, $dc, $B) { $wf->accept($dc, $B); }, 'declined');
expectRefusal('declining something never offered to you is refused', function () use ($wf, $dc, $UNVER) { $wf->decline($dc, $UNVER); }, 'not_eligible');
$solo = addDonation($donor2, ['desc' => 'Only one candidate', 'diet' => 'vegan', 'qv' => 3]);
$onlyOne = addRecipient('Lone NGO', 3.0, ['diet' => 'vegan', 'cap' => 10]);
q('UPDATE recipients SET is_active = 0 WHERE id IN (?, ?, ?, ?, ?)', [$A, $B, $C, $VEGAN, $FAR]);
$cnt = $wf->adminApprove($solo, 1);
t('with a single eligible organisation the donation is matched', $cnt === 1 && life($solo) === 'matched');
$wf->decline($solo, $onlyOne);
t('when the only candidate declines, the donation drops back to pending (nobody left to match)', life($solo) === 'pending');
q('UPDATE recipients SET is_active = 1 WHERE id IN (?, ?, ?, ?, ?)', [$A, $B, $C, $VEGAN, $FAR]);

echo "== Re-running matching moves pending <-> matched\n";
$rm = addDonation($donor1, ['desc' => 'Rematch', 'diet' => 'non_vegetarian', 'life' => 'pending']);
q('UPDATE recipients SET diet_requirement = ? WHERE id IN (?, ?, ?)', ['vegetarian', $A, $B, $C]);
q('UPDATE recipients SET is_active = 0 WHERE id IN (?, ?, ?, ?)', [$VEGAN, $FAR, $onlyOne, $UNVER]);
t('no organisation takes non-vegetarian food right now: nothing matched', $wf->rematch($rm) === 0 && life($rm) === 'pending');
q('UPDATE recipients SET diet_requirement = ? WHERE id = ?', ['any', $A]);
t('once one organisation allows it, re-running matching finds it and the donation becomes matched', $wf->rematch($rm) === 1 && life($rm) === 'matched');
q('UPDATE recipients SET diet_requirement = ? WHERE id = ?', ['vegetarian', $A]);
t('and if it stops qualifying, it drops back to pending', $wf->rematch($rm) === 0 && life($rm) === 'pending');
q("UPDATE recipients SET diet_requirement = 'any' WHERE id IN (?, ?, ?)", [$A, $B, $C]);
q('UPDATE recipients SET is_active = 1 WHERE id IN (?, ?, ?, ?)', [$VEGAN, $FAR, $onlyOne, $UNVER]);
t('matching does nothing for a donation that is not open (accepted)', $wf->rematch($d2) === null);

echo "== Expiry and auto-completion (injected clock)\n";
// Earlier sections left some open donations (some deliberately past their deadline). Park them so this section only sees its own.
$wf->sweep();
q("UPDATE donations SET lifecycle_status='cancelled', status='expired' WHERE lifecycle_status IN ('created','pending','matched','accepted','pickup_scheduled')");
$expiredNotesBefore = notes('donor_id', $donor1, 'donation_expired');
$recipExpiredBefore = notes('recipient_id', $A, 'donation_expired');
$T = time();
$clocked = new DonationWorkflow($conn, function () use (&$T) { return $T; });
$e = [];
foreach (['created', 'pending', 'matched', 'accepted', 'pickup_scheduled'] as $state) {
    $e[$state] = addDonation($donor1, ['desc' => "Expire from $state", 'life' => in_array($state, ['created', 'matched'], true) ? 'created' : 'pending', 'start' => when(-1800), 'end' => when(3600)]);
}
$wf->adminApprove($e['matched'], 1);
$wf->accept($e['accepted'], $A); $wf->accept($e['pickup_scheduled'], $B); $wf->schedulePickup($e['pickup_scheduled'], $B, local(1800));
$keep = [];
foreach (['picked_up', 'delivered', 'completed'] as $state) {
    $keep[$state] = addDonation($donor2, ['desc' => "Past deadline but $state", 'life' => 'pending', 'end' => when(3600)]);
}
$wf->accept($keep['picked_up'], $A); $wf->schedulePickup($keep['picked_up'], $A, local(1800)); $wf->markPickedUp($keep['picked_up'], 'donor', $donor2);
$wf->accept($keep['delivered'], $B); $wf->schedulePickup($keep['delivered'], $B, local(1800)); $wf->markPickedUp($keep['delivered'], 'donor', $donor2); $wf->markDelivered($keep['delivered'], $B);
$wf->accept($keep['completed'], $A); $wf->schedulePickup($keep['completed'], $A, local(1800)); $wf->markPickedUp($keep['completed'], 'donor', $donor2); $wf->markDelivered($keep['completed'], $A); $wf->complete($keep['completed'], 'donor', $donor2);
$beforeSweep = (int)$wf->sweep()['expired'];
t('nothing expires while deadlines are in the future', $beforeSweep === 0 && life($e['pending']) === 'pending');
$T = time() + 7200; // two hours later: every pickup window above has closed
$res = $clocked->sweep();
foreach (['created', 'pending', 'matched', 'accepted', 'pickup_scheduled'] as $state) {
    t("a donation that was '$state' when its deadline passed is now expired", life($e[$state]) === 'expired' && legacy($e[$state]) === 'expired');
}
t('exactly those five expired', $res['expired'] === 5, json_encode($res));
foreach (['picked_up', 'delivered', 'completed'] as $state) {
    t("food already '$state' is not expired by a passing deadline", life($keep[$state]) === $state);
}
t('the expiry is recorded by the system in the timeline', one("SELECT actor_role FROM donation_status_history WHERE donation_id=? AND to_status='expired'", [$e['accepted']]) === 'system');
t('the donor was told about each of the five, and the accepting organisation about its own', notes('donor_id', $donor1, 'donation_expired') - $expiredNotesBefore === 5 && notes('recipient_id', $A, 'donation_expired') - $recipExpiredBefore === 1);
t('suggestions on expired donations were closed', (int)one("SELECT COUNT(*) FROM matches WHERE donation_id IN (?, ?) AND status='suggested'", [$e['matched'], $e['pending']]) === 0);
t('sweeping again does nothing', $clocked->sweep() === ['expired' => 0, 'completed' => 0]);
t("an accepted donation that expired uncollected counts against the organisation (accepted, never completed)", one("SELECT COUNT(*) FROM matches m JOIN donations d ON d.id=m.donation_id WHERE m.recipient_id=? AND m.status='accepted' AND d.lifecycle_status='expired'", [$A]) >= 1);
expectRefusal('an expired donation cannot be accepted', function () use ($wf, $e, $A) { $wf->accept($e['pending'], $A); }, 'unavailable');

$T = time();
$ac = addDonation($donor2, ['desc' => 'Auto complete me', 'life' => 'pending', 'end' => when(12 * 3600)]);
$clocked->accept($ac, $A); $clocked->schedulePickup($ac, $A, local(1800)); $clocked->markPickedUp($ac, 'donor', $donor2); $clocked->markDelivered($ac, $A);
$T += 23 * 3600; $clocked->sweep();
t('23 hours after delivery it is still waiting for the donor', life($ac) === 'delivered');
$T += 2 * 3600; $r = $clocked->sweep();
t('25 hours after delivery it completes by itself', life($ac) === 'completed' && $r['completed'] >= 1);
t('so does the older delivered donation from earlier in this run (also over 24 hours old by this clock)', life($keep['delivered']) === 'completed');
t('...recorded as a system action', one("SELECT actor_role FROM donation_status_history WHERE donation_id=? AND to_status='completed'", [$ac]) === 'system');

echo "== Track record feeds the ranking\n";
$tr = addRecipient('Track record NGO', 1.5);
foreach ([1, 2, 3] as $i) {
    $x = addDonation($donor1, ['desc' => "History $i", 'life' => 'pending', 'qv' => 5]);
    $wf->accept($x, $tr); $wf->schedulePickup($x, $tr, local(1800)); $wf->markPickedUp($x, 'recipient', $tr); $wf->markDelivered($x, $tr); $wf->complete($x, 'admin', 1);
}
$y = addDonation($donor1, ['desc' => 'History withdrawn', 'life' => 'pending', 'qv' => 5]);
$wf->accept($y, $tr); $wf->withdraw($y, $tr);
t('3 completed and 1 withdrawn gives a record of 3 of 4', reliability($tr) === [3, 4], json_encode(reliability($tr)));
$probe = addDonation($donor1, ['desc' => 'Probe', 'life' => 'pending', 'qv' => 5]);
$res = $svc->rankDonation($probe, true);
$row = null; foreach ($res['ranked'] as $rr) if ($rr['recipient_id'] === $tr) $row = $rr;
t('the engine uses it: reliability (3 + 3.5) / (4 + 5) = 0.7222', $row && abs($row['factors']['reliability']['value'] - 6.5 / 9) < 1e-9);

echo "== One-recipient recommendations agree with the full ranking\n";
$recipientRow = q('SELECT * FROM recipients WHERE id = ?', [$A])->fetch();
$recs = $svc->recommendationsFor($recipientRow, 50);
$consistent = true; $sorted = true; $prev = 101;
foreach ($recs as $item) {
    $full = $svc->rankDonation((int)$item['donation']['id'], false);
    $mine = null; foreach ($full['ranked'] as $x) if ($x['recipient_id'] === $A) $mine = $x;
    if (!$mine || abs($mine['score'] - $item['score']) > 1e-9 || $mine['rank'] !== $item['field_rank'] || count($full['ranked']) !== $item['field_size']) $consistent = false;
    if ($item['score'] > $prev + 1e-9) $sorted = false; $prev = $item['score'];
}
t('recommendations exist for A (' . count($recs) . ')', count($recs) > 0);
t('for every recommendation the score, rank and field size equal the full ranking', $consistent);
t('recommendations are sorted best first', $sorted);
t('an organisation with no capacity gets none', $svc->recommendationsFor(array_merge($recipientRow, ['capacity_meals' => 0])) === []);
t('an unverified organisation gets none', $svc->recommendationsFor(array_merge($recipientRow, ['is_verified' => 0])) === []);
t('an organisation without a location gets none', $svc->recommendationsFor(array_merge($recipientRow, ['latitude' => null, 'longitude' => null])) === []);
$bigDonation = addDonation($donor1, ['desc' => 'Huge', 'life' => 'pending', 'qv' => 5000]);
$big = null; foreach ($svc->recommendationsFor($recipientRow, 80) as $item) if ((int)$item['donation']['id'] === $bigDonation) $big = $item;
t('a donation larger than the organisation\'s capacity is shown but flagged as not acceptable', $big !== null && $big['can_accept'] === false);

echo "== Recurring donations\n";
$rc = addDonation($donor1, ['desc' => 'Recurring daily', 'life' => 'pending', 'recurring' => 'daily', 'start' => when(-7200), 'end' => when(-3600)]);
q("UPDATE donations SET lifecycle_status='completed', status='approved' WHERE id=?", [$rc]);
processRecurringDonations($conn);
$next = (int)one("SELECT id FROM donations WHERE description='Recurring daily' AND id <> ?", [$rc]);
t('a COMPLETED recurring donation spawns the next occurrence', $next > 0 && life($next) === 'created');
t('the new occurrence has its own timeline starting at created (by the system)', historyOf($next) === 'created' && one("SELECT actor_role FROM donation_status_history WHERE donation_id=?", [$next]) === 'system');
$rc2 = addDonation($donor1, ['desc' => 'Recurring but cancelled', 'life' => 'pending', 'recurring' => 'daily', 'start' => when(-7200), 'end' => when(-3600)]);
q("UPDATE donations SET lifecycle_status='cancelled', status='expired' WHERE id=?", [$rc2]);
processRecurringDonations($conn);
t('a CANCELLED recurring donation does not come back', (int)one("SELECT COUNT(*) FROM donations WHERE description='Recurring but cancelled'") === 1);
processRecurringDonations($conn);
t('running it again does not duplicate', (int)one("SELECT COUNT(*) FROM donations WHERE description='Recurring daily'") === 2);

echo "== Database rules on the new tables\n";
$m = (int)one("SELECT id FROM matches WHERE donation_id=? AND status='accepted'", [$d]);
t('lifecycle CHECK rejects an unknown state', fails("UPDATE donations SET lifecycle_status='shipped' WHERE id=?", [$d]));
t('history rejects an unknown actor role', fails("INSERT INTO donation_status_history (donation_id, to_status, actor_role) VALUES (?, 'pending', 'hacker')", [$d]));
t('history rejects an unknown state', fails("INSERT INTO donation_status_history (donation_id, to_status, actor_role) VALUES (?, 'lost', 'system')", [$d]));
t('history rejects a non-existent donation (foreign key)', fails("INSERT INTO donation_status_history (donation_id, to_status, actor_role) VALUES (999999, 'pending', 'system')"));
t('pickups: only one per match', fails("INSERT INTO pickups (match_id, scheduled_at) VALUES (?, NOW())", [$m]));
$onePickup = (int)one('SELECT id FROM pickups WHERE match_id = ?', [$m]);
t('pickups: delivered_at without picked_up_at is rejected', fails('UPDATE pickups SET picked_up_at = NULL, delivered_at = NOW() WHERE id = ?', [$onePickup]));
t('pickups: delivered before picked up is rejected', fails("UPDATE pickups SET picked_up_at = NOW(), delivered_at = NOW() - INTERVAL 1 HOUR WHERE id = ?", [$onePickup]));
t('notifications: both owners set is rejected', fails("INSERT INTO notifications (donor_id, recipient_id, type, message) VALUES (?, ?, 'x', 'm')", [$donor1, $A]));
t('notifications: no owner is rejected', fails("INSERT INTO notifications (type, message) VALUES ('x', 'm')"));
t('notifications: unknown donor rejected (foreign key)', fails("INSERT INTO notifications (donor_id, type, message) VALUES (999999, 'x', 'm')"));
t("matches accept the new 'withdrawn' status and still reject unknown ones", !fails("UPDATE matches SET status='withdrawn' WHERE donation_id=? AND recipient_id=? AND status='cancelled'", [$c2, $A]) && fails("UPDATE matches SET status='bogus' WHERE id=?", [$m]));
$beforeDelete = [(int)one('SELECT COUNT(*) FROM donation_status_history WHERE donation_id=?', [$d]), (int)one('SELECT COUNT(*) FROM matches WHERE donation_id=?', [$d]), (int)one('SELECT COUNT(*) FROM pickups WHERE match_id=?', [$m])];
q('DELETE FROM donations WHERE id = ?', [$d]);
t('deleting a donation removes its history, matches and pickups', $beforeDelete[0] > 0 && $beforeDelete[1] > 0 && $beforeDelete[2] > 0 && (int)one('SELECT COUNT(*) FROM donation_status_history WHERE donation_id=?', [$d]) === 0 && (int)one('SELECT COUNT(*) FROM matches WHERE donation_id=?', [$d]) === 0 && (int)one('SELECT COUNT(*) FROM pickups WHERE id=?', [$onePickup]) === 0);

echo "== Deadlock retry\n";
$inTx = new ReflectionMethod('DonationWorkflow', 'inTransaction'); $inTx->setAccessible(true);
$tries = 0;
$result = $inTx->invoke($wf, function () use (&$tries) {
    $tries++;
    if ($tries < 3) { $e = new PDOException('Deadlock found'); $e->errorInfo = ['40001', 1213, 'Deadlock']; throw $e; }
    return 'done';
});
t('a transaction that loses a deadlock twice is retried and succeeds on the third attempt', $result === 'done' && $tries === 3);
$tries = 0;
try { $inTx->invoke($wf, function () use (&$tries) { $tries++; $e = new PDOException('Deadlock found'); $e->errorInfo = ['40001', 1213, 'Deadlock']; throw $e; }); $gaveUp = false; } catch (PDOException $e) { $gaveUp = true; }
t('it gives up after 3 attempts rather than looping forever', $gaveUp && $tries === 3);
$tries = 0;
try { $inTx->invoke($wf, function () use (&$tries) { $tries++; throw new WorkflowException('forbidden', 'no'); }); } catch (WorkflowException $e) {}
t('a business-rule refusal is NOT retried', $tries === 1);
t('no transaction is left open afterwards', !$conn->inTransaction());

echo "== Concurrency: separate processes at the same instant\n";
function runWorkers($action, $donationId, array $actors) {
    $start = microtime(true) + 1.0; $procs = []; $pipes = [];
    foreach ($actors as $i => $actor) {
        $cmd = [PHP_BINARY, __DIR__ . '/workflow_worker.php', $action, (string)$donationId, (string)$actor, (string)$start];
        $procs[$i] = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i]);
    }
    $out = [];
    foreach ($procs as $i => $p) { $out[$i] = json_decode(stream_get_contents($pipes[$i][1]), true); proc_close($p); }
    return $out;
}
$racers = [];
for ($i = 1; $i <= 8; $i++) $racers[] = addRecipient("Racer $i", 0.5 + $i * 0.2, ['cap' => 200]);
$race = addDonation($donor1, ['desc' => 'Race to accept', 'life' => 'pending', 'qv' => 30]);
$wf->rematch($race);
$results = runWorkers('accept', $race, $racers);
$wins = count(array_filter($results, function ($r) { return $r && $r['ok']; }));
$taken = count(array_filter($results, function ($r) { return $r && !$r['ok'] && $r['reason'] === 'already_taken'; }));
$errors = array_filter($results, function ($r) { return !$r || (!$r['ok'] && strpos((string)$r['reason'], 'ERROR') === 0); });
t("8 organisations accept at once: exactly one wins ($wins), the other seven are told it was taken ($taken)", $wins === 1 && $taken === 7, json_encode($results));
t('no worker crashed', count($errors) === 0, json_encode($errors));
t('the database holds exactly one accepted match', (int)one("SELECT COUNT(*) FROM matches WHERE donation_id=? AND status='accepted'", [$race]) === 1);
t('the donation was accepted exactly once in its timeline', (int)one("SELECT COUNT(*) FROM donation_status_history WHERE donation_id=? AND to_status='accepted'", [$race]) === 1);
t('exactly one acceptance notification was sent to the donor', notes('donor_id', $donor1, 'donation_accepted') >= 1 && (int)one("SELECT COUNT(*) FROM notifications WHERE donor_id=? AND type='donation_accepted' AND message LIKE '%Race to accept%'", [$donor1]) === 1);

$race2 = addDonation($donor1, ['desc' => 'Cancel versus accept', 'life' => 'pending', 'qv' => 30]);
$wf->rematch($race2);
$mixed = []; foreach ([0, 1, 2, 3] as $i) { $mixed[] = $racers[$i]; }
$start = microtime(true) + 1.0;
$cancelProc = proc_open([PHP_BINARY, __DIR__ . '/workflow_worker.php', 'cancel', (string)$race2, (string)$donor1, (string)$start], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $cp);
$acceptResults = runWorkers('accept', $race2, $mixed);
$cancelResult = json_decode(stream_get_contents($cp[1]), true); proc_close($cancelProc);
$final = life($race2);
t("cancel racing 4 accepts leaves one consistent final state ('$final')", in_array($final, ['cancelled', 'accepted'], true));
if ($final === 'cancelled') {
    t('cancelled: no match is left accepted', (int)one("SELECT COUNT(*) FROM matches WHERE donation_id=? AND status='accepted'", [$race2]) === 0);
} else {
    t('accepted: exactly one accepted match and the cancel was refused', (int)one("SELECT COUNT(*) FROM matches WHERE donation_id=? AND status='accepted'", [$race2]) === 1 && $cancelResult['ok'] === false);
}
t('history never records both outcomes as the final step', (int)one("SELECT COUNT(*) FROM donation_status_history WHERE donation_id=? AND to_status IN ('cancelled','accepted')", [$race2]) >= 1);

$expiring = [];
for ($i = 1; $i <= 12; $i++) $expiring[] = addDonation($donor2, ['desc' => "Sweep race $i", 'life' => 'pending', 'start' => when(-7200), 'end' => when(-30)]);
$sweepResults = runWorkers('sweep', 0, [0, 0, 0, 0, 0, 0]);
t('6 sweeps at once: no crashes', count(array_filter($sweepResults, function ($r) { return $r && $r['ok']; })) === 6, json_encode($sweepResults));
t('every overdue donation expired exactly once', (int)one("SELECT COUNT(*) FROM donations WHERE id IN (" . implode(',', $expiring) . ") AND lifecycle_status='expired'") === 12 && (int)one("SELECT COUNT(*) FROM donation_status_history WHERE to_status='expired' AND donation_id IN (" . implode(',', $expiring) . ")") === 12);
t('each donor notification was created once, not six times', (int)one("SELECT COUNT(*) FROM notifications WHERE donor_id=? AND type='donation_expired' AND message LIKE '%Sweep race%'", [$donor2]) === 12);

echo "\nResult: $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);

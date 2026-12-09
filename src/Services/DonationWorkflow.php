<?php
require_once __DIR__ . '/MatchingService.php';
require_once __DIR__ . '/MatchingEngine.php';
require_once __DIR__ . '/../../config/helpers.php';

class WorkflowException extends Exception
{
    /** Short machine-readable reason: invalid_transition, forbidden, not_found, not_eligible, capacity, expired, already_taken, declined, bad_time, unavailable, conflict */
    public $reason;

    public function __construct($reason, $message)
    {
        parent::__construct($message);
        $this->reason = $reason;
    }
}

/**
 * The donation lifecycle as a finite state machine, plus every action that moves a donation along it.
 *
 *   created -> pending -> matched -> accepted -> pickup_scheduled -> picked_up -> delivered -> completed
 *   side exits: rejected (admin refuses it), cancelled, expired
 *
 * Rules that make it safe:
 *  - The allowed moves are ONE table (TRANSITIONS). Nothing else decides what is legal, so invalid moves
 *    such as completed -> pending are impossible from any page, endpoint or script.
 *  - Every action runs in a transaction that first locks the donation row (SELECT ... FOR UPDATE), so two
 *    simultaneous actions on the same donation are applied one after the other, never interleaved.
 *    The database also refuses a second accepted match for a donation as a last line of defence.
 *  - Every change writes a history row; the legacy donations.status column is kept in step.
 */
class DonationWorkflow
{
    const TRANSITIONS = [
        'created'          => ['pending', 'rejected', 'cancelled', 'expired'],
        'pending'          => ['matched', 'accepted', 'cancelled', 'expired'],
        'matched'          => ['pending', 'accepted', 'cancelled', 'expired'],
        'accepted'         => ['pickup_scheduled', 'pending', 'cancelled', 'expired'],
        'pickup_scheduled' => ['picked_up', 'pending', 'cancelled', 'expired'],
        'picked_up'        => ['delivered'],
        'delivered'        => ['completed'],
        'completed'        => [],
        'rejected'         => [],
        'cancelled'        => [],
        'expired'          => [],
    ];

    /** Value kept in the original donations.status column for each lifecycle state (older pages still read it). */
    const LEGACY_STATUS = [
        'created' => 'pending', 'pending' => 'approved', 'matched' => 'approved', 'accepted' => 'approved',
        'pickup_scheduled' => 'approved', 'picked_up' => 'approved', 'delivered' => 'approved', 'completed' => 'approved',
        'rejected' => 'denied', 'cancelled' => 'expired', 'expired' => 'expired',
    ];

    const LABELS = [
        'created' => 'Awaiting approval', 'pending' => 'Available', 'matched' => 'Matched', 'accepted' => 'Accepted',
        'pickup_scheduled' => 'Pickup scheduled', 'picked_up' => 'Picked up', 'delivered' => 'Delivered', 'completed' => 'Completed',
        'rejected' => 'Rejected', 'cancelled' => 'Cancelled', 'expired' => 'Expired',
    ];

    /** Donations in these states can still be offered to recipients. */
    const OPEN_STATES = ['pending', 'matched'];
    /** A donation in these states is still waiting on its pickup window and can expire. */
    const EXPIRABLE_STATES = ['created', 'pending', 'matched', 'accepted', 'pickup_scheduled'];
    const CANCELLABLE_STATES = ['created', 'pending', 'matched', 'accepted', 'pickup_scheduled'];
    const AUTO_COMPLETE_HOURS = 24;

    // ------------------------------------------------------------------ pure state-machine helpers

    public static function canTransition($from, $to)
    {
        return isset(self::TRANSITIONS[$from]) && in_array($to, self::TRANSITIONS[$from], true);
    }

    public static function allowedFrom($from)
    {
        return self::TRANSITIONS[$from] ?? [];
    }

    public static function isTerminal($state)
    {
        return isset(self::TRANSITIONS[$state]) && self::TRANSITIONS[$state] === [];
    }

    public static function legacyStatusFor($state)
    {
        return self::LEGACY_STATUS[$state];
    }

    public static function label($state)
    {
        return self::LABELS[$state] ?? $state;
    }

    // ------------------------------------------------------------------ instance

    private $conn;
    private $matching;
    private $clock;

    /** $clock: optional callable returning a unix timestamp (tests inject their own time). */
    public function __construct(PDO $conn, callable $clock = null)
    {
        $this->conn = $conn;
        $this->matching = new MatchingService($conn);
        $this->clock = $clock;
    }

    private function now()
    {
        return $this->clock ? (int)call_user_func($this->clock) : time();
    }

    private function stamp($ts = null)
    {
        return date('Y-m-d H:i:s', $ts ?? $this->now());
    }

    /**
     * Runs $fn in a transaction. If the database picks this transaction as the loser of a deadlock (SQLSTATE 40001),
     * it was rolled back in full, so it is safe to simply run it again; gives up after 3 attempts.
     */
    private function inTransaction(callable $fn)
    {
        for ($attempt = 1; ; $attempt++) {
            $this->conn->beginTransaction();
            try {
                $result = $fn();
                $this->conn->commit();
                return $result;
            } catch (Throwable $e) {
                if ($this->conn->inTransaction()) {
                    $this->conn->rollBack();
                }
                $deadlock = $e instanceof PDOException && ($e->errorInfo[0] ?? null) === '40001';
                if (!$deadlock || $attempt >= 3) {
                    throw $e;
                }
                usleep(20000 * $attempt);
            }
        }
    }

    private function lockDonation($donationId)
    {
        $stmt = $this->conn->prepare('SELECT * FROM donations WHERE id = ? FOR UPDATE');
        $stmt->execute([(int)$donationId]);
        $donation = $stmt->fetch();
        if (!$donation) {
            throw new WorkflowException('not_found', 'That donation does not exist.');
        }
        $stmt = $this->conn->prepare('SELECT business_name, latitude AS donor_lat, longitude AS donor_lng FROM donors WHERE id = ?');
        $stmt->execute([$donation['donor_id']]);
        return array_merge($donation, $stmt->fetch() ?: ['business_name' => '', 'donor_lat' => null, 'donor_lng' => null]);
    }

    private function fetchRecipient($recipientId)
    {
        $stmt = $this->conn->prepare('SELECT * FROM recipients WHERE id = ?');
        $stmt->execute([(int)$recipientId]);
        $recipient = $stmt->fetch();
        if (!$recipient) {
            throw new WorkflowException('not_found', 'That organisation does not exist.');
        }
        return $recipient;
    }

    private function acceptedMatch($donationId)
    {
        $stmt = $this->conn->prepare("SELECT * FROM matches WHERE donation_id = ? AND status = 'accepted' LIMIT 1");
        $stmt->execute([(int)$donationId]);
        return $stmt->fetch() ?: null;
    }

    private static function orgName(array $recipient)
    {
        return $recipient['organization_name'] ?: $recipient['display_name'];
    }

    private static function shortText($text)
    {
        return strlen($text) > 50 ? substr($text, 0, 47) . '...' : $text;
    }

    /** The only place a lifecycle state is changed. Caller must hold the row lock (be inside inTransaction). */
    private function applyTransition(array $donation, $to, $actorRole, $actorId, $note = null)
    {
        $from = $donation['lifecycle_status'];
        if (!self::canTransition($from, $to)) {
            throw new WorkflowException('invalid_transition', sprintf('A donation that is "%s" cannot become "%s".', self::label($from), self::label($to)));
        }

        $stmt = $this->conn->prepare('UPDATE donations SET lifecycle_status = ?, status = ? WHERE id = ? AND lifecycle_status = ?');
        $stmt->execute([$to, self::legacyStatusFor($to), $donation['id'], $from]);
        if ($stmt->rowCount() !== 1) {
            throw new WorkflowException('conflict', 'The donation changed while you were working. Please refresh and try again.');
        }

        $stmt = $this->conn->prepare('INSERT INTO donation_status_history (donation_id, from_status, to_status, actor_role, actor_id, note, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)');
        $stmt->execute([$donation['id'], $from, $to, $actorRole, $actorId, $note, $this->stamp()]);

        if (in_array($to, ['rejected', 'cancelled', 'expired'], true)) {
            $this->conn->prepare("UPDATE matches SET status = 'expired' WHERE donation_id = ? AND status = 'suggested'")->execute([$donation['id']]);
        }
        if (in_array($to, ['rejected', 'cancelled'], true)) {
            // The recipient did nothing wrong: the donation was withdrawn from under it.
            $this->conn->prepare("UPDATE matches SET status = 'cancelled', responded_at = ? WHERE donation_id = ? AND status = 'accepted'")->execute([$this->stamp(), $donation['id']]);
        }
        return ['from' => $from, 'to' => $to];
    }

    private function notify($ownerColumn, $ownerId, $type, $message, $link = null)
    {
        $stmt = $this->conn->prepare("INSERT INTO notifications ($ownerColumn, type, message, link, created_at) VALUES (?, ?, ?, ?, ?)");
        $stmt->execute([$ownerId, $type, $message, $link, $this->stamp()]);
    }

    private function notifyDonor(array $donation, $type, $message)
    {
        $this->notify('donor_id', $donation['donor_id'], $type, $message, 'donor/view_donation.php?id=' . $donation['id']);
    }

    private function notifyRecipient($recipientId, $type, $message)
    {
        $this->notify('recipient_id', $recipientId, $type, $message, 'recipient/dashboard.php');
    }

    /** Called when a donation row is first inserted, so the timeline starts at "created". */
    public static function recordCreated(PDO $conn, $donationId, $actorRole, $actorId)
    {
        $stmt = $conn->prepare("INSERT INTO donation_status_history (donation_id, from_status, to_status, actor_role, actor_id, note) VALUES (?, NULL, 'created', ?, ?, 'donation created')");
        $stmt->execute([(int)$donationId, $actorRole, $actorId]);
    }

    // ------------------------------------------------------------------ admin moderation

    public function adminApprove($donationId, $adminId)
    {
        $this->inTransaction(function () use ($donationId, $adminId) {
            $d = $this->lockDonation($donationId);
            if ($d['lifecycle_status'] !== 'created') {
                throw new WorkflowException('invalid_transition', 'Only a donation that is awaiting approval can be approved.');
            }
            if (strtotime(effectiveDeadline($d)) <= $this->now()) {
                throw new WorkflowException('expired', 'This donation is already past its pickup deadline.');
            }
            $this->applyTransition($d, 'pending', 'admin', $adminId, 'approved by admin');
            $this->notifyDonor($d, 'donation_approved', 'Your donation "' . self::shortText($d['description']) . '" was approved and is being matched with nearby organisations.');
        });
        return $this->rematch($donationId);
    }

    public function adminReject($donationId, $adminId)
    {
        $this->inTransaction(function () use ($donationId, $adminId) {
            $d = $this->lockDonation($donationId);
            $this->applyTransition($d, 'rejected', 'admin', $adminId, 'rejected by admin');
            $this->notifyDonor($d, 'donation_rejected', 'Your donation "' . self::shortText($d['description']) . '" was not approved.');
        });
    }

    // ------------------------------------------------------------------ matching

    /**
     * Re-runs matching and stores the suggestions; moves pending <-> matched depending on whether anybody is eligible.
     * Returns the number of stored suggestions, or null if the donation is not open for matching.
     */
    public function rematch($donationId)
    {
        $result = $this->matching->generateAndStore($donationId);
        if (!$result || isset($result['unavailable'])) {
            return null;
        }
        $stmt = $this->conn->prepare("SELECT COUNT(*) FROM matches WHERE donation_id = ? AND status = 'suggested'");
        $stmt->execute([(int)$donationId]);
        $count = (int)$stmt->fetchColumn();
        $target = $count > 0 ? 'matched' : 'pending';

        try {
            $this->inTransaction(function () use ($donationId, $target, $count) {
                $d = $this->lockDonation($donationId);
                if (in_array($d['lifecycle_status'], self::OPEN_STATES, true) && $d['lifecycle_status'] !== $target) {
                    $this->applyTransition($d, $target, 'system', null, "matching run: $count candidate organisation(s)");
                }
            });
        } catch (WorkflowException $e) {
            // The donation moved on (e.g. accepted) while matching ran: nothing to do.
        }
        return $count;
    }

    // ------------------------------------------------------------------ recipient actions

    public function accept($donationId, $recipientId)
    {
        return $this->inTransaction(function () use ($donationId, $recipientId) {
            $d = $this->lockDonation($donationId);
            $state = $d['lifecycle_status'];

            if (in_array($state, ['accepted', 'pickup_scheduled', 'picked_up', 'delivered', 'completed'], true)) {
                throw new WorkflowException('already_taken', 'Another organisation has already accepted this donation.');
            }
            if (!in_array($state, self::OPEN_STATES, true)) {
                throw new WorkflowException('unavailable', 'This donation is no longer available (' . strtolower(self::label($state)) . ').');
            }
            if (strtotime(effectiveDeadline($d)) <= $this->now()) {
                throw new WorkflowException('expired', 'This donation has expired.');
            }

            $r = $this->fetchRecipient($recipientId);
            $stmt = $this->conn->prepare('SELECT id, status FROM matches WHERE donation_id = ? AND recipient_id = ? FOR UPDATE');
            $stmt->execute([$d['id'], $r['id']]);
            $existing = $stmt->fetch();
            if ($existing && in_array($existing['status'], ['rejected', 'withdrawn'], true)) {
                throw new WorkflowException('declined', 'You already declined or withdrew from this donation.');
            }

            // Eligibility is re-checked right now with the same rules the ranking uses, not trusted from an earlier page.
            $engineDonation = MatchingService::toEngineDonation($d);
            $engineRecipient = $this->matching->engineRecipient($r);
            $ranking = $this->matching->engine()->rank($engineDonation, [$engineRecipient], $this->now());
            if (!$ranking['ranked']) {
                throw new WorkflowException('not_eligible', $ranking['excluded'][0]['reason'] ?? 'Your organisation is not eligible for this donation.');
            }
            $quantity = $engineDonation['quantity_meals'];
            if ($quantity !== null && $engineRecipient['capacity_meals'] < $quantity) {
                throw new WorkflowException('capacity', sprintf('This donation is %s meals but your capacity is %d. Increase your capacity in your profile to accept it.',
                    rtrim(rtrim(number_format($quantity, 2, '.', ''), '0'), '.'), $engineRecipient['capacity_meals']));
            }

            $scored = $ranking['ranked'][0];
            $breakdown = json_encode(['factors' => $scored['factors'], 'reasons' => $scored['reasons'], 'travel_minutes' => $scored['travel_minutes']]);
            try {
                if ($existing) {
                    $this->conn->prepare("UPDATE matches SET status = 'accepted', responded_at = ?, score = ?, distance_km = ?, score_breakdown = ? WHERE id = ?")
                        ->execute([$this->stamp(), $scored['score'], round($scored['distance_km'], 2), $breakdown, $existing['id']]);
                } else {
                    $this->conn->prepare("INSERT INTO matches (donation_id, recipient_id, origin, status, rank_position, score, distance_km, score_breakdown, responded_at) VALUES (?, ?, 'recipient_request', 'accepted', NULL, ?, ?, ?, ?)")
                        ->execute([$d['id'], $r['id'], $scored['score'], round($scored['distance_km'], 2), $breakdown, $this->stamp()]);
                }
            } catch (PDOException $e) {
                if ($e->getCode() === '23000') { // the database's "one accepted match per donation" rule
                    throw new WorkflowException('already_taken', 'Another organisation has already accepted this donation.');
                }
                throw $e;
            }

            $this->conn->prepare("UPDATE matches SET status = 'expired', responded_at = ? WHERE donation_id = ? AND status = 'suggested' AND recipient_id <> ?")
                ->execute([$this->stamp(), $d['id'], $r['id']]);
            $this->applyTransition($d, 'accepted', 'recipient', $r['id'], 'accepted by ' . self::orgName($r));
            $this->notifyDonor($d, 'donation_accepted', self::orgName($r) . ' accepted your donation "' . self::shortText($d['description']) . '" and will schedule a pickup.');
            return ['donation_id' => (int)$d['id'], 'score' => $scored['score']];
        });
    }

    /** "Not interested": hides the donation from this organisation and removes it from the donation's candidate list. */
    public function decline($donationId, $recipientId)
    {
        $this->inTransaction(function () use ($donationId, $recipientId) {
            $d = $this->lockDonation($donationId);
            if (!in_array($d['lifecycle_status'], self::OPEN_STATES, true)) {
                throw new WorkflowException('unavailable', 'This donation is no longer available (' . strtolower(self::label($d['lifecycle_status'])) . ').');
            }
            $r = $this->fetchRecipient($recipientId);
            $ranking = $this->matching->engine()->rank(MatchingService::toEngineDonation($d), [$this->matching->engineRecipient($r)], $this->now());
            if (!$ranking['ranked']) {
                throw new WorkflowException('not_eligible', 'This donation was not offered to your organisation.');
            }
            $scored = $ranking['ranked'][0];
            $breakdown = json_encode(['factors' => $scored['factors'], 'reasons' => $scored['reasons'], 'travel_minutes' => $scored['travel_minutes']]);
            $stmt = $this->conn->prepare('SELECT id FROM matches WHERE donation_id = ? AND recipient_id = ? FOR UPDATE');
            $stmt->execute([$d['id'], $r['id']]);
            $existingId = $stmt->fetchColumn();
            if ($existingId) {
                $this->conn->prepare("UPDATE matches SET status = 'rejected', score = ?, distance_km = ?, score_breakdown = ?, responded_at = ? WHERE id = ?")
                    ->execute([$scored['score'], round($scored['distance_km'], 2), $breakdown, $this->stamp(), $existingId]);
            } else {
                $this->conn->prepare("INSERT INTO matches (donation_id, recipient_id, origin, status, score, distance_km, score_breakdown, responded_at) VALUES (?, ?, 'algorithm', 'rejected', ?, ?, ?, ?)")
                    ->execute([$d['id'], $r['id'], $scored['score'], round($scored['distance_km'], 2), $breakdown, $this->stamp()]);
            }
        });
        $this->rematch($donationId);
    }

    /** The accepting organisation pulls out. The donation goes back on offer; this counts against the organisation's reliability. */
    public function withdraw($donationId, $recipientId)
    {
        $this->inTransaction(function () use ($donationId, $recipientId) {
            $d = $this->lockDonation($donationId);
            if (!in_array($d['lifecycle_status'], ['accepted', 'pickup_scheduled'], true)) {
                throw new WorkflowException('invalid_transition', 'You can only withdraw before the food has been picked up.');
            }
            $match = $this->acceptedMatch($d['id']);
            if (!$match || (int)$match['recipient_id'] !== (int)$recipientId) {
                throw new WorkflowException('forbidden', 'Your organisation has not accepted this donation.');
            }
            $r = $this->fetchRecipient($recipientId);
            $this->conn->prepare("UPDATE matches SET status = 'withdrawn', responded_at = ? WHERE id = ?")->execute([$this->stamp(), $match['id']]);
            $this->conn->prepare('DELETE FROM pickups WHERE match_id = ?')->execute([$match['id']]);
            $this->applyTransition($d, 'pending', 'recipient', $r['id'], 'withdrawn by ' . self::orgName($r));
            $this->notifyDonor($d, 'donation_withdrawn', self::orgName($r) . ' withdrew from your donation "' . self::shortText($d['description']) . '". It is available to other organisations again.');
        });
        $this->rematch($donationId);
    }

    /** Sets or changes the pickup time. The first time moves the donation to pickup_scheduled. */
    public function schedulePickup($donationId, $recipientId, $scheduledAtInput)
    {
        return $this->inTransaction(function () use ($donationId, $recipientId, $scheduledAtInput) {
            $d = $this->lockDonation($donationId);
            if (!in_array($d['lifecycle_status'], ['accepted', 'pickup_scheduled'], true)) {
                throw new WorkflowException('invalid_transition', 'A pickup can only be scheduled for an accepted donation.');
            }
            $match = $this->acceptedMatch($d['id']);
            if (!$match || (int)$match['recipient_id'] !== (int)$recipientId) {
                throw new WorkflowException('forbidden', 'Your organisation has not accepted this donation.');
            }

            $ts = is_string($scheduledAtInput) ? strtotime($scheduledAtInput) : false;
            if ($ts === false) {
                throw new WorkflowException('bad_time', 'Please enter a valid pickup date and time.');
            }
            if ($ts < $this->now() - 60) {
                throw new WorkflowException('bad_time', 'The pickup time cannot be in the past.');
            }
            if ($ts < strtotime($d['pickup_start_time'])) {
                throw new WorkflowException('bad_time', 'The donor is not ready before ' . formatDate($d['pickup_start_time']) . '.');
            }
            if ($ts > strtotime($d['pickup_end_time'])) {
                throw new WorkflowException('bad_time', 'The pickup window closes at ' . formatDate($d['pickup_end_time']) . '.');
            }
            if ($ts > strtotime(effectiveDeadline($d))) {
                throw new WorkflowException('bad_time', 'The food must be collected by ' . formatDate(effectiveDeadline($d)) . '.');
            }

            $scheduledAt = $this->stamp($ts);
            $stmt = $this->conn->prepare('SELECT id FROM pickups WHERE match_id = ? FOR UPDATE');
            $stmt->execute([$match['id']]);
            $pickupId = $stmt->fetchColumn();
            $rescheduled = (bool)$pickupId;
            if ($pickupId) {
                $this->conn->prepare('UPDATE pickups SET scheduled_at = ? WHERE id = ?')->execute([$scheduledAt, $pickupId]);
            } else {
                $this->conn->prepare('INSERT INTO pickups (match_id, scheduled_at) VALUES (?, ?)')->execute([$match['id'], $scheduledAt]);
            }
            if ($d['lifecycle_status'] === 'accepted') {
                $this->applyTransition($d, 'pickup_scheduled', 'recipient', (int)$recipientId, 'pickup set for ' . $scheduledAt);
            }
            $r = $this->fetchRecipient($recipientId);
            $this->notifyDonor($d, 'pickup_scheduled', self::orgName($r) . ($rescheduled ? ' changed' : ' scheduled') . ' the pickup of "' . self::shortText($d['description']) . '" to ' . formatDate($scheduledAt) . '.');
            return $scheduledAt;
        });
    }

    /** Either party can attest that the food was handed over: the donor who owns it, or the organisation that accepted it. */
    public function markPickedUp($donationId, $actorRole, $actorId)
    {
        $this->inTransaction(function () use ($donationId, $actorRole, $actorId) {
            $d = $this->lockDonation($donationId);
            if ($d['lifecycle_status'] !== 'pickup_scheduled') {
                throw new WorkflowException('invalid_transition', 'The food can only be marked as picked up after a pickup has been scheduled.');
            }
            $match = $this->acceptedMatch($d['id']);
            $isDonor = $actorRole === 'donor' && (int)$d['donor_id'] === (int)$actorId;
            $isRecipient = $actorRole === 'recipient' && $match && (int)$match['recipient_id'] === (int)$actorId;
            if (!$isDonor && !$isRecipient) {
                throw new WorkflowException('forbidden', 'Only the donor or the accepting organisation can confirm the pickup.');
            }
            $this->conn->prepare('UPDATE pickups SET picked_up_at = ? WHERE match_id = ?')->execute([$this->stamp(), $match['id']]);
            $this->applyTransition($d, 'picked_up', $actorRole, (int)$actorId, 'pickup confirmed by ' . $actorRole);
            if ($isDonor) {
                $this->notifyRecipient($match['recipient_id'], 'picked_up', 'The donor confirmed the pickup of "' . self::shortText($d['description']) . '".');
            } else {
                $this->notifyDonor($d, 'picked_up', 'Your donation "' . self::shortText($d['description']) . '" was picked up.');
            }
        });
    }

    public function markDelivered($donationId, $recipientId)
    {
        $this->inTransaction(function () use ($donationId, $recipientId) {
            $d = $this->lockDonation($donationId);
            if ($d['lifecycle_status'] !== 'picked_up') {
                throw new WorkflowException('invalid_transition', 'Only food that has been picked up can be marked as delivered.');
            }
            $match = $this->acceptedMatch($d['id']);
            if (!$match || (int)$match['recipient_id'] !== (int)$recipientId) {
                throw new WorkflowException('forbidden', 'Your organisation has not accepted this donation.');
            }
            $this->conn->prepare('UPDATE pickups SET delivered_at = ? WHERE match_id = ?')->execute([$this->stamp(), $match['id']]);
            $this->applyTransition($d, 'delivered', 'recipient', (int)$recipientId, 'delivered');
            $this->notifyDonor($d, 'delivered', 'Your donation "' . self::shortText($d['description']) . '" reached the people it was meant for. Please confirm it is complete.');
        });
    }

    // ------------------------------------------------------------------ donor / admin actions

    public function complete($donationId, $actorRole, $actorId)
    {
        $this->inTransaction(function () use ($donationId, $actorRole, $actorId) {
            $d = $this->lockDonation($donationId);
            $isOwner = $actorRole === 'donor' && (int)$d['donor_id'] === (int)$actorId;
            if (!$isOwner && $actorRole !== 'admin') {
                throw new WorkflowException('forbidden', 'Only the donor or an administrator can complete a donation.');
            }
            $this->applyTransition($d, 'completed', $actorRole, (int)$actorId, 'completed by ' . $actorRole);
            if ($match = $this->acceptedMatch($d['id'])) {
                $this->notifyRecipient($match['recipient_id'], 'completed', 'The donation "' . self::shortText($d['description']) . '" is complete. Thank you!');
            }
        });
    }

    public function cancel($donationId, $actorRole, $actorId, $reason = null)
    {
        $this->inTransaction(function () use ($donationId, $actorRole, $actorId, $reason) {
            $d = $this->lockDonation($donationId);
            $isOwner = $actorRole === 'donor' && (int)$d['donor_id'] === (int)$actorId;
            if (!$isOwner && $actorRole !== 'admin') {
                throw new WorkflowException('forbidden', 'Only the donor or an administrator can cancel a donation.');
            }
            if (!in_array($d['lifecycle_status'], self::CANCELLABLE_STATES, true)) {
                throw new WorkflowException('invalid_transition', 'A donation that is "' . self::label($d['lifecycle_status']) . '" can no longer be cancelled.');
            }
            $match = $this->acceptedMatch($d['id']); // read before the transition changes it
            $this->applyTransition($d, 'cancelled', $actorRole, $actorId === null ? null : (int)$actorId, $reason ?: ('cancelled by ' . $actorRole));
            if ($match) {
                $this->notifyRecipient($match['recipient_id'], 'donation_cancelled', 'The donation "' . self::shortText($d['description']) . '" you accepted was cancelled.');
            }
        });
    }

    // ------------------------------------------------------------------ time-based changes

    /**
     * Expires donations whose deadline has passed (from any state before pickup) and auto-completes deliveries
     * nobody confirmed within AUTO_COMPLETE_HOURS. Safe to call on any page load and from several requests at once.
     */
    public function sweep()
    {
        $now = $this->now();
        $expired = 0;
        $completed = 0;

        $placeholders = implode(',', array_fill(0, count(self::EXPIRABLE_STATES), '?'));
        $stmt = $this->conn->prepare("SELECT id FROM donations WHERE lifecycle_status IN ($placeholders) AND " . SQL_EFFECTIVE_DEADLINE . ' < ?');
        $stmt->execute(array_merge(self::EXPIRABLE_STATES, [$this->stamp($now)]));
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
            try {
                $this->inTransaction(function () use ($id, $now) {
                    $d = $this->lockDonation($id);
                    if (!in_array($d['lifecycle_status'], self::EXPIRABLE_STATES, true) || strtotime(effectiveDeadline($d)) >= $now) {
                        return; // someone else already handled it
                    }
                    $match = $this->acceptedMatch($d['id']);
                    $this->applyTransition($d, 'expired', 'system', null, 'deadline passed');
                    $this->notifyDonor($d, 'donation_expired', 'Your donation "' . self::shortText($d['description']) . '" expired before it was collected.');
                    if ($match) {
                        $this->notifyRecipient($match['recipient_id'], 'donation_expired', 'The donation "' . self::shortText($d['description']) . '" you accepted expired before pickup.');
                    }
                });
                $expired++;
            } catch (WorkflowException $e) {
                // lost a race with another action: fine
            }
        }

        $stmt = $this->conn->prepare("SELECT d.id FROM donations d WHERE d.lifecycle_status = 'delivered'
            AND (SELECT MAX(h.created_at) FROM donation_status_history h WHERE h.donation_id = d.id AND h.to_status = 'delivered') <= ?");
        $stmt->execute([$this->stamp($now - self::AUTO_COMPLETE_HOURS * 3600)]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
            try {
                $this->inTransaction(function () use ($id) {
                    $d = $this->lockDonation($id);
                    $match = $this->acceptedMatch($d['id']);
                    $this->applyTransition($d, 'completed', 'system', null, 'auto-completed ' . self::AUTO_COMPLETE_HOURS . ' h after delivery');
                    if ($match) {
                        $this->notifyRecipient($match['recipient_id'], 'completed', 'The donation "' . self::shortText($d['description']) . '" was marked complete.');
                    }
                });
                $completed++;
            } catch (WorkflowException $e) {
            }
        }
        return ['expired' => $expired, 'completed' => $completed];
    }

    /** Timeline for display: oldest first. */
    public function history($donationId)
    {
        $stmt = $this->conn->prepare('SELECT from_status, to_status, actor_role, note, created_at FROM donation_status_history WHERE donation_id = ? ORDER BY created_at, id');
        $stmt->execute([(int)$donationId]);
        return $stmt->fetchAll();
    }
}

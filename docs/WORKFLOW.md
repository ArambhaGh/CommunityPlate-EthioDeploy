# The donation workflow

Code: `src/Services/DonationWorkflow.php`. Tests: `tests/unit/DonationWorkflowTest.php` (the state machine, pure), `tests/workflow_db_test.sh` (153 checks against a real database, including simultaneous processes).

## The lifecycle
```mermaid
stateDiagram-v2
    [*] --> created: donor submits
    created --> pending: admin approves
    created --> rejected: admin refuses
    pending --> matched: matching finds eligible organisations
    matched --> pending: matching finds nobody (re-run)
    pending --> accepted: an organisation accepts
    matched --> accepted: an organisation accepts
    accepted --> pickup_scheduled: organisation sets a pickup time
    accepted --> pending: organisation withdraws
    pickup_scheduled --> pending: organisation withdraws
    pickup_scheduled --> picked_up: donor or organisation confirms
    picked_up --> delivered: organisation confirms
    delivered --> completed: donor/admin confirms, or automatically after 24 h
    created --> cancelled: donor/admin cancels
    pending --> cancelled
    matched --> cancelled
    accepted --> cancelled
    pickup_scheduled --> cancelled
    created --> expired: deadline passes
    pending --> expired
    matched --> expired
    accepted --> expired
    pickup_scheduled --> expired
    completed --> [*]
    rejected --> [*]
    cancelled --> [*]
    expired --> [*]
```
22 of the 121 possible (from, to) pairs are legal. They live in **one table** (`DonationWorkflow::TRANSITIONS`); nothing else decides what is allowed. Tests check all 121 pairs, that the four final states have no way out, that every state is reachable, and that nothing can ever return to `created`. Moves such as `completed -> pending` are impossible from any page, endpoint or script, because every change goes through `applyTransition()`.

Food that has been picked up cannot be cancelled or expire: it has left the donor, so there is nothing left to take back.

## Who can do what (enforced in the service, not just hidden buttons)
| Action | Who | Needs the donation to be |
|---|---|---|
| Approve / reject | admin | created |
| Accept | an eligible, verified organisation whose capacity fits | pending or matched |
| Not interested | an organisation it was offered to | pending or matched |
| Schedule or change the pickup time | the organisation that accepted | accepted or pickup_scheduled |
| Confirm picked up | the donor who owns it, or the accepting organisation | pickup_scheduled |
| Mark delivered | the accepting organisation | picked_up |
| Complete | the owning donor or an admin (automatic after 24 h) | delivered |
| Withdraw | the accepting organisation | accepted or pickup_scheduled |
| Cancel | the owning donor or an admin | before pickup |

Accepting re-checks eligibility at that moment with the same rules the ranking uses (verified, active, diet, allergens, radius, time to arrive, capacity). A donation larger than the organisation's capacity cannot be accepted, because a donation goes to one organisation. A pickup time must fall inside the donor's window and before the food-safe-until time.

## Why two donations can never be accepted twice
Three layers, each tested:
1. **Row lock.** Every action starts a transaction and locks the donation row (`SELECT ... FOR UPDATE`), so simultaneous actions on one donation run one after another. Eight separate processes accepting at the same instant: exactly one wins, the other seven are told "already taken".
2. **Guarded update.** The state change is `UPDATE ... WHERE lifecycle_status = <the state we read>`; if it changed, nothing is written.
3. **Database rule.** A generated column plus a UNIQUE index on `matches` makes a second `accepted` match for a donation impossible even for code that skips the service.

Measured, by removing layers on purpose: without the row lock, correctness still held (one winner) thanks to layers 2 and 3, but the seven losers crashed with raw database deadlock errors instead of a clear message, and concurrent expiry sweeps double-processed donations. So the lock gives correct *behaviour* and the others are the backstop. Deadlocks that do still occur elsewhere are retried automatically (up to 3 times); a business-rule refusal is never retried.

## Two columns, one source of truth
`donations.lifecycle_status` is the workflow state. The original `donations.status` (pending / approved / expired / denied) is kept and written **by the same service, in the same transaction**, so every older page (impact counts, leaderboard, admin totals) keeps working: created maps to pending; pending through completed map to approved; rejected to denied; cancelled and expired to expired. Public listings and matching use the lifecycle.

## Time-based changes
`sweep()` runs on page loads: it expires donations past their deadline from any state before pickup (recording the system as the actor and notifying the donor and any accepting organisation), and completes deliveries nobody confirmed within 24 hours. It is idempotent and safe to run from several requests at once (tested with six processes).

## How outcomes feed back into the ranking
Reliability is computed from real outcomes: a donation an organisation accepted that reached `completed` counts as a success; withdrawing, or accepting and letting the food expire uncollected, counts as a failure. A donor cancelling, or declining before accepting, counts for nothing. The smoothed formula (see `MATCHING.md`) turns that into the reliability score, so behaviour changes who gets recommended next time.

## What is recorded
Every transition writes a `donation_status_history` row (who, when, why) shown as the timeline on the donor and admin pages. Actions are also written to `audit_log`. In-app notifications go to the other party on: approval or rejection, acceptance, pickup scheduled or changed, picked up, delivered, completion, withdrawal, cancellation and expiry.

## Limitations
- One organisation per donation: a large donation is not split.
- There is no timeout on an acceptance; an organisation that accepts and goes silent holds the donation until it withdraws or it expires (it is then counted against its reliability).
- Admin approval is still the step from `created` to `pending`; it could be skipped for trusted donors later.
- Volunteers and live road routing are not implemented. Notifications are in-app only (no email or SMS).

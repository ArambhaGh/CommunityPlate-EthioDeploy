# Community Plate: developer notes (M0 - M10)

Requires PHP 7.3 or newer (XAMPP's current PHP is fine) and MySQL/MariaDB.

## Before you apply any change: back up your database
```bash
mkdir -p backups
/Applications/XAMPP/xamppfiles/bin/mysqldump -u root community_plate > backups/community_plate_$(date +%Y%m%d_%H%M).sql
```
Keep a copy of your original project folder as well.

## Configuration
`config/bootstrap.php` sets the timezone (Asia/Kolkata), error handling and URL helpers.
To override database credentials or turn on debug output on your machine, create `config/local.php` (git-ignored):
```php
<?php
define('APP_DEBUG', true);          // show errors in the browser while developing
define('DB_TYPE', 'mysql'); define('DB_HOST', 'localhost'); define('DB_USER', 'root');
define('DB_PASS', ''); define('DB_NAME', 'community_plate'); define('DB_PORT', 3306);
```

## Database setup and migrations
`setup_database.php` is retired (it was written for PostgreSQL, failed on MariaDB, and dropped every table).
Use the migration runner. On XAMPP/macOS:
```bash
cd /Applications/XAMPP/xamppfiles/htdocs/FOOD-SURPLUS-MANAGEMENT-main   # your project folder
PHP=/Applications/XAMPP/xamppfiles/bin/php
$PHP migrations/migrate.php --status      # what is applied / pending
$PHP migrations/migrate.php --dry-run     # print the SQL, change nothing
$PHP migrations/migrate.php               # apply (asks you to confirm a backup)
$PHP migrations/migrate.php --create-admin   # fresh database only: creates the first admin
```
- Existing database: migrations only add tables and indexes. The runner prints row counts before and after and fails if any differ.
- New database: create it first (`CREATE DATABASE community_plate CHARACTER SET utf8mb4;`), then run the commands above.
- Needs MariaDB 10.2+ (bundled with XAMPP). If an index step fails because your live table lacks a column, nothing else is affected; tell me and I will adjust.
- Deploy order: **run the migration first, then use the new code.** If the code is ahead of the database, pages show "The database needs an update" (HTTP 503) instead of SQL errors. Throttling and audit alone still fail soft.

## Login throttling and audit trail
After 5 failed logins for the same account (or 20 from one IP) within 15 minutes, login is refused for the rest of the window.
Admin approve/deny/delete, flag resolution, donation create/delete, registrations and logins are written to `audit_log`.

## Automated check (use a TEST database only)
```bash
DB_NAME=community_plate_test MYSQL="/Applications/XAMPP/xamppfiles/bin/mysql -uroot" \
ADMIN_PASSWORD='the-test-admin-password' tests/smoke_http.sh
```
It starts PHP's built-in server and checks CSRF, validation, login/session handling, role isolation,
approval rules, expiry, recurring donations, flags and output escaping (278 checks, after running all migrations).

## Manual checks (not automated)
- [ ] Home page: list view and map view toggle; map shows pins only for donors with coordinates
- [ ] Dietary filter checkboxes still filter the list
- [ ] Donor: register, log in, create a donation with category, quantity + unit, diet type, storage, prepared-at and safe-until; see it as Pending; delete it
- [ ] Donor: submit the form with an error (e.g. quantity 0): the other fields keep what you typed
- [ ] Home page and map popup show quantity (e.g. "40 meals"), category and "Available until"
- [ ] Older donations (created before the migration) still display with their original quantity text
- [ ] Admin: log in, approve and deny from the dashboard and from the donation detail page
- [ ] Admin: Donors, Flags and All Donations pages load; the status filter works
- [ ] Logout works for both donor and admin
- [ ] Leaderboard loads
- [ ] Donor registration and Profile pages: click the map, the pin and the latitude/longitude fields update; drag the pin; "Use my current location" works (needs internet for the map tiles)
- [ ] NGO Portal: register an organisation (location on the map, capacity, radius, diet), log in, edit the profile
- [ ] Admin > Recipients: verify and deactivate an organisation; an organisation with no location cannot be verified
- [ ] NGO dashboard lists nearby donations nearest first, with distance
- [ ] Admin: approve a donation, then open it: a ranked table of organisations with match %, distance, capacity and reasons, a "How this score was calculated" breakdown, and a list of organisations that were excluded and why
- [ ] Donor: open one of your donations: the top ranked organisations are shown (without the excluded list)
- [ ] NGO dashboard (verified): "Recommended for you" cards with a match %, "Ranked #k of n", reasons, and Accept / Not interested; accepting moves the donation to "Your donations in progress"
- [ ] NGO: schedule a pickup time (a time outside the donor's window is refused with a message), mark picked up, mark delivered; Withdraw works before pickup
- [ ] Donor: dashboard shows notifications and lifecycle badges; the donation page shows a Progress panel with the timeline and the right buttons (confirm pickup, confirm completion, cancel)
- [ ] Admin: the donation page shows Progress, Cancel and Re-run matching; approve and deny still work from the dashboard
- [ ] Admin dashboard: ten headline numbers (users, active donors/recipients, donations, completed, pending, expired, meals redistributed, average matching distance, pickup success rate)
- [ ] Admin > Analytics: four charts draw correctly, "Show the numbers" opens a table, rates show n/a when there is no data, definitions are listed at the bottom
- [ ] Leaderboard and the donor dashboard show real completed donations and meals delivered (no "~" estimates)

## Known gaps, scheduled for later milestones
- Logout still works via GET (low risk). Admin delete is still a hard delete, but is now recorded in `audit_log`.
- `calculateEstimatedMeals()` (count x 5) is still an estimate; M10 replaces it with real summed quantities (donations with a quantity in meals).
- Header/footer duplication is removed with the shared layout in M11.
- The recipient side does not exist yet (M4-M7); the map no longer shows the dead "Reserve" link.

## Migration tests (use scratch databases only)
```bash
tests/migration_test.sh    # creates and drops five scratch databases; 92 checks
```
Proves: data in all legacy tables is byte-identical after migrating, column definitions are unchanged, re-running is a no-op,
dry run changes nothing, constraints work, tampering with an applied migration is detected, and a fresh install works.

## Donation data model (M3)
New donations record: food category, numeric quantity + unit (meals/kg/items/litres), diet type
(vegan / vegetarian / non-vegetarian / mixed), storage, prepared-at and food-safe-until.
A donation stops being offered at the **earlier** of the pickup window end and the food-safe-until time
(`SQL_EFFECTIVE_DEADLINE` in `config/helpers.php`), and it is marked expired automatically.
Older rows keep their free-text quantity; their `diet_type` is derived from the donor's own checkboxes, and `quantity_value` is left empty rather than guessed.
The old dietary checkboxes are still written (derived from `diet_type`) so the existing filters keep working.

## Recipients and location (M4-M5)
Recipients are now organisations: location (picked on a map), capacity in meals, maximum pickup distance, a hard dietary
requirement (any / vegetarian only / vegan only), nut-free and dairy-free flags, and an optional preferred category.
New organisations start **unverified**; an admin verifies them (Admin > Recipients) and can only do so once they have a location and a capacity.
Organisations that existed before the migration keep their data but start with capacity 0 and unverified, so they are never matched until completed.

Distance: `src/Services/DistanceCalculator.php`. Haversine on a sphere (R = 6371.0088 km). Against the real ellipsoid the error is
at most about 0.5%, which is irrelevant when ranking organisations a few kilometres apart. A bounding box (`boundingBox`, handles
the poles and the antimeridian) discards far-away candidates in SQL before exact distances are computed (`DonationFinder`).
Donor coordinates are now validated by the database too; migration 003 refuses to run (and changes nothing) if existing donors have invalid coordinates.

## Unit tests (no database needed)
```bash
php tests/static_checks.php   # 4 structural checks: no source leaking after a closing tag, no stray output, CSRF on every POST form and handler
php tests/unit/run.php     # 311 checks: distance maths, recipient validation, the matching engine, the donation state machine (all 121 state pairs), analytics helpers and the SVG charts
tests/analytics_db_test.sh  # 61 checks: every analytics number against a dataset with hand-computed answers
tests/workflow_db_test.sh  # 153 checks: the whole lifecycle against a real database, every refusal, expiry with an injected clock, deadlock retry, and 8 simultaneous processes racing to accept
tests/matching_db_test.sh  # 38 checks: matching against a real scratch database (SQL prefilter equivalence, stored suggestions, constraints, reliability, config)
php tests/benchmark_matching.php     # timing and memory as the number of recipients grows
php tests/sensitivity_matching.php   # how much the ranking changes when each weight changes
```

## Matching engine (M6)
See `docs/MATCHING.md` for the algorithm, formulas, edge cases, measured performance and weight sensitivity.
Approving a donation ranks the eligible organisations and stores the top 10 as "suggested" matches (`matches` table).
The donation pages recompute the ranking live, so what is shown always reflects current capacity, time left and verification.
Tune the weights in the `matching_config` table (for example `UPDATE matching_config SET config_value = 0.2 WHERE config_key = 'w_compatibility';`); the five weights are relative and need not sum to 1.

## Workflow, pickups and notifications (M7-M9)
See `docs/WORKFLOW.md` for the state diagram, who may do what, the concurrency evidence, and limitations.
**Run migration 005 before using this code.** Existing donations are backfilled (approved becomes pending, or matched if it already had stored suggestions; denied becomes rejected; expired stays expired; awaiting approval becomes created).
Unconfirmed deliveries complete by themselves after 24 hours. Recurring donations now start the next occurrence when one is completed *or* expires (not when it is cancelled).

## Analytics (M10)
See `docs/ANALYTICS.md` for every definition, what the charts show, and how the numbers were verified. No migration is needed for this milestone.

# Community Plate: Intelligent Food Surplus Management and Redistribution Platform

A PHP + MariaDB web application that connects food donors (restaurants, bakeries, caterers) with verified recipient organisations (NGOs).
Its core feature is an **explainable matching engine** that ranks organisations for each donation by distance, time left after travelling,
capacity, food compatibility and track record, and a **concurrency-safe donation workflow** that takes a donation from submission to delivery.

Third-year CSE mini-project, B.M.S. College of Engineering. Runs on XAMPP (Apache, PHP 7.3+, MariaDB 10.2+). No framework, no paid services, no API keys.

## What it does
| Role | Can do |
|---|---|
| **Donor** | register with a map-picked location, post donations (category, quantity + unit, diet type, storage, food-safe-until, pickup window, recurring), see ranked recipients and a progress timeline, confirm pickup and completion, cancel, get notifications |
| **Organisation (NGO)** | register with location, capacity, pickup radius and dietary / allergen requirements; see **recommended donations with a match score and the reasons**; accept or decline; schedule a pickup; confirm pickup and delivery; withdraw |
| **Admin** | approve or reject donations, verify or deactivate organisations, see why an organisation was excluded from a match, re-run matching, cancel or complete donations, view the dashboard and analytics (charts, rankings, definitions), read the audit log |
| **Public** | browse available donations (list and map), leaderboard of donors by *completed* donations, report an issue |

## Quick start (XAMPP on macOS)
```bash
# 1. Put the folder in XAMPP's web root, start Apache and MySQL from the XAMPP control panel
cp -R FOOD-SURPLUS-MANAGEMENT-main /Applications/XAMPP/xamppfiles/htdocs/community-plate
cd /Applications/XAMPP/xamppfiles/htdocs/community-plate

# 2. Create an empty database (skip if you are upgrading an existing one; BACK IT UP FIRST, see docs/DEV_NOTES.md)
/Applications/XAMPP/xamppfiles/bin/mysql -u root -e "CREATE DATABASE community_plate CHARACTER SET utf8mb4"

# 3. Create / upgrade the schema and make the first admin (the password is printed once)
/Applications/XAMPP/xamppfiles/bin/php migrations/migrate.php --create-admin
```
Open `http://localhost/community-plate/`. Admin login: `/admin/index.php` (username `admin`). Different DB credentials: create `config/local.php` (see `docs/DEV_NOTES.md`).
`migrate.php --dry-run` shows the SQL first; every migration is additive and the runner proves afterwards that no existing row was lost.

## A five-minute demonstration
1. Register a donor and click your location on the map. 2. Register an NGO (location, capacity 100 meals, vegetarian only); log in as admin and **verify** it.
3. As the donor, post "Veg biryani, 40 meals, expires in 4 h". 4. As admin, **approve** it and open the donation: a ranked table with match %, distance, capacity,
"why recommended", a score breakdown, and the organisations excluded with reasons. 5. As the NGO, the donation appears under **Recommended for you**: accept it, schedule a pickup, mark picked up and delivered;
the donor confirms. 6. Open **Analytics**: completion rate, meals delivered, average matching time and distance, all computed from what you just did.

## How it is built
```
config/      bootstrap, database, sessions + CSRF, input validation, login throttle, audit log
src/Services/  DistanceCalculator, MatchingEngine (pure), MatchingService, DonationWorkflow (state machine),
               DonationFinder, AnalyticsService, Notifications
includes/    shared layout, location picker, match results, fulfilment panel, SVG charts
migrations/  000-006 numbered SQL + runner (dry run, checksums, pre-flight checks, type-aware foreign keys)
donor/ recipient/ admin/   the pages and their action handlers
tests/       unit, database integration, concurrency, migration, HTTP end-to-end, static checks, benchmark, sensitivity
docs/        MATCHING, WORKFLOW, ANALYTICS, SCHEMA, DEV_NOTES, PROJECT_SCOPE
```
Pure logic (the matching engine, distance maths, the state machine, validation, chart drawing) is separated from the database, so it can be tested exhaustively without one.

## Tests (937 checks)
```bash
php tests/static_checks.php        #   4  no source leaks, no stray output, CSRF on every POST form and handler
php tests/api_static_checks.php    #  10  API token, role, route and privacy invariants
php tests/unit/run.php             # 311  distance, validation, matching engine, state machine (all 121 pairs), analytics helpers, charts
tests/matching_db_test.sh          #  38  matching against a real database
tests/workflow_db_test.sh          # 153  full lifecycle, refusals, expiry, deadlock retry, 8 processes racing to accept one donation
tests/analytics_db_test.sh         #  61  every metric against a hand-computed dataset
tests/migration_test.sh            #  92  data preserved byte-for-byte, constraints, pre-flight, BIGINT variant, staged backfill
DB_NAME=<test db> tests/smoke_http.sh   # 278  the real pages over HTTP: authorization, CSRF, escaping, every flow
php tests/benchmark_matching.php   #      timing as recipients grow;   php tests/sensitivity_matching.php  # effect of each weight
```
Database tests use scratch databases they create and drop; the HTTP test inserts rows, so point it at a **test** database only.

## Documentation
`docs/MATCHING.md` the algorithm, formulas, edge cases, measured speed and weight sensitivity. `docs/WORKFLOW.md` the state diagram, who may do what, concurrency evidence.
`docs/ANALYTICS.md` the exact definition of every metric. `docs/SCHEMA.md` migration plan and design decisions. `docs/PROJECT_SCOPE.md` scope, CS concepts, security review, limitations, likely viva questions.
`docs/DEV_NOTES.md` backup, configuration, migrations, manual checklist.

## Honest status
The original PHP application and its existing test suites are preserved. The redesigned React website, Expo / React Native Android/iOS client and JSON API are included in this source package. The React website is built into `public/` for deployment. This repository change does not certify a live production deployment; follow `BUILD_GUIDE.md` to configure the database and hosting environment.

The companion clients provide role-specific donor, recipient and administrator workflows, including moderation, matching, pickup/delivery transitions, analytics, organisation verification, reports and in-app notifications. Native push, email/SMS delivery, volunteer dispatch and live road routing still require external service infrastructure and are not claimed as implemented.

## Redesigned website + Android/iOS app

The admin dashboard includes a **Matching model** panel for training an optional logistic-regression ranker from real match outcomes. It requires at least 20 labeled examples (5 completed and 5 declined or withdrawn); until then, the explainable baseline remains active. See [`docs/MATCHING.md`](docs/MATCHING.md) for the classroom demo walkthrough.

See [`BUILD_GUIDE.md`](BUILD_GUIDE.md) for full installation, API routes, migration, testing and deployment instructions. The existing PHP + MariaDB application and matching / workflow services remain the source of truth.

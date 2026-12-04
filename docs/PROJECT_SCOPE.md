# Project scope, computer science content, security review, limitations and viva preparation

## 1. What was built, against the brief
| Brief | Status | Where |
|---|---|---|
| Analyse the existing code | Done (and its bugs found and fixed) | git history, first commit is the untouched original |
| Intelligent matching: distance, compatibility, capacity, urgency, reliability | **Done**, deterministic, explainable, tested, measured | `src/Services/MatchingEngine.php`, `docs/MATCHING.md` |
| Improved database, proper constraints, no data loss | **Done**: 18 tables, 36 CHECK constraints, 14 foreign keys, 6 additive migrations, data-preservation proof | `migrations/`, `docs/SCHEMA.md` |
| Geolocation (latitude, longitude, Haversine) | Done, with a map picker and a bounding-box prefilter | `DistanceCalculator`, `includes/location_picker.php` |
| Expiry / urgency | Done: effective deadline = earlier of pickup end and food-safe-until; automatic expiry; urgency levels | `config/helpers.php`, `DonationWorkflow::sweep` |
| Lifecycle with invalid transitions prevented | **Done**: one transition table, all 121 state pairs tested | `DonationWorkflow` |
| Recipient dashboard with explainable recommendations | Done | `recipient/dashboard.php` |
| Donor dashboard, history, real impact | Done (the fake "estimated meals" is removed) | `donor/` |
| Admin dashboard with the ten metrics, meaningful charts | Done | `admin/dashboard.php`, `admin/analytics.php` |
| Analytics from real data only | Done, each metric defined, hand-verified | `AnalyticsService`, `docs/ANALYTICS.md` |
| Security audit and fixes | Done (section 3) | |
| Code structure | **Partial**: services, includes, migrations, tests added; page scripts remain page controllers (no models/controllers/views split, to avoid risky restructuring, as the brief allowed) | |
| Frontend: modern, responsive, accessible | **Partial**: new pages use a shared accessible layout; the original pages keep their old duplicated header/footer and limited responsiveness | `includes/layout.php`, `css/style.css` |
| API endpoints (`/api/...`) | **Not built.** Pages are server-rendered and every action already has a validated, CSRF-protected handler; a JSON API would be a thin layer over `DonationWorkflow` and `MatchingService` | future scope |
| Testing strategy and edge cases | Done: 937 automated checks, every edge case in the brief covered | `tests/` |
| Do not over-engineer | Respected: no framework, no external services, no ML | |
| Volunteers, pickups by volunteers | Not built (pickups are scheduled by the organisation) | future scope |

## 2. Computer science concepts demonstrated (and where to point at them)
| Concept | Where | Evidence |
|---|---|---|
| Multi-criteria decision making: hard constraints, then weighted additive scoring | `MatchingEngine` | `docs/MATCHING.md`, worked example |
| Great-circle geometry (Haversine), spatial prefiltering with a bounding box and B-tree indexes | `DistanceCalculator`, `DonationFinder` | checked against two independent formulas; the box never excludes a point inside the radius (random-point test) |
| Bayesian smoothing (a prior worth 5 virtual observations) to handle the cold-start problem | `MatchingEngine::reliabilityScore` | 1 lucky pickup does not give 100% |
| Algorithm analysis: O(n) scoring, O(n log n) sort, O(n) memory; measured | `tests/benchmark_matching.php` | 10,000 organisations in about 0.09 s |
| Sensitivity analysis and rank correlation (Kendall tau) | `tests/sensitivity_matching.php` | shows ranking is driven mainly by distance and category fit |
| Finite state machine, specified as data, checked exhaustively | `DonationWorkflow::TRANSITIONS` | 121 pairs, reachability, no escape from final states, 2,000 random walks |
| Concurrency control: pessimistic row locks, optimistic guarded update, a database-enforced uniqueness rule (generated column + unique index), deadlock retry | `DonationWorkflow`, migration 004 | 8 separate processes accepting at once: exactly one wins; each safeguard was removed on purpose to measure what it protects |
| ACID transactions and isolation | every workflow action | rollback leaves no half-applied change |
| Relational design: keys, CHECK constraints, cascades, generated columns, indexes, 1:1 and 1:N relations | `migrations/` | 92 migration checks |
| Safe schema evolution (expand-only migrations, checksums, pre-flight checks, type-aware foreign keys, dry run) | `migrations/migrate.php` | legacy data compared byte-for-byte before and after |
| Idempotency | migrations, matching persistence, expiry sweep | re-running changes nothing; six simultaneous sweeps expire each donation once |
| Security engineering: CSRF tokens, session fixation defence, bcrypt, prepared statements, output escaping, role-based access, rate limiting, audit log | `config/` | static checks plus HTTP tests with hostile input |
| Testing methods: unit, property-based (random data), mutation testing (deliberately breaking the code), integration, concurrency, static checks, independent oracles | `tests/` | 937 checks; mutations were caught every time |
| Statistics: median vs mean, undefined rates as "n/a", sample sizes shown | `AnalyticsService` | definitions in `docs/ANALYTICS.md` |
| Dependency injection for testability (injectable clock) | `DonationWorkflow`, `AnalyticsService` | expiry and auto-completion tested without waiting |
| Server-side vector graphics with accessibility | `includes/charts.php` | well-formed XML checked, bar heights exactly proportional |

## 3. Security review
| Area | Result |
|---|---|
| SQL injection | Every query uses prepared statements; the few identifiers that vary (table or column names) come from fixed whitelists; numeric limits are cast. Hostile input is tested in several fields. |
| XSS | All output is escaped; hostile names (script and image tags) are tested on the leaderboard, analytics, dashboards, ranking and organisation pages. Charts are plain SVG with escaped text and load no scripts. |
| CSRF | Token on every POST form and checked in every handler; `tests/static_checks.php` fails the build if either is missing. |
| Broken authentication | Passwords hashed with `password_hash`; login attempts throttled (5 failures per account, 20 per IP, 15 minutes); the default `admin123` account and the destructive public setup script are gone. |
| Session fixation | Session ID regenerated on login; cookies are HttpOnly and SameSite, Secure over HTTPS; 30-minute idle timeout; one role per session. |
| Broken authorization / privilege escalation | Role guards on every page and handler; ownership ("is this MY donation?") enforced inside the workflow service; tested: donors, organisations and anonymous visitors are turned away from admin endpoints, and donors from organisation endpoints. |
| Input validation | Server-side for every form (email, passwords, coordinate ranges, dates, units, quantities, diets); the database re-enforces the important rules with CHECK constraints. |
| File upload | The application has no upload feature, so there is no upload attack surface. |
| Information exposure | Errors are logged, visitors see a generic message; database credentials never reach the browser; config, migrations and SQL files are blocked from direct access. |
| Not done | No Content-Security-Policy header (the map library comes from a CDN); HTTPS redirect is provided commented-out in `.htaccess` for production; logout is a GET request (low risk). |

## 4. Files changed and files left alone
Almost every original file was modified (security, validation, the new data model); `git diff 2271436 HEAD` shows exactly how. Only `screenshots/` and the IDE folder were left untouched (the IDE folder is no longer tracked).
Added: `src/`, `includes/`, `migrations/`, `recipient/`, `tests/`, `docs/`, and the analytics, profile and action pages.
Retired: `setup_database.php` (it was written for PostgreSQL, failed on MariaDB and dropped every table); replaced by the migration runner.

## 5. Known limitations
- Weights are reasoned defaults, not learned; there is no historical data to train on, so machine learning is deliberately not used.
- Capacity is in meals; kilograms, litres and items are never converted (any factor would be invented), so capacity is neutral for them.
- Allergen flags are what the donor ticked; an unticked box means "does not contain".
- A donation goes to one organisation; an acceptance has no timeout (an organisation that goes silent holds the donation until it withdraws or the food expires, which counts against its reliability).
- Distance is straight-line; travel time uses one average speed.
- Admin approval is still the step from created to available.
- Verified in a development sandbox, not on XAMPP, and not viewed in a browser.

## 6. Future scope
JSON API over the existing services (`GET /api/donations/{id}/matches`, `POST /api/donations/{id}/accept`, `GET /api/analytics`); splitting large donations across organisations;
acceptance timeouts with automatic re-offer; volunteer dispatch; email/SMS notifications; road-network routing; learning the weights from real match outcomes once several hundred exist; one shared layout and mobile polish for the original pages.

## 7. Likely viva questions
**Why not machine learning?** There is no labelled history. A model trained on invented data would be fake. The weighted score is transparent, and `matching_config` plus the sensitivity script let the weights be tuned and measured; ML becomes reasonable after a few hundred real completed matches.

**How did you choose the weights?** By reasoning about what matters for perishable food (nearness and time first, then whether the organisation can take it all, then preferences and track record), then measuring: removing distance or category fit changes the top recommendation about half the time, timeliness and capacity matter least on the test data. They are defaults to be tuned, not truth.

**Why isn't urgency in the formula?** Urgency is the same for every candidate, so adding it would raise every score equally and never change the ranking. What differs per organisation is how much of the remaining time is left after its own trip, which is the timeliness factor.

**How do you stop two organisations accepting the same donation?** Three layers: a row lock inside a transaction, an update that only applies if the state is still the one we read, and a database unique rule on accepted matches. I tested it with 8 separate processes at the same instant, and I removed each layer in turn to see what it protects (without the lock the data stayed correct but the losers crashed with deadlock errors).

**What is the time complexity?** For n candidate organisations, O(n) to filter and score and O(n log n) to sort, with O(n) memory; the SQL bounding box reduces n first. Measured: about 0.09 s for 10,000 organisations.

**Why Haversine and not road distance?** Within a city the error against the real ellipsoid is well under 1% and road routing needs an external service and API key. It is a documented limitation and a stated future improvement.

**How does a brand-new organisation get a fair score?** Reliability is smoothed: `(completed + 0.7 x 5) / (outcomes + 5)`. With no history it starts at 0.7 instead of 0, and it converges to the real rate as outcomes accumulate.

**How did you change the database without losing data?** Only additive migrations, a dry-run mode, a backup prompt, pre-flight checks that refuse to run on bad data, and a proof after each run that every legacy row and column is unchanged, tested byte-for-byte on seeded data.

**Why does a rate sometimes show n/a?** Because dividing by zero outcomes is "no data", and showing 0% would claim something false.

**What are the security measures?** See section 3.

**What did testing find?** Real bugs in my own code, including the closing-tag mistake that printed source code into pages, suggestions not reopening after a withdrawal, and recurring donations that duplicated on every refresh in the original code. I also deliberately broke the engine, state machine and SQL to confirm the tests fail when they should.

**What would you do next?** The JSON API, acceptance timeouts, splitting donations, and learning weights from outcomes.

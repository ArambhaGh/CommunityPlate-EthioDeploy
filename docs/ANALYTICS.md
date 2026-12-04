# Analytics and the admin dashboard

Code: `src/Services/AnalyticsService.php` (all queries), `includes/charts.php` (charts), pages `admin/dashboard.php` (ten headline numbers) and `admin/analytics.php` (full view).
Tests: `tests/analytics_db_test.sh` (61 checks against a dataset whose answers were worked out by hand), `tests/unit/AnalyticsHelpersTest.php`, `tests/unit/ChartsTest.php`.
No migration is needed: everything is computed live from existing tables.

## The rule: nothing is estimated
The old dashboard showed "estimated meals = donations x 5" and the leaderboard ranked *approved* donations. Both are gone. Every figure is calculated from real records, and where the data is missing the page says so instead of inventing a value.

## Definitions
| Metric | Exact definition | Caveat |
|---|---|---|
| Registered users | donors + recipient organisations | admins are not counted |
| Active donors | created a donation in the last 30 days | includes donations later rejected |
| Active recipients | accepted a donation in the last 30 days | |
| Finished donation | completed, expired or cancelled | rejected ones never went live; in-progress ones are not finished |
| Completion rate | completed / finished | `n/a` when nothing has finished |
| Expired rate | expired / finished | |
| Pickup success rate | completed / (completed + withdrawn + accepted-then-expired) | a donor cancelling, or declining before accepting, is not counted against the organisation |
| Meals redistributed | sum of quantity of **completed** donations recorded in **meals** | kg, litres and items are reported separately and never converted; completed donations with no quantity are counted on the page, not guessed |
| Average matching time | approval to first acceptance, for donations whose timeline has both steps (median shown too) | donations from before the workflow existed have no timeline and are excluded; the sample size is shown |
| Average matching distance | average stored distance of accepted matches | |
| Most common categories | donations per category, rejected excluded; no category = "Not specified" | |
| Most active donors | ranked by completed donations, then live donations, then id | |
| Most reliable organisations | the matching engine's smoothed reliability, only for organisations with at least one outcome | small samples stay near the neutral 70%, so the outcome count is shown beside it |
| Monthly trends | donations created and completed, and meals completed, for the last 12 calendar months, zeros filled in | |

A rate whose denominator is zero is `null` and displays as **n/a**, never 0%: "no data" and "0%" mean different things.

The public leaderboard and the featured donor on the home page now rank donors by **completed** donations and real meals delivered. The donor dashboard shows completed donations and meals delivered; if some completed donations have no recorded quantity it says how many.

## Charts
Four charts, each answering a question an administrator would ask: donations created vs completed per month (is activity growing, and is it turning into deliveries?), meals delivered per month (impact), how finished donations ended (completed vs expired vs cancelled), and the most common food categories.
They are drawn on the server as inline SVG: no JavaScript library, no external request, so they work offline and cannot break if a CDN is down. Each chart has a text title for screen readers and a "Show the numbers" table with the exact values. Gridlines use whole-number steps for counts (never "12.5 donations"), scaled in 1, 2 or 5 times a power of ten.

## How it was verified
- `analytics_db_test`: a dataset of 12 donations, 10 matches and 4 organisations built so every metric has a hand-computed answer (for example 4 completed of 6 finished = 66.7%; 4 of 7 pickups succeeded = 57.1%; average distance 23/7 km; average approval-to-acceptance 62 minutes, median 60). It also checks the empty database (everything `n/a`, no errors), that a donor cancelling is not blamed on the organisation, that kg is never added to meals, and that driving a real donation through the workflow moves the numbers by exactly the expected amounts.
- The SQL was deliberately broken four ways (rejected donations counted as finished, donor cancellations counted as failures, withdrawn matches in the distance average, kg added to meals) and the tests failed each time.
- The app tests compare the numbers shown on the dashboard with independent SQL counts, check access control, and check that hostile donor names are escaped.
- The chart SVG was rendered to an image and inspected by eye, which found (and led to fixing) fractional axis ticks on count data.

## Limitations
- Matching time covers only donations created after the workflow was introduced.
- "Active" uses a fixed 30-day window (`AnalyticsService::ACTIVE_WINDOW_DAYS`).
- Figures are computed on every page view; that is instant at project scale. A large deployment would cache them.

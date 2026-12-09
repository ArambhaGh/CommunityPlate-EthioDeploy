# The matching algorithm

Code: `src/Services/MatchingEngine.php` (pure logic, no database) and `src/Services/MatchingService.php` (loads data, stores results).
Tests: `tests/unit/MatchingEngineTest.php` (180 checks together with the other unit tests), `tests/matching_db_test.sh` (38 checks against a real database).

## Idea in one paragraph
For one donation, first **remove** every organisation that cannot or must not receive it (hard filters). Then give each survivor five scores between
0 and 1 and combine them as a weighted average. The result is a ranked list, and every row carries the numbers and plain-English reasons behind it.
It is deterministic: the same data always gives the same ranking, whatever order the organisations are supplied in.

## Stage 1: hard filters (a match is impossible or unsafe, so it is never "scored down")
| Rule | Why it is a filter, not a score |
|---|---|
| Donation expired, or donor/recipient has no valid location | nothing meaningful to compute |
| Organisation inactive or not verified by an admin | trust and safety |
| Capacity below 1 meal | cannot receive anything |
| Dietary requirement violated (vegetarian-only gets non-veg or mixed; vegan-only gets anything but vegan) | religious/ethical constraint, not a preference |
| Diet type not stated and the organisation requires vegetarian/vegan | unsafe to assume |
| Needs nut-free / dairy-free and the donation contains them | allergy safety |
| Farther than the organisation's own maximum pickup radius | the organisation said it will not travel that far |
| Travel time (distance / speed) is at least the time left | the food would expire on the way |

Every excluded organisation is reported with its reason (admins see the full list on the donation page).

## Stage 2: five soft scores, each in [0, 1]
| Factor | Formula | Why it exists |
|---|---|---|
| Distance | `max(0, 1 - d / 15 km)` | less travel means fresher food, less fuel, a faster pickup |
| Timeliness | `clamp((time_left - travel_time) / time_left, 0, 1)` | how much of the remaining time is still spare after the trip |
| Capacity | `min(1, capacity / donation_meals)`; unknown quantity gives a neutral 0.5 | can they take all of it? |
| Food compatibility | 1.0 preferred category matches, 0.6 no preference or category unknown, 0.3 a different category is preferred | tie-breaker on what organisations actually want |
| Reliability | `(completed + 0.7 * 5) / (resolved + 5)` | favour organisations that really collect; a new one starts at 0.7 instead of 0 |

`d` is the Haversine distance in km; `travel_time = d / 20 km/h`.

**Overall:** `MatchScore = 100 x (wD*Distance + wT*Timeliness + wC*Capacity + wF*Compatibility + wR*Reliability) / (wD+wT+wC+wF+wR)`
with defaults wD 0.30, wT 0.25, wC 0.20, wF 0.15, wR 0.10. The weights and every constant above live in the `matching_config` table, so they can be changed (and the effect measured) without editing code.

Ties are broken by: higher score (compared to 6 decimals), then nearer, then lower organisation id.

### Two design decisions worth defending
1. **Urgency is not in the sum on purpose.** How urgent a donation is (time until expiry) is the same for every candidate, so adding it to every score would shift all scores equally and never change the ranking. It is shown to people as a label (very high under 1 h, high under 3 h, medium under 6 h, low beyond; all configurable), and what *does* differ between organisations, how much of the time is left after *their* trip, is the Timeliness factor.
2. **Distance is scored against one shared reference (15 km), not against each organisation's own radius.** Scoring against their own radius would make a 4 km trip look worse for an organisation that set a 5 km radius than for one that set 50 km, which is unfair. The organisation's own radius is still respected, as a hard filter.

## Edge cases (each has a test)
Expired donation; donor or organisation without a location; invalid coordinates (excluded, never an exception); zero capacity; no compatible organisations (empty list, with reasons);
identical scores (deterministic tie-break, independent of input order); very large donation (100,000 meals: ranked, capacity score about 0); very small donation (1 meal);
donation measured in kg or litres (cannot be turned into meals honestly, so capacity is neutral and the page says so); legacy donation with no quantity or diet;
weights that are negative, all zero or non-numeric (rejected; the service falls back to the defaults and logs it).

## Complexity
For *n* candidate organisations: filtering and scoring is O(n) time, sorting O(n log n), memory O(n). Retrieval first narrows candidates with an SQL bounding box
(four comparisons on indexed columns) so *n* is the number of organisations within reach, not all organisations. A test confirms the SQL prefilter never changes the result compared with ranking everyone.

Measured (`php tests/benchmark_matching.php`, PHP 8.3 in a development sandbox; your machine will differ):

| recipients | time | per 1000 |
|---|---|---|
| 100 | 0.7 ms | 7.4 ms |
| 1,000 | 9.8 ms | 9.8 ms |
| 10,000 | 91.9 ms | 9.2 ms |
| 50,000 | 585.6 ms | 11.7 ms |

Time per recipient stays roughly flat (slightly rising, as expected from the sort).

## Worked example (real output)
Donation: 50 meals, vegetarian, expires in 4 h. Four organisations, three eligible:
```
1. NGO A  Match 94%  1.8 km  capacity 60   food fit: Excellent
2. NGO B  Match 83%  3.4 km  capacity 100  food fit: Good
3. NGO C  Match 70%  6.2 km  capacity 40   food fit: Fair
Not eligible: NGO D: Requires vegan food

Why NGO A:
  ✓ 1.8 km away (about 5 min by road)
  ✓ Expires in 4 h, leaving 3 h 55 min spare after travel
  ✓ Capacity available (60 meals for 50)
  ✓ Vegetarian requirement matched
  ✓ Preferred food category matched
  ✓ Reliability 83% (9 of 10 past pickups completed)

NGO A:  distance 88% x 30% = 26.4   timeliness 98% x 25% = 24.4   capacity 100% x 20% = 20.0
        compatibility 100% x 15% = 15.0   reliability 83% x 10% = 8.3    TOTAL 94.2
```
The same breakdown is shown in the app under "How this score was calculated".

## How much do the weights matter? (measured)
`php tests/sensitivity_matching.php`: 60 synthetic donations, 200 synthetic organisations. "Top-1 changed" is how often the first recommendation differs from the default weights; similarity is the Kendall rank correlation of the top 10 (1 = identical).

| variation | top-1 changed | top-10 similarity |
|---|---|---|
| distance x0.5 / x1.5 | 23.3% / 13.3% | 0.660 / 0.775 |
| timeliness x0.5 / x1.5 | 3.3% / 6.7% | 0.921 / 0.926 |
| capacity x0.5 / x1.5 | 6.7% / 0.0% | 0.935 / 0.962 |
| compatibility x0.5 / x1.5 | 25.0% / 15.0% | 0.681 / 0.747 |
| reliability x0.5 / x1.5 | 11.7% / 11.7% | 0.910 / 0.912 |
| distance removed | 46.7% | 0.460 |
| compatibility removed | 56.7% | 0.470 |
| all weights equal | 31.7% | 0.566 |

What this shows, honestly: the ranking is driven mainly by **distance** and by **food compatibility**. Compatibility has more influence than its 15% weight suggests because
it only takes three values (0.3 / 0.6 / 1.0), so it makes big jumps between organisations that do or do not state a preference. Timeliness and capacity matter least on this data.
These weights are reasoned defaults, not learned values; if category preference should matter less, lower `w_compatibility` in `matching_config` and re-run the script.

## Limitations (say these before an examiner does)
- The original weighted scorer remains the safe fallback. An optional supervised ML sidecar is now available; it is only activated after a model has been trained from real labelled match outcomes. Do not describe it as trained until the model artifact exists and its held-out metrics have been reviewed.
- Capacity is in meals. Donations measured in kg, items or litres are not converted (any conversion factor would be invented), so for them capacity is neutral. The donation form encourages entering meals.
- Allergen flags are what the donor ticked. An unticked box is treated as "does not contain", so donors must tick honestly; the form asks explicitly.
- Reliability combines the workflow's real outcomes (completed donations versus withdrawals and uncollected expiries) with the original `reservations` table, if it holds any history. A donor cancelling, or declining before accepting, is never counted against an organisation.
- Travel time uses a fixed average speed and straight-line distance, not live road routing.
- One donation goes to one recipient; splitting a large donation across several organisations is future work.


## Supervised ML ranking (optional sidecar)

The PHP application still applies all hard safety and eligibility filters first. When `COMMUNITYPLATE_ML_URL` points to a running local Python service with a trained model, the service predicts the probability of successful completion for each eligible recipient. The predicted probability becomes the primary ranking score; the original deterministic score is retained as the safe fallback and as a tie-breaker.

- Python service: `ml/app.py` (FastAPI)
- Training: `ml/train.py` (scikit-learn Random Forest classifier)
- Historical data export: `ml/export_training_data.php`
- Features: the five stored factor snapshots — distance, timeliness, capacity, food compatibility and historical reliability.
- Positive label: an accepted match whose donation reached `completed`.
- Negative label: a withdrawn match, or an accepted match whose donation reached `expired`.
- Suggested or merely declined matches are not labelled as failures.
- The training script requires at least 40 labelled rows and both outcome classes. It reports accuracy, precision, recall and ROC AUC on a held-out split.

The current database stores factor snapshots in `matches.score_breakdown`; the training export uses those snapshots rather than reconstructing historical profile values. This first model therefore learns from the historical factor/outcome relationship. It is not a food-safety classifier and cannot override dietary, allergen, verification, capacity, pickup-radius or deadline filters.

To activate it, follow `ml/README.md`. If the Python service is absent, the model is not trained, or the request fails, PHP continues using the existing explainable weighted ranking. Do not present illustrative probabilities as measured performance.

# Item statistics

Staff (org admins, a cohort's instructors and TAs) see per-item statistics for a cohort at `/cohorts/{cohort}/analytics`. Learners never do. The figures help find cards that are too hard, too easy or possibly keyed wrong; they say nothing about individual learners and the page never names one.

## How they are computed

- **Input:** the cohort's `review_logs` answered before a cut-off (`computed_through`). Each item *version* is counted separately, so an edited card starts fresh.
- **First attempts only:** only each learner's first answer to an item version counts (the log with the lowest id). Later answers are spaced repetitions of a card the learner has already seen and would make every item look easier over time. All answers are still counted in `reviews` / `reviews_correct` for reconciliation.
- **Difficulty** (`difficulty_permille`): the share of learners correct on the first try, the classical p-value, in thousandths, rounded half up. Higher means easier. Shown as a percentage with one decimal.
- **Discrimination** (`discrimination_milli`): the corrected point-biserial correlation between being correct on this item and the learner's *rest score*: their share correct on the first try over every other item of the cohort. All versions of the same item are left out of the rest score, and learners who answered no other item are left out of the correlation (`discrimination_learners` counts the rest). With p the share correct among those learners, M₁ and M₀ the mean rest scores of the correct and wrong groups and σ the population standard deviation of all their rest scores:

      r = (M₁ − M₀) / σ × √(p (1 − p))

  Stored in thousandths, rounded half away from zero.
- **Rules version:** every row stores `rules_version` (`ItemStatisticsCalculator::RULES_VERSION`, now 1); change it whenever a definition here changes.

When discrimination cannot be computed it is empty and `discrimination_note` says why:

| Note | Meaning |
|---|---|
| `suppressed` | the group is below the minimum size (see below) |
| `too_few_with_other_items` | fewer learners than the minimum group have answered any other item |
| `no_variation` | everyone got it right, or everyone got it wrong |
| `equal_other_scores` | every learner has the same rest score |

## Small-group suppression

Item versions answered by fewer than `STUDYLOOP_ANALYTICS_MINIMUM_GROUP` learners (default 5, never below 2) are *suppressed*: no difficulty and no discrimination are derived from them, and the page lists them as "Hidden: fewer than 5 learners" without the learner count. Their raw counts stay in `item_statistics` so the rollup can be reconciled with the logs; they are never rendered. Summaries and the chart use shown items only.

## Reading the figures

| Discrimination | Label on the page | What to do |
|---|---|---|
| below 0 | Negative — check the answer key | learners who do well elsewhere miss this card more often; check the key and the wording first |
| 0 – 0.199 | Weak | the card barely separates stronger and weaker learners |
| 0.200 – 0.299 | Fair | |
| 0.300 and above | Good | |

"Needs attention" lists shown items with negative discrimination or first-try success below 20 %. The list puts those first, then the hardest items. The summary gives the number of shown and hidden items and the median first-try success; the chart counts shown items per 20-point band of first-try success, with the counts written out next to the bars.

## Worked example

Five learners answer three items once each (✓ correct, ✗ wrong):

| Learner | Item 1 | Item 2 | Item 3 |
|---|---|---|---|
| 1 | ✓ | ✓ | ✓ |
| 2 | ✓ | ✓ | ✗ |
| 3 | ✓ | ✗ | ✗ |
| 4 | ✗ | ✗ | ✗ |
| 5 | ✗ | ✗ | ✗ |

Item 1: 3 of 5 correct → difficulty 600 (60.0 %). Rest scores over items 2 and 3 are 1, 0.5, 0, 0, 0. The correct group averages 0.5, the wrong group 0; the mean is 0.3 and σ = 0.4; p = 0.6, so r = 0.5 / 0.4 × √0.24 = 0.612. Items 2 and 3 work out the same way to 400 / 0.764 and 200 / 0.559. `tests/Unit/Analytics/ItemStatisticsCalculatorTest.php` checks these numbers and `tests/Feature/Analytics/CohortAnalyticsTest.php` reproduces them through real review submissions.

## When it runs

`php artisan analytics:rollup --queue` is scheduled daily at `STUDYLOOP_ANALYTICS_ROLLUP_AT` (UTC, default 02:30) and puts one `RollupCohortAnalytics` job per cohort on the `analytics` queue. The cut-off is the start of the minute the command ran, fixed when the job is dispatched, so a retried job computes the same rows. Each run replaces the cohort's rows in one transaction. Without `--queue` the command runs inline (`--cohort=<id>` for one cohort), which is handy after seeding demo reviews.

Logs are read in id order in chunks of 5,000 with only the columns needed; memory grows with the number of learner × item-version pairs, not with the number of logs.

## Reconciliation

`php artisan analytics:verify [--cohort=<id>]` checks the stored rows against the review logs without going through the rollup's code: it recounts the logs answered before each cohort's `computed_through` with grouped SQL (a learner's first answer is their log with the lowest id) and lists every disagreement by code. It writes nothing and exits 1 when anything disagrees; rerun `analytics:rollup` for the cohorts it lists.

| Code | Meaning |
|---|---|
| `mixed_cut_off` | rows of one cohort were computed through different times (a rollup replaces all of them at once) |
| `missing_row` / `extra_row` | an item version answered before the cut-off has no row, or a row has no answers behind it |
| `count_mismatch` (`learners`, `first_correct`, `reviews`, `reviews_correct`) | a stored counter differs from the recount |
| `rules_version` | the row was computed under other definitions than the current `RULES_VERSION` |
| `suppression_mismatch` | the row is hidden although its group reaches the minimum, or shown although it doesn't — also what you see after changing `STUDYLOOP_ANALYTICS_MINIMUM_GROUP` until the next rollup |
| `figures_on_suppressed` | a hidden row carries a difficulty or discrimination |
| `difficulty_mismatch` | the stored first-try share is not `first_correct ÷ learners` rounded half up |

Discrimination is not recomputed by the check (it needs every learner's rest score); the calculator's unit tests and the worked example above cover it. Answers given after the cut-off never count as a disagreement — they belong to the next night's rollup.

`tests/Feature/Analytics/AnalyticsReconciliationTest.php` covers each code, rollups with chunk sizes from 1 to 16 giving the same rows as the default, and the suppression boundary: with five learners per card, minimum group sizes 2, 4 and 5 show every card and 6 and 10 hide all of them with no figures. A card answered by enough learners whose rest score exists for fewer than the minimum is shown with its difficulty but no discrimination (`too_few_with_other_items`).

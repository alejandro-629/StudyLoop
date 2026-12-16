# Performance: due queue and analytics under load

`php artisan reviews:load-test` fills the current database with one synthetic cohort and measures the queries a learner's review page runs, then the nightly analytics over the same data. It refuses `staging` and `production`; run it against a scratch database:

```bash
touch /tmp/load.sqlite
DB_CONNECTION=sqlite DB_DATABASE=/tmp/load.sqlite QUEUE_CONNECTION=sync CACHE_STORE=array \
  php artisan migrate --force
DB_CONNECTION=sqlite DB_DATABASE=/tmp/load.sqlite QUEUE_CONNECTION=sync CACHE_STORE=array \
  php -d memory_limit=2G artisan reviews:load-test   # --learners=2000 --items=250 --reviews=2 --samples=50
```

The defaults give 2,000 learners × 250 items (two published decks, at most 200 items each) × 2 reviews = **1,000,000 review logs** and 500,000 review states, with due dates spread from two weeks ago to two weeks ahead. It times `DueQueue::for` and `DueQueue::reviewedOn` for 50 learners spread over the cohort, prints the query plan of every statement the first review page ran, then times `ItemStatisticsRollup` and `analytics:verify` for the cohort and exits 1 if the reconciliation finds any issue. Everything it writes sits under an organization named `load-test-<random>`.

## Results

SQLite 3 (file database), static PHP 8.3 CLI, one run on 2026-12-16:

| Measure | Value |
|---|---|
| review logs / review states | 1,000,000 / 500,000 |
| seeding | 77 s |
| due queue, median / p95 / max | 8.3 / 10.2 / 12.3 ms |
| answers today, median / p95 / max | 0.22 / 0.41 / 0.67 ms |
| queries per review page | 6 |
| analytics rollup for the cohort | 20.8 s |
| `analytics:verify` for the cohort | 1.8 s, 0 issues |

Every review page statement is answered from an index (`SEARCH … USING INDEX`): the cohort membership (`cohort_user` unique), the latest deck versions (`deck_versions (deck_id, version)` unique), the learner's states (`review_states (user_id, cohort_id, due_on)`), retired items by primary key and the day's answers (`review_logs (user_id, cohort_id, study_day)`, covering). The due queue's cost is dominated by building the cards of 250 items in PHP, not by the database.

## Finding: the day's answer count did not use the study day

`DueQueue::reviewedOn` used `whereDate('study_day', …)`, which Laravel turns into `strftime('%Y-%m-%d', study_day) = ?` on SQLite and `date(study_day) = ?` on MySQL. Wrapping the column stopped the index at `(user_id, cohort_id)`, so the count read every log the learner had ever written in the cohort. It now uses a half-open range (`study_day >= day AND study_day < day + 1`), which narrows the same index by the study day as well. On the run above (500 logs per learner) the median count went from 0.20 to 0.08 ms; the gap grows with each learner's history. `tests/Feature/Reviews/DueQueuePerformanceTest.php` fails if any review page statement turns into a table scan or the count stops constraining `study_day`.

No new index was needed for the review page. The nightly rollup reads one cohort's logs in id order; on MySQL the `review_logs.cohort_id` foreign key index serves that directly. SQLite creates no index for foreign keys, so there it walks the primary key and reads other cohorts' logs too — acceptable for local development, not a production setup.

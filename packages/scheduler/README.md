# studyloop/scheduler

Framework-free scheduling code for StudyLoop. It has no Laravel, Carbon or database dependencies (a Pest architecture test in the app enforces this), so its rules can be tested with plain inputs and outputs.

## Contents

- `Grade`: SM-2 answer quality 0–5; 3 and above counts as correct.
- `StudyDay`: the learner's day as `Y-m-d`. A study day starts at 04:00 in the learner's timezone, so a review at 01:30 counts toward the previous calendar day. Supports adding days, day differences and ordering, independent of the server timezone.

- `Scheduler`: the interface every algorithm implements — `review(state, review)` for one answer and `replay(reviews)` to fold a whole history, oldest first, into a state.
- `Sm2`: classic SM-2 with integer arithmetic. The ease factor lives in exact hundredths (`ReviewState::easeHundredths`, 250 = 2.50), so replaying a history never drifts.
- `ReviewState` / `Review`: the learner-and-item state (repetitions, interval, ease, due day, last review day, review count) and one graded review on a study day.

## SM-2 rules

1. A new item starts with repetitions 0, interval 0 and ease 2.50, and is due immediately.
2. After every review the ease becomes `ease + 0.1 − (5 − q) × (0.08 + (5 − q) × 0.02)`, never below 1.30. There is no upper limit.
3. A miss (grade 0–2) resets repetitions to 0 and the interval to 1 day.
4. A correct answer (grade 3–5) adds a repetition: 1 day for the first, 6 days for the second, then the previous interval × the new ease, rounded half up, capped at 36,500 days.
5. The item is due on the review's study day plus the interval. Reviewing early, late or twice on the same day does not change the interval.
6. A review dated before the previous one is refused (`InvalidReviewInput`), so a replayed history must be in order.

## Golden fixtures

`tests/fixtures/sm2-golden.json` lists review histories (UTC instant, learner timezone, grade) and the exact state expected after each review: steady and perfect streaks, the ease floor, lapses, blackouts, late-night reviews in Bogotá, the year change in Tokyo, both 2027 clock changes in Madrid, off-schedule reviews and the interval cap. The expectations were cross-checked against a separate implementation using decimal arithmetic. `Sm2GoldenTest` checks every step and that replaying each history gives the same final state.

## Tests

From the app root the package runs as the `Scheduler` Pest suite (`composer test`). On its own:

```bash
composer install
vendor/bin/pest
```

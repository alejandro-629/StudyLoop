# Scheduling math

How an answer becomes a grade, and how a grade becomes the next due date. Everything here is deterministic: the same items, answers and review times always give the same grades and due dates, on any server and in any order of replay.

- Grading: `App\Support\Reviews\AnswerGrader` with `App\Support\Items\AnswerNormalizer` (rules version 2), pinned by `tests/fixtures/grading-golden.json`.
- Scheduling: `StudyLoop\Scheduler\Sm2` and `StudyDay` in `packages/scheduler`, pinned by `packages/scheduler/tests/fixtures/sm2-golden.json`.

Every worked example below is a case in one of those two fixtures.

## 1. From answer to grade

A learner answers the item exactly as it was published in the deck version they are studying. The answer is graded first; only a correct answer asks how hard recall was.

| Outcome | Grade (0–5) |
|---|---|
| Correct, rated **Easy** | 5 |
| Correct, rated **Good** (default) | 4 |
| Correct, rated **Hard** | 3 |
| Wrong | 1 |
| No answer at all (empty text, every cloze gap empty) | 0 |

Grade 2 is part of SM-2 but is never produced by the review screen; the scheduler still accepts it (fixture case `blackouts`).

### Comparing text

Short answers and cloze gaps are compared after normalizing both the learner's text and each accepted answer:

1. Full Unicode case folding — `Straße` → `strasse`, `ΣΟΦΟΣ` → `σοφοσ`.
2. Compatibility decomposition (NFKD), then accents and other combining marks are removed — `corazón` → `corazon`, `İzmir` → `izmir`, `３０４` → `304`.
3. Invisible format characters are removed — soft hyphen, zero-width space and joiner, byte order mark.
4. Latin letters that Unicode does not decompose are spelled with base letters: `ø` → `o`, `ł` → `l`, `đ` and `ð` → `d`, `ħ` → `h`, `ı` → `i`, `ŧ` → `t`, `æ` → `ae`, `œ` → `oe`, `þ` → `th`.
5. Every run of punctuation becomes one space; whitespace is collapsed and trimmed.

What is **not** forgiven: spelling variants (`color` ≠ `colour`), word order, joined versus hyphenated words (`email` ≠ `e-mail`, because the hyphen becomes a space), symbols (`C++` ≠ `C`) and digits versus number words. Authors list such variants as separate accepted answers.

The rules do not read the server locale, the clock or the database. Invalid UTF-8 is replaced before comparing, so even a broken request gets a stable result. Each review log stores `grading_rules` (the version above), so if the rules change later, older answers can be told apart from newer ones; logs written before the column existed have version 1, which used simple lower-casing and lacked steps 3 and 4.

| Fixture case | Accepted | Learner typed | Result |
|---|---|---|---|
| `sharp-s` | `Straße` | `strasse`, rated Easy | correct, grade 5 |
| `spanish-accents-punctuation` | `corazón` | `Corazon!` | correct, grade 4 |
| `polish-l-stroke` | `Łódź` | `Lodz`, rated Hard | correct, grade 3 |
| `cloze-alternatives` | `{{ETag\|entity tag}}`, `{{revalidate}}` | `Entity-Tag`, ` REVALIDATE` | correct, grade 4 |
| `spelling-variant` | `colour` | `color`, rated Easy | wrong, grade 1 (the rating is ignored) |
| `only-punctuation` | `yes` | `?!` | wrong, grade 1 (something was typed) |
| `cloze-partly-blank` | two gaps | `ETag`, empty | wrong, grade 1 |
| `blank` | `yes` | spaces only | no answer, grade 0 |

## 2. The study day

Due dates are calendar dates (`Y-m-d`), not instants. A review belongs to the learner's **study day**: the local date in the learner's timezone, except that the day starts at **04:00**, so a review at 01:30 counts toward the previous date.

study day = local date of (review instant in the learner's zone), minus one day if the local hour is before 4

Because the rule reads the local wall clock, clock changes need no special case:

- `bogota-late-night`: 2026-11-21 06:30 UTC is 01:30 in Bogotá (UTC−5) → study day **2026-11-20**.
- `tokyo-new-year`: 2026-12-31 19:30 UTC is 04:30 on 1 January in Tokyo (UTC+9) → study day **2027-01-01**.
- `madrid-spring-forward`: on 2027-03-28 Madrid skips from 02:00 to 03:00. 01:30 UTC is 03:30 CEST → still **2027-03-27**; 02:00 UTC is 04:00 CEST → **2027-03-28**.

A review is never dated before the item's previous review: if the learner moves to a timezone further west and their new study day would be earlier, the previous review's day is used.

## 3. SM-2

Each learner × cohort × item has a state: repetitions *n*, interval *I* (days), ease *EF*, due date. A new item starts at *n* = 0, *I* = 0, *EF* = 2.50 and is due straight away.

After a review with grade *q* on study day *d*:

1. **Ease**, after every review, right or wrong:
   *EF'* = max(1.30, *EF* + 0.1 − (5 − *q*) × (0.08 + (5 − *q*) × 0.02))
2. **Repetitions and interval:**
   - *q* < 3 (a miss): *n'* = 0, *I'* = 1.
   - *q* ≥ 3: *n'* = *n* + 1; *I'* = 1 if *n'* = 1, 6 if *n'* = 2, otherwise round-half-up(*I* × *EF'*), at most 36,500.
3. **Due date:** *d* + *I'* days.

Ease is stored as a whole number of hundredths (2.50 is 250), so the formula has no floating point: the change is `10 − s × (8 + 2s)` hundredths with *s* = 5 − *q*, and the interval is `intdiv(I × EF' + 50, 100)`.

<!-- ease-changes:start -->
| Grade | Ease change |
|---|---|
| 5 | +0.10 |
| 4 | +0.00 |
| 3 | −0.14 |
| 2 | −0.32 |
| 1 | −0.54 |
| 0 | −0.80 |
<!-- ease-changes:end -->

(`tests/Unit/Docs/SchedulingMathDocTest.php` checks this table against `Sm2::nextEase`.)

When the review happens does not matter: reviewing early, twice on the same day or months late uses the stored interval, not the days that actually passed (classic SM-2; fixture case `off-schedule`).

### Worked example: always "Good" (`steady-good`)

| Study day | Grade | *EF'* | *n'* | Interval | Due |
|---|---|---|---|---|---|
| 2026-11-02 | 4 | 2.50 | 1 | 1 | 2026-11-03 |
| 2026-11-03 | 4 | 2.50 | 2 | 6 | 2026-11-09 |
| 2026-11-09 | 4 | 2.50 | 3 | 6 × 2.50 = 15 | 2026-11-24 |
| 2026-11-24 | 4 | 2.50 | 4 | 15 × 2.50 = 37.5 → **38** | 2027-01-01 |
| 2027-01-01 | 4 | 2.50 | 5 | 38 × 2.50 = 95 | 2027-04-06 |

### Worked example: a lapse (`lapse-after-streak`, Bogotá)

| Study day | Grade | *EF'* | *n'* | Interval | Due |
|---|---|---|---|---|---|
| 2026-11-02 | 5 | 2.60 | 1 | 1 | 2026-11-03 |
| 2026-11-03 | 5 | 2.70 | 2 | 6 | 2026-11-09 |
| 2026-11-09 | 4 | 2.70 | 3 | 6 × 2.70 = 16.2 → 16 | 2026-11-25 |
| 2026-11-25 | 1 | 2.70 − 0.54 = 2.16 | 0 | 1 | 2026-11-26 |
| 2026-11-26 | 4 | 2.16 | 1 | 1 | 2026-11-27 |
| 2026-11-27 | 4 | 2.16 | 2 | 6 | 2026-12-03 |
| 2026-12-03 | 3 | 2.16 − 0.14 = 2.02 | 3 | 6 × 2.02 = 12.12 → 12 | 2026-12-15 |

The miss keeps the lowered ease, so the item comes back more often than before the lapse.

### Worked example: the ease floor (`hard-answers-reach-floor`)

Each "Hard" answer lowers the ease by 0.14: 2.36, 2.22, … 1.38 after the eighth. The ninth would give 1.24 and is held at **1.30**. The tenth answer gets 185 × 1.30 = 240.5 → **241** days.

### Worked example: the cap (`interval-cap`)

With "Easy" every time the intervals run 1, 6, 17, 49, 147, 456, 1,459, 4,815, 16,371; the next would be 16,371 × 3.50 ≈ 57,299, so it is capped at **36,500** days and stays there.

## 4. Replay

Each review log stores the grade, the study day and the algorithm. Folding a learner's logs for an item through the card's algorithm (`Sm2::replay`, or `Fsrs::replay` for FSRS cards) must give exactly the stored state; `php artisan reviews:verify` checks this for every learner. Replays use the stored grades, never re-grade the stored response, so a later change to the grading rules cannot move existing due dates.

## 5. FSRS (feature flag)

`STUDYLOOP_SCHEDULER=fsrs` schedules cards with FSRS-6 (`StudyLoop\Scheduler\Fsrs`) instead of SM-2. The flag only applies to a card's **first** review: `review_states.algorithm` records the algorithm a card started with, every later answer and every replay uses that one, and `reviews:verify` reports a card whose logs name another algorithm. Turning the flag on or off therefore never moves an existing due date. `php artisan deploy:check` refuses any value other than `sm2` or `fsrs` (`unknown_scheduler`).

### Rules

FSRS keeps two numbers per card instead of an ease: **stability** S (days until the predicted recall probability falls to 90 %) and **difficulty** D (1–10). Settings: the default FSRS-6 parameters w0–w20 (`Fsrs::PARAMETERS`), desired retention 0.9, cap 36,500 days, no learning or relearning steps, no fuzzing.

| Step | Formula |
|---|---|
| Rating | grades 0–2 → Again (1), 3 → Hard (2), 4 → Good (3), 5 → Easy (4) |
| First review | S = w[rating − 1]; D = w4 − e^(w5·(rating − 1)) + 1, clamped to 1–10 |
| Retrievability after t whole study days | R = (1 + F·t / S)^(−w20), F = 0.9^(−1/w20) − 1 |
| Later review, same study day | S′ = S · e^(w17·(rating − 3 + w18)) · S^(−w19), never lower for Hard/Good/Easy |
| Later review, correct | S′ = S · (1 + e^w8 · (11 − D) · S^(−w9) · (e^((1 − R)·w10) − 1) · (w15 if Hard) · (w16 if Easy)) |
| Later review, Again | S′ = min(w11 · D^(−w12) · ((S + 1)^w13 − 1) · e^((1 − R)·w14), S / e^(w17·w18)) |
| Difficulty | D′ = w7 · D₀(Easy) + (1 − w7) · (D − w6·(rating − 3) · (10 − D) / 9), clamped to 1–10 |
| Interval | S′ / F · (0.9^(−1/w20) − 1), rounded half to even, 1 to 36,500 days |

S and D are stored as whole millionths (`stability_microdays`, `difficulty_millionths`) and rounded half away from zero after every review, so replays are exact. The ease column stays at 2.50 for FSRS cards and `repetitions` counts consecutive correct answers, as for SM-2.

Unlike SM-2, **when** a review happens matters: R is lower the longer the learner waited, so a late correct answer raises S more and an early one less. Same-day repeats use the short-term formula, so cramming a card several times in one day barely moves it.

### Cross-check against the reference

`packages/scheduler/tests/fixtures/fsrs-reference.json` is written by `packages/scheduler/tools/fsrs_reference.py` from **py-fsrs 6.3.4**, the open-source reference implementation by the Open Spaced Repetition project, run with the settings above and reviews at 12:00 UTC on whole days (so its elapsed days equal our study-day differences). It holds 30 histories and 309 reviews: Good/Easy/Hard streaks, first answers of each rating, a lapse, same-day repeats, early and overdue reviews, the difficulty floor and ceiling, the 36,500-day cap and 20 seeded random histories. `FsrsReferenceTest` checks after every review that the interval and due day are identical and that stability and difficulty are within 1e-5 (relative for stability) of the reference — the only difference is our rounding to millionths, which builds up over a history but stays below 2e-6 on these 309 reviews.

### Comparison: always "Good" on the due day

| Review | SM-2 interval | FSRS interval | FSRS stability | FSRS difficulty |
|---|---|---|---|---|
| 1 | 1 | 2 | 2.3065 | 2.1181 |
| 2 | 6 | 11 | 10.9643 | 2.1112 |
| 3 | 15 | 46 | 46.2802 | 2.1043 |
| 4 | 38 | 163 | 162.8622 | 2.0975 |
| 5 | 95 | 497 | 497.4472 | 2.0906 |
| 6 | 238 | 1,346 | 1,345.5288 | 2.0837 |

With default parameters FSRS spaces an easily remembered card out much faster than SM-2. After a lapse it recovers more slowly: in `lapse-after-streak` an Again after five Goods drops S from 497.4 to 6.9 days and raises D from 2.09 to 7.39, and the next Goods give 17, 37, 77 and 151 days, where SM-2 restarts at 1, 6 and then grows by the (lowered) ease.

### Which one to use

| | SM-2 | FSRS |
|---|---|---|
| State | repetitions, interval, ease (exact hundredths) | stability, difficulty (millionths) |
| Uses review timing | no | yes (elapsed study days) |
| Reviews per card for the same retention | more | fewer, according to the FSRS authors' benchmarks |
| Tuning | none | default parameters; per-cohort fitting is not implemented |
| Explaining a due date | one multiplication | needs the formulas above |

SM-2 stays the default: its due dates are easy to explain to learners and instructors. FSRS is available behind the flag for pilots; `review_logs` keeps everything needed to compare the two later (grade, study day, algorithm and the due date each answer produced).

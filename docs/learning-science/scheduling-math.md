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

Each review log stores the grade, the study day and the algorithm. Folding a learner's logs for an item through `Sm2::replay` must give exactly the stored state; `php artisan reviews:verify` checks this for every learner. Replays use the stored grades, never re-grade the stored response, so a later change to the grading rules cannot move existing due dates.

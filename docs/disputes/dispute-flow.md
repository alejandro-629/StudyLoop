# Disputes

A learner who thinks a card is wrong can dispute it; the cohort's teaching assistants, instructors and org admins decide.

## Learner side

After answering a card in a review session (`/cohorts/{cohort}/review`), the feedback shows **Dispute this card**. The learner picks a reason and may add a note:

| Reason code | Shown as | Note |
|---|---|---|
| `answer_key_wrong` | My answer should count / the answer key is wrong | optional |
| `question_unclear` | The question is unclear | optional |
| `not_in_material` | This is not in the course material | optional |
| `other` | Something else | required |

Rules (`App\Actions\Disputes\OpenDispute`):

- Only the cohort's learners (`CohortPolicy::dispute`), only for a card in one of the cohort's published deck versions, and only after they have answered it.
- One dispute per learner and **item version** (unique index); a later version of the item can be disputed again.
- The dispute keeps the deck version and the learner's latest answer, so staff see the card exactly as it was shown.
- Notes are plain text, at most 1,000 characters; control and invisible format characters are dropped (`App\Support\Disputes\DisputeText`). Blade escapes them on output.
- Disputing never changes the learner's grade or schedule.

Once disputed, the card shows the dispute's status, and after the decision the outcome and the note from staff.

## Staff side

`/cohorts/{cohort}/disputes` (linked from the dashboard) lists open disputes oldest first and, under **Decided**, the latest decisions. Each entry shows the card as shown, the answer key, the learner's answer, reason and note. A decision needs an outcome and a note for the learner:

| Outcome code | Status | Effect |
|---|---|---|
| `retire_item` | resolved | The item is retired in the same transaction and leaves every learner's review queue at once (`DueQueue` skips retired items); decks with it can't be published again until it is removed. |
| `needs_correction` | resolved | The item stays; an instructor edits it and publishes a new deck version. |
| `answer_stands` | rejected | Nothing changes. |
| `out_of_scope` | rejected | Nothing changes. |

Decisions are final: `ResolveDispute` locks the row and only decides an open dispute, so a second tab or a second TA gets "This dispute was already decided." The resolver and time are recorded. Dispute ids sent by the browser are only looked up inside the page's cohort.

## Not built yet

- Dispute counts per item in the analytics dashboard and AI dispute summaries (stretch).
- Response-time targets and reminders for open disputes.

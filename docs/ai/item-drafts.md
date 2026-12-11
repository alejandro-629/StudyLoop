# AI item drafts

An instructor picks one section of parsed course material and asks for a mix of item types. A model proposes items; StudyLoop validates every proposal and keeps it apart from the item bank until an instructor accepts it. Accepted drafts become **draft** items, which still have to be published in a deck before any learner sees them. AI never grades, schedules or publishes. What the model may and may not influence, and the reviewers' reason codes, are in [trust-boundary.md](trust-boundary.md).

```
workbench "Draft items" → RequestItemDrafts (ai_draft_runs: queued)
  → DraftItemsForSection job (queue, 3 tries, backoff 10 s / 60 s)
      section hash re-checked → ItemDrafter (mock | Laravel AI SDK agent)
      → DraftValidator per proposal → ai_item_drafts (pending | invalid)
  → review workbench: accept (as is or edited) → items (origin ai, status draft)
                      reject with reason code
```

## What the model sees

`App\Ai\Agents\ItemDraftAgent` sends the versioned instructions in `resources/prompts/item-drafts.v1.md` and one user message with the requested types, the maximum count, the section heading and the section text. Nothing else: no learner names, emails, answers or review history. Each run stores `prompt_version` and the SHA-256 of the instructions sent (`prompt_sha256`), plus the provider and the model that answered.

## Structured output

The agent asks for this schema (Laravel AI SDK structured output). The answer is still treated as untrusted input.

| Field | Type | Meaning |
|---|---|---|
| `items` | array | The proposals, in order. |
| `items[].type` | `multiple_choice` \| `cloze` \| `short_answer` | Must be one of the requested types. |
| `items[].prompt` | string | The question; cloze gaps as `{{answer\|alternative}}`. |
| `items[].choices` | string[] | Multiple choice only (2–6, distinct). |
| `items[].correct_choice` | integer \| null | Zero-based index of the one correct choice (multiple choice only). |
| `items[].accepted_answers` | string[] | Short answer only (1–10, distinct). |
| `items[].quote` | string | The supporting passage, copied exactly from the section. |
| `items[].quote_start` | integer | Position of the quote's first character in the section text, in Unicode code points. |

An answer without a list under `items` fails the whole run as `invalid_output`; nothing is kept.

## Validation rules

Each proposal is checked by `App\Support\Drafts\DraftValidator`. A proposal that breaks any rule is stored with status `invalid` and the list of broken rules (`problems`), so it can be audited but never accepted. The job logs only the rule codes.

| Rule code | Refused when |
|---|---|
| `malformed` | a field is missing or has the wrong type |
| `too_many` | the proposal is beyond the requested count |
| `type_not_requested` | its type was not requested |
| `span_out_of_range` | the quote is empty, runs past the end of the section, or is longer than an item may cite |
| `span_mismatch` | the section text at `quote_start` is not exactly the quote |
| `prompt` | the prompt is empty, too long, or (cloze) has invalid gaps |
| `choices` | fewer than 2 or more than 6 choices, an empty choice, or two choices that are equal once case, accents and punctuation are ignored |
| `answer_key` | `correct_choice` does not point at one of the choices |
| `accepted_answers` | short-answer answers are missing, empty or repeated |
| `near_duplicate` | the prompt's normalized word set is at least 80 % similar (Jaccard) to a non-retired item of the course, a pending or accepted draft, or an earlier draft of the same run |

Content rules are the same ones manual items follow (`ItemContentValidator`), including re-reading the cited span against the section hash. Offsets stored on the draft are absolute (into the material version's normalized text), like items.

## Runs

| Status | Meaning |
|---|---|
| `queued` / `running` | waiting for or inside the job; asking again for the same section returns this run |
| `completed` | proposals stored; `valid_count` pending, `invalid_count` refused |
| `failed` | `model_unavailable` (provider errors on all 3 attempts), `invalid_output`, `section_changed` (the section no longer matches its hash, so it was not sent), or `budget_exhausted` (the organization's monthly token budget ran out before the call) |

Drafts are inserted in the same transaction that completes the run, and only while the run is still queued or running, so a retried or duplicated job never stores them twice.

## Review workbench

`/courses/{course}/drafts` (org admins and the course's instructors decide; TAs read only). The left side shows the section with the cited passage highlighted; the right side shows the proposal in an editable form.

- **Accept** creates an item with origin `ai` and status `draft`, citing the draft's span. Edits to the prompt, choices, answer key or accepted answers are allowed and recorded (`edited`); the passage cannot be changed. If the passage no longer reads the drafted text, accepting is refused.
- **Reject** needs a reason code — `factually_wrong`, `ambiguous`, `trivial`, `off_syllabus` — and takes an optional note (≤ 500 characters).
- A draft is decided once; a second decision (another tab, another reviewer) is refused.
- Keys: `J`/`K` next and previous draft, `A` accept, `R` jump to the reject reason.

AI items still marked `in_review` cannot be published in a deck (`awaiting_review`).

## Live updates and co-reviewers

With Reverb running (`BROADCAST_CONNECTION=reverb`, Compose service `reverb`), the workbench joins the presence channel `presence-course.{course}.drafts`:

| Event | Sent when | Payload | The workbench |
|---|---|---|---|
| `draft.run-updated` | a run is queued, starts, completes or fails | `runId`, `status`, `failureReason`, `validCount`, `invalidCount` | reloads the list and the recent requests |
| `draft.decided` | a draft is accepted or rejected | `draftId`, `status`, `decidedBy` (user id) | if it was the draft you had open and someone else decided it, says so and moves to the next one |
| whisper `viewing` | a reviewer opens a draft (client to client) | the reviewer's id and the draft id | shows "… also has this draft open" on that draft |

The page lists the other reviewers who have the workbench open ("Live: also reviewing …").

- **Who may join:** exactly who may open the workbench (`CoursePolicy::viewItems`) — org admins and the course's instructors and TAs, from their cohort roles; members share their id, name and whether they can decide. Learners, other organizations and unknown courses get 403 from `/broadcasting/auth`. Drafts belong to a course, not a cohort, so the channel is per course; a cohort role in any cohort of the course counts, as for the workbench itself.
- **What is sent:** ids, statuses, counts and user ids only. No material, draft text or rejection notes go over the socket.
- **Not trusted:** whispers come from other browsers and are only a hint. Decisions are still taken under a row lock on the server and a second decision is refused.
- **Optional:** events are sent after the database work has committed. If Reverb is down, the failure is logged (`realtime.broadcast_failed`, class names only) and the job or decision carries on. Without a Reverb key in the browser (`VITE_REVERB_APP_KEY`), the page polls every 5 s while a run is queued or running, as before. Learner review sessions never use WebSockets.

## Providers

| `AI_PROVIDER` | What answers | Settings |
|---|---|---|
| `mock` (default) | `MockDraftWriter`, in process: it gaps the longest word of each sentence, so drafts are plain but always grounded and repeatable. No network. | none |
| `hosted` | a cloud model through the Laravel AI SDK | `AI_HOSTED_PROVIDER` (SDK provider, default `openai`; its key goes in the SDK's own variable such as `OPENAI_API_KEY`), `AI_HOSTED_MODEL` (empty = the provider's default), `AI_TIMEOUT_SECONDS` (60) |
| `local` | a model server you run yourself, through the same SDK agent | `AI_LOCAL_PROVIDER` (default `ollama`, URL in `OLLAMA_URL`), `AI_LOCAL_MODEL`, `AI_LOCAL_TIMEOUT_SECONDS` (180 — local models are often slower) |

The provider is stored on the run when it is requested, so a run keeps its provider if the setting changes while it waits in the queue. Whatever the provider, the request, schema, validation and review are the same. Tests use the SDK fakes (`ItemDraftAgent::fake()`).

## Token budget

Each organization may spend `AI_MONTHLY_TOKEN_BUDGET` tokens (input + output, default 200,000) per calendar month in UTC; `0` turns drafting off. Usage is the sum of the organization's usage records since the first of the month.

- While the month's usage is at or above the budget, a new request is refused on the form ("used its AI token budget for the month", with the reset date) and nothing is queued.
- The job checks again right before calling the model; a run queued before the budget ran out fails as `budget_exhausted` without a call.
- A call that is already in flight finishes and is recorded, so usage can end above the budget by the calls running at that moment.
- Manual item authoring is never limited.

The workbench shows the month's usage under the request form.

## Usage records

Every model call — answered, malformed or failed — writes one row to `ai_usage_records`: organization, course, run, attempt, provider (`mock`/`hosted`/`local`), SDK provider, model, prompt version and SHA-256, outcome (`answered`, `invalid_output`, `error`), exception class for errors (never the message, which may echo the request), input and output tokens, whether they are estimated, and latency in milliseconds. Rows are append-only and stay when the run or course is deleted, so the month's total does not drop.

Providers report tokens; the mock writer has no tokenizer, so its tokens are estimated at four characters per token and marked `tokens_estimated`. Failed calls record 0 tokens (the provider did not report any). The workbench's recent requests list shows each run's tokens and model time across its attempts.

No course text, learner data or model output is stored in usage records; drafts keep the model's output, and the run keeps the prompt version.

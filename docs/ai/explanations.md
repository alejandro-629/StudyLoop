# "Why?" explanations

After answering a review card, a learner can press **Why?** to see why the correct answer is right. The explanation is written by a model from the item's linked source span only, must quote that span word for word, and is shown with an **AI-written** label next to the quoted passage and where it comes from (material title › section heading).

## What the model sees

`App\Ai\Explanations\ExplanationPrompt` builds the request from the published deck snapshot the learner was shown:

- the question as learners saw it (cloze gaps masked as `_____`), the choices of a multiple-choice item and the correct answer (each cloze gap with its accepted alternatives);
- the section heading and the item's span, re-read from the material version and checked against the section hash and the item's span hash first (`ExplainItem::verifiedSpan`). A span that no longer matches is never sent; the explanation fails as `source_changed`.

The learner's own answer, name and account are never sent, so learner text cannot inject instructions. The instructions are versioned in `resources/prompts/item-explanations.v1.md` (`studyloop.ai.explanation_prompt`); each explanation stores the prompt version and the SHA-256 of the exact text.

## Schema and checks

The model answers `{"covered": bool, "explanation": string, "quote": string}` (`App\Ai\Agents\ItemExplanationAgent`). `App\Support\Explanations\ExplanationValidator` treats it as untrusted:

| Rule code | Refused when |
|---|---|
| `malformed` | `covered` is not a boolean, or `explanation`/`quote` is missing or not a string |
| `explanation_length` | the explanation is empty or longer than `studyloop.ai.max_explanation_characters` (600) |
| `explanation_content` | the explanation contains a link (`http://`, `https://`, `www.`, `mailto:`, Markdown link), markup (`<…`) or control/invisible format characters |
| `quote_too_short` | the quote is shorter than `studyloop.ai.min_quote_characters` (12), or than the whole span when the span is shorter |
| `quote_not_in_span` | the quote does not appear character for character inside the span |

The quote's position is found by us inside the span and stored as code-point offsets into the material version's normalized text (`quote_start`, `quote_end`), always within the item's span. The model is never asked for offsets.

`covered: false` gives the fallback: *"This isn't covered in your course material; ask your instructor."* Items without a linked span get the same fallback straight away, without a model call (`no_source`).

## Statuses and caching

Explanations are cached in `ai_explanations`, one row per item, item version and prompt version, shared by every learner. Editing an item creates a new version, so learners of a newer deck version get a new explanation; learners still on the older snapshot keep the old one.

| Status | Meaning | Learner sees |
|---|---|---|
| `pending` | queued on the `ai` queue | "Preparing an explanation…" (the panel polls every 2 s) |
| `ready` | checked and quoting the span | AI label, explanation, quoted passage and its source |
| `not_covered` | the span does not explain the answer, or the item cites no source (`no_source`) | the fallback |
| `failed` | `model_unavailable` (after 3 attempts), `budget_exhausted`, `source_changed` or `invalid_output` (rule codes in `problems`; nothing of the answer is shown or kept) | "not available"; **Try again** for the first two |

Only outages and an exhausted budget are retried, and only when a learner asks again at least `studyloop.ai.explanation_retry_after_minutes` (10) after the failure; the other reasons give the same result until the item or the material changes.

Every model call is recorded in `ai_usage_records` with purpose `item_explanations` and the explanation's id, and counts against the organization's monthly token budget (`AI_MONTHLY_TOKEN_BUDGET`) together with item drafting. `AI_PROVIDER=mock` uses `MockExplainer`, which quotes the first sentence of the span containing the correct answer and otherwise answers "not covered".

## Access

Only the cohort's learners can ask (`CohortPolicy::review`), only for a card in one of the cohort's published deck versions and only after they have answered it, so **Why?** never reveals an answer early. The panel re-reads the explanation on every render and shows it only if it belongs to the item version on screen.

Tests: `tests/Feature/Explanations/ExplanationTest.php`.

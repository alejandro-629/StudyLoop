# Items, accepted answers and decks

An **item** is one practice question in a course's item bank. Instructors and org admins write and edit items (`/courses/{course}/items`), TAs can read the bank, learners never see it: they only see items through a **published deck version** of their cohort (`/cohorts/{cohort}/decks`).

The rules below are enforced by `App\Support\Items\ItemContentValidator` (authoring), `App\Actions\Items\*` and `App\Actions\Decks\*`. The editor (`App\Livewire\Items\ItemEditor`) and the deck builder (`App\Livewire\Decks\DeckBuilder`) only collect input and show the errors; tests in `tests/Feature/Items` cover each rule.

## Item types

| Type | Prompt | Answer key | Limits |
|---|---|---|---|
| Multiple choice | the question | exactly one of the listed choices is marked correct | 2–6 choices, each 1–300 characters; no two choices may be equal after normalization (below) |
| Cloze | text with gaps written as `{{answer}}` | the gaps themselves; alternatives separated by `\|`: `{{ETag\|entity tag}}` | 1–5 gaps, 1–5 alternatives per gap, each ≤ 200 characters; no unmatched or nested braces; no choices or separate answer list |
| Short answer | the question | a list of accepted answers | 1–10 answers, each ≤ 200 characters, each must contain a letter or digit, no two equal after normalization |

Every prompt is 1–2,000 characters after trimming. Text is stored in Unicode NFC with LF line endings. The type of an item never changes after it is created; write a new item instead.

## Accepted-answer rules

Answers are compared in a **normal form** (`App\Support\Items\AnswerNormalizer`, rules version 2):

1. Full Unicode case folding — `Straße` → `strasse`.
2. Unicode compatibility decomposition (NFKD), then accents and other combining marks are removed — `nó` → `no`, `ﬁ` → `fi`.
3. Invisible format characters (soft hyphen, zero-width space) are removed.
4. Latin letters without a decomposition are spelled with base letters — `ø` → `o`, `ł` → `l`, `æ` → `ae`, `œ` → `oe`.
5. Every run of punctuation becomes one space — `no-store` → `no store` — and whitespace is collapsed and trimmed.

So `No-Store`, `no store` and `  nó  store. ` are the same answer. Consequences for authors:

- Listing two accepted answers that only differ in case, accents or punctuation (or `ß`/`ss`, `ø`/`o`) is refused ("This answer is the same as answer 1…") — one is enough.
- The same applies to multiple-choice options and to the alternatives inside one cloze gap: `{{no-store|no store}}` is refused because both alternatives normalize to `no store`.
- An answer made only of punctuation or symbols (`?!`) says nothing after normalization and is refused.
- Spelling variants, abbreviations and word order are **not** normalized: list `colour` and `color`, or `HTTP` and `Hypertext Transfer Protocol`, as separate answers.

Grading uses the same function, so whatever the editor accepts as distinct is exactly what a learner's answer is matched against. The full grading rules, with worked examples, are in [Scheduling math](../learning-science/scheduling-math.md).

## Source passages

An item may cite a passage of the course's parsed material; AI-drafted items (later) must. In the editor, choose a section and paste the passage **copied from that section** — the editor finds it and stores code-point offsets plus a SHA-256 of the passage. The passage is normalized like stored material (NFC, LF, trimmed); if the words appear more than once, the first occurrence in the section is used, and an item saved with an unchanged passage keeps its stored offsets.

A passage must lie inside one section of a successfully parsed version of the same course, be at most 2,000 characters and not blank. Sections of other courses are refused with the same message as missing ones.

## Statuses and edits after publishing

| Status | Meaning |
|---|---|
| Draft | written or changed since it was last published |
| In review | an AI draft waiting for an instructor (session 4) |
| Published | this exact version is in at least one published deck version |
| Retired | withdrawn; cannot be edited or added to decks |

- Every real change increases the item's `version`; saving identical content changes nothing.
- Editing a **published** item moves it back to **draft**. Learners keep studying the published wording — deck versions store a snapshot — until the deck is published again. The deck builder marks such items "changed since the last publish".
- The editor sends the version it loaded. If someone else saved in the meantime, nothing is overwritten: the editor says so and offers to load the latest version.

## Decks

A deck belongs to one cohort and holds items of that cohort's course, in order (at most 200, each once). The builder edits the list in the browser; **Save list** stores it, and **Publish new version** saves pending changes first, then creates an immutable deck version with a snapshot of every item (prompt, choices, answer key, source span) and its content hash.

Publishing is refused when the deck is empty, when an item is retired, when an item's answer key is incomplete, or when its cited passage no longer matches its hash (`source_changed`); the builder marks each such item. Publishing exactly the content of the latest version creates nothing.

Learners and TAs see the latest published version of each deck of their cohort: prompts and choices only, cloze gaps shown as `_____`, never the answer keys, never drafts or unpublished decks.

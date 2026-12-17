# Queues, retries and logging

How background work is split across queues, how failed jobs are retried and shown, and what the logs contain. Configuration lives in `config/horizon.php`, `config/queue.php`, `config/logging.php` and the `queues` block of `config/studyloop.php`.

## Queues and Horizon supervisors

| Queue | Jobs | Supervisor | Processes (local / staging / production) | Supervisor timeout |
|---|---|---|---|---|
| `parsing` | `ParseMaterialVersion` (upload → normalized text and sections) | `supervisor-parsing` | 1 / 1 / 3 | 150 s |
| `ai` | `DraftItemsForSection` (one model call per run) | `supervisor-ai` | 1 / 1 / 2 | 270 s |
| `analytics` (+ `default`) | `RollupCohortAnalytics` (nightly item statistics, one job per cohort) | `supervisor-analytics` | 1 / 1 / 1 | 270 s |

Each queue has its own supervisor so a slow or unreachable model never delays parsing of a freshly uploaded file. The `ai` supervisor stays small on purpose: every call spends the organization's monthly token budget (`AI_MONTHLY_TOKEN_BUDGET`). Queue names come from `STUDYLOOP_QUEUE_PARSING`, `STUDYLOOP_QUEUE_AI` and `STUDYLOOP_QUEUE_ANALYTICS`; the jobs and Horizon read the same variables. Horizon's `waits` raise a long-wait notification after 120 s (`parsing`), 300 s (`ai`) and 600 s (`analytics`, `default`).

## Retry policy

Retries are declared on each job class; the supervisor values only apply to jobs that set none.

| Job | Tries | Backoff | Timeout | After the last attempt |
|---|---|---|---|---|
| `ParseMaterialVersion` | 3 | 10 s, 60 s | 120 s | the version is marked `failed` with `parser_error`; expected problems (bad encoding, no text, too many pages, …) fail at once with their own reason and are not retried |
| `DraftItemsForSection` | 3 | 10 s, 60 s | 240 s | the run fails as `model_unavailable` and instructors write items by hand; invalid model output, a changed section and an exhausted budget fail at once and are not retried |
| `RollupCohortAnalytics` | 3 | 60 s, 300 s | 240 s | the cohort keeps the previous night's statistics; the next nightly run rebuilds them (the cut-off is fixed at dispatch, so a retry computes the same rows) |

Timeouts are ordered so that a job is never run twice at the same time:

    job timeout  <  supervisor timeout  <  REDIS_QUEUE_RETRY_AFTER (300 s)

The drafting job's 240 s also has to exceed the slowest provider timeout (`AI_LOCAL_TIMEOUT_SECONDS`, 180 s by default). `tests/Feature/Ops/QueueTopologyTest.php` checks all of these relations, that every queue a job uses is served by exactly one supervisor, and that each environment configures every supervisor. Raising a provider timeout means raising the job timeout, the `ai` supervisor timeout and `REDIS_QUEUE_RETRY_AFTER` with it.

Both jobs are safe to run again: parsing only touches `pending` versions and drafting only stores drafts while its run is still active, inside the transaction that completes it.

## Job status in the app

**Materials → Background jobs** (`/courses/{course}/jobs`) lists the course's 25 newest material versions and 25 newest drafting runs. Org admins, the course's instructors and TAs can open it; learners cannot.

| Shown state | Material version | Drafting run |
|---|---|---|
| Waiting | `pending` ("Waiting or parsing": the version has no separate running state) | `queued` |
| Running | — | `running` |
| Done | `ready`, with the character count | `completed`, with valid and invalid draft counts |
| Failed | `failed`, with the reason label | `failed`, with the reason label |

Drafting rows also show the number of attempts. A job still waiting or running `STUDYLOOP_QUEUE_STALE_AFTER_MINUTES` (default 10) after it was queued is flagged "Taking longer than expected", and the page tells staff to ask an administrator to check the workers — the usual cause is a stopped Horizon or a supervisor without processes. The page refreshes every 5 seconds while anything is in progress and re-checks the viewer's role on each refresh. It shows names, states, reasons and times only, never material text or draft content.

Horizon's own dashboard (`/horizon`) shows the queues, failed job payloads and retries; it is open in the `local` environment only.

## Request IDs

`App\Http\Middleware\AssignRequestId` runs before every other middleware. It keeps an incoming `X-Request-Id` that matches `[A-Za-z0-9._:=-]{8,64}` (load balancers and proxies set one) and otherwise creates a lowercase ULID. The ID is

- returned in the `X-Request-Id` response header,
- added to the log context, so every log line of the request has `extra.request_id`,
- copied by Laravel into every job the request dispatches, so the job's log lines carry the same `request_id`.

While a job runs, its log lines also carry `extra.queue_job` with the job class, queue and attempt number.

## Structured logs and redaction

`LOG_CHANNEL=json` (staging and production) writes one JSON object per line to stderr: `message`, `context`, `level_name`, `channel`, `datetime` and `extra` (request ID, queue job). Stack traces are left out; the exception class, file and line are kept. Locally the default `stack` channel writes the same records as text to `storage/logs/laravel.log`.

Every channel defined in `config/logging.php` (`single`, `daily`, `stderr`, `json`, and `stack` through them) is tapped with `App\Support\Logging\RedactSensitiveData`, which adds `LogRedactor` to the channel:

- Values under credential keys (`password`, `token`, `secret`, `api_key`, `authorization`, `cookie`, `session`, CSRF tokens, `signature`, …) and content keys (`text`, `normalized_text`, `body`, `content`, `passage`, `quote`, `prompt`, `choices`, `answer(s)`, `accepted_answers`, `response`, `note(s)`, `payload`, `email`) become `[redacted]` at any depth. Keys are compared case-insensitively, ignoring `-` and `_`.
- E-mail addresses become `[email]` and `Bearer …` tokens `Bearer [redacted]`, in the message and in every other string.
- Exceptions are reduced to class, code, file, line and a masked message of at most 300 characters (with the same for the previous exception). Database errors lose their message entirely, because it quotes the query's bindings.
- Other objects are logged as their class name only.

Ids, counts, status values and reason codes pass through unchanged, so a log line still tells which record failed and why. Code should keep logging that way: ids and codes in the context, never course text, answers or reviewer notes. `tests/Unit/Logging/LogRedactorTest.php` and `tests/Feature/Ops/StructuredLoggingTest.php` cover the rules and the JSON output. Channels that only exist in the framework defaults (`slack`, `syslog`, `papertrail`, …) are not tapped; add the tap before using one.

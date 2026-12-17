<?php

declare(strict_types=1);

return [

    /*
    | How long an emailed cohort invitation link stays valid.
    */
    'invitation_ttl_days' => (int) env('STUDYLOOP_INVITATION_TTL_DAYS', 7),

    /*
    | Password for the synthetic demo accounts created by the seeder. When it
    | is empty the seeder generates a random one and prints it once.
    */
    'demo_password' => env('DEMO_PASSWORD'),

    /*
    | Release reported by /health: the version from the VERSION file and the
    | commit the image was built from (set by the deployment).
    */
    'version' => env('STUDYLOOP_VERSION') ?: (is_file(base_path('VERSION')) ? trim((string) file_get_contents(base_path('VERSION'))) : 'dev'),
    'release' => env('STUDYLOOP_RELEASE', ''),

    /*
    | Public demo (docs/operations/public-demo.md). When `public` is on, the
    | demo is reset to its seeded state every day at `reset_at` (UTC) and
    | deploy:check requires a strong DEMO_PASSWORD and the mock model.
    */
    'demo' => [
        'public' => (bool) env('STUDYLOOP_PUBLIC_DEMO', false),
        'reset_at' => env('STUDYLOOP_DEMO_RESET_AT', '04:00'),
    ],

    /*
    | Load balancers whose X-Forwarded-* headers are trusted: a comma-separated
    | list of addresses/CIDR ranges, or `*` when the platform gives no fixed
    | range (App Platform). Empty trusts nobody, which is right locally.
    */
    'trusted_proxies' => env('TRUSTED_PROXIES'),

    /*
    | Browser and abuse protection (docs/security/hardening.md).
    | `csp.mode` is `enforce` (default), `report-only` or `off`.
    | `csp.connect_src` lists extra origins the page may open connections
    | to, separated by spaces: the Reverb WebSocket origin when it is not
    | this site's own origin (locally `ws://localhost:8080`). Rate limits
    | are per signed-in user (per address for guests); 0 turns one off.
    */
    'security' => [
        'csp' => [
            'mode' => env('STUDYLOOP_CSP', 'enforce'),
            'connect_src' => env('STUDYLOOP_CSP_CONNECT_SRC', ''),
            'report_uri' => env('STUDYLOOP_CSP_REPORT_URI'),
        ],
        'rate_limits' => [
            'livewire_requests_per_minute' => (int) env('STUDYLOOP_LIMIT_LIVEWIRE_PER_MINUTE', 120),
            'draft_requests_per_minute' => (int) env('STUDYLOOP_LIMIT_DRAFT_REQUESTS_PER_MINUTE', 5),
            'explanations_per_minute' => (int) env('STUDYLOOP_LIMIT_EXPLANATIONS_PER_MINUTE', 10),
            'disputes_per_hour' => (int) env('STUDYLOOP_LIMIT_DISPUTES_PER_HOUR', 20),
        ],
    ],

    /*
    | Course material uploads. Files are stored content-addressed on the
    | given disk; parsing runs on the queue. Limits apply before anything is
    | stored (size, extension and detected MIME type) and again after
    | extraction (normalized text length, PDF page count). Changing
    | max_section_characters only affects versions parsed afterwards.
    */
    /*
    | Queue names. Horizon runs one supervisor per queue (config/horizon.php)
    | so a slow model call never holds up material parsing. Jobs older than
    | `stale_after_minutes` that are still waiting or running are flagged on
    | the course's job status page.
    */
    'queues' => [
        'parsing' => env('STUDYLOOP_QUEUE_PARSING', 'parsing'),
        'ai' => env('STUDYLOOP_QUEUE_AI', 'ai'),
        'analytics' => env('STUDYLOOP_QUEUE_ANALYTICS', 'analytics'),
        'stale_after_minutes' => (int) env('STUDYLOOP_QUEUE_STALE_AFTER_MINUTES', 10),
    ],

    /*
    | Spaced-repetition algorithm for cards a learner reviews for the first
    | time: `sm2` (default) or `fsrs` (FSRS-6, default parameters, desired
    | retention 0.9). Cards keep the algorithm they started with, so the flag
    | can be turned on and off without changing anyone's existing schedule.
    */
    'scheduler' => [
        'algorithm' => env('STUDYLOOP_SCHEDULER', 'sm2'),
    ],

    /*
    | Cohort analytics. Item statistics are rebuilt nightly at `rollup_at`
    | (UTC) on the analytics queue. Groups of fewer than `minimum_group`
    | learners are suppressed: no figure is derived from them or shown.
    */
    'analytics' => [
        'minimum_group' => max(2, (int) env('STUDYLOOP_ANALYTICS_MINIMUM_GROUP', 5)),
        'rollup_at' => env('STUDYLOOP_ANALYTICS_ROLLUP_AT', '02:30'),
    ],

    'materials' => [
        'disk' => env('STUDYLOOP_MATERIALS_DISK', 'local'),
        'max_upload_kb' => (int) env('STUDYLOOP_MATERIALS_MAX_UPLOAD_KB', 10240),
        'max_text_characters' => (int) env('STUDYLOOP_MATERIALS_MAX_TEXT_CHARACTERS', 500000),
        'max_pdf_pages' => (int) env('STUDYLOOP_MATERIALS_MAX_PDF_PAGES', 300),
        // Longer sections are split at paragraph breaks so each one stays a
        // reasonable unit for item writing and AI drafting.
        'max_section_characters' => (int) env('STUDYLOOP_MATERIALS_MAX_SECTION_CHARACTERS', 6000),
    ],

    /*
    | AI item drafting. The model only ever sees one section of course
    | material; drafts are validated and wait for an instructor decision.
    | `provider` is `mock` (deterministic drafts, no network), `hosted`
    | (a cloud provider) or `local` (a model server on your own machine,
    | Ollama by default). `hosted` and `local` name a Laravel AI SDK
    | provider (see config/ai.php for its key and URL), a model and a
    | request timeout. The prompt version names a file in resources/prompts.
    */
    'ai' => [
        'provider' => env('AI_PROVIDER', 'mock'),
        'providers' => [
            'hosted' => [
                'sdk_provider' => env('AI_HOSTED_PROVIDER', 'openai'),
                'model' => env('AI_HOSTED_MODEL'),
                'timeout_seconds' => (int) env('AI_TIMEOUT_SECONDS', 60),
            ],
            'local' => [
                'sdk_provider' => env('AI_LOCAL_PROVIDER', 'ollama'),
                'model' => env('AI_LOCAL_MODEL'),
                'timeout_seconds' => (int) env('AI_LOCAL_TIMEOUT_SECONDS', 180),
            ],
        ],
        // Tokens (input + output) each organization may spend per calendar
        // month (UTC). Drafting stops once the month's recorded usage
        // reaches it; 0 turns drafting off. Manual authoring is never
        // limited.
        'monthly_token_budget' => (int) env('AI_MONTHLY_TOKEN_BUDGET', 200000),
        'item_draft_prompt' => 'item-drafts.v1',
        'max_drafts_per_request' => 10,
        // Prompts at least this similar (Jaccard over normalized words) to
        // an existing item or draft of the course are refused.
        'near_duplicate_threshold' => 0.8,

        // "Why?" explanations in review sessions: written from the item's
        // linked span only, cached per item version and prompt version.
        // A quote shorter than `min_quote_characters` (or the whole span,
        // when it is shorter) is refused. After an outage or an exhausted
        // budget a learner's request queues it again, at most once per
        // `explanation_retry_after_minutes`.
        'explanation_prompt' => 'item-explanations.v1',
        'max_explanation_characters' => 600,
        'min_quote_characters' => 12,
        'explanation_retry_after_minutes' => 10,
    ],

];

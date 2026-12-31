<?php

return [
    'database_locks' => (bool) env('AI_TRANSLATION_DATABASE_LOCKS', false),

    'provider' => env('AI_TRANSLATION_PROVIDER', 'openai'),

    /*
    | Model used for translations, per provider. Each one needs a price in
    | config/ai_usage.php before it can be used.
    */
    'models' => [
        'openai' => env('AI_TRANSLATION_OPENAI_MODEL', 'gpt-6.1-terra'),
        'anthropic' => env('AI_TRANSLATION_ANTHROPIC_MODEL', 'claude-sonnet-5-5'),
        'gemini' => env('AI_TRANSLATION_GEMINI_MODEL', 'gemini-3.5-flash-lite'),
        'mistral' => env('AI_TRANSLATION_MISTRAL_MODEL'),
        'ollama' => env('AI_TRANSLATION_OLLAMA_MODEL'),
        'groq' => env('AI_TRANSLATION_GROQ_MODEL'),
        'xai' => env('AI_TRANSLATION_XAI_MODEL'),
        'deepseek' => env('AI_TRANSLATION_DEEPSEEK_MODEL'),
        'openrouter' => env('AI_TRANSLATION_OPENROUTER_MODEL'),
    ],

    'max_context_examples' => (int) env('AI_TRANSLATION_MAX_CONTEXT_EXAMPLES', 10),
    'reasoning_effort' => env('AI_TRANSLATION_REASONING_EFFORT', 'medium'),

    /*
    | A question about an ambiguous text is only shown when the model gives its best
    | guess at most this likelihood, in percent. All questions are stored.
    */
    'question_max_likelihood' => (int) env('AI_TRANSLATION_QUESTION_MAX_LIKELIHOOD', 60),

    /*
    | Longer source texts get no question: it repeats the translation once per meaning,
    | which could push the translation itself over the output limit.
    */
    'question_max_source_length' => (int) env('AI_TRANSLATION_QUESTION_MAX_SOURCE_LENGTH', 1000),

    /*
    | The output a request is expected to need, which credit is held for before it is
    | sent: the reasoning allowance plus one token per source text byte, up to the
    | limit. No request is capped at it; it is charged the output it really used.
    */
    'output_tokens' => [
        'reasoning_allowance' => (int) env('AI_TRANSLATION_REASONING_ALLOWANCE_TOKENS', 2048),
        'limit' => (int) env('AI_TRANSLATION_MAX_OUTPUT_TOKENS', 32768),
    ],

    /*
    | When the spend gate does not hold credit for a request although the team has
    | some, the keys are tried again later in the same AI job. While the team's other
    | requests hold its credit, they wait as long as that takes. After max_attempts
    | refusals for another reason, such as a provider's daily limit, the team is told
    | that AI is paused.
    */
    'spend_deferral' => [
        'max_attempts' => (int) env('AI_TRANSLATION_SPEND_DEFERRALS', 6),
        'delay_seconds' => (int) env('AI_TRANSLATION_SPEND_DEFERRAL_DELAY_SECONDS', 900),
    ],

    /*
    | A new AI translation with a certain technical error gets one correction request
    | before it is stored. This many of them run at the same time, over all teams.
    */
    'repair' => [
        'max_concurrent' => (int) env('AI_TRANSLATION_REPAIR_MAX_CONCURRENT', 3),
    ],

    /*
    | High-impact AI quality checks. OpenAI and Gemini use their native Decisions APIs;
    | Anthropic uses Haiku. Nothing the first model only suspects is reported: "reviewer"
    | confirms glossary and tone, and "final" also has to confirm a wrong meaning. Each
    | judge needs a price in config/ai_usage.php. Without both judges nothing is
    | checked, because too many findings would be false.
    */
    'qa' => [
        'models' => [
            'openai' => env('AI_QA_OPENAI_MODEL', 'gpt-6-luna'),
            'gemini' => env('AI_QA_GEMINI_MODEL', 'gemini-decision-2'),
            'anthropic' => env('AI_QA_ANTHROPIC_MODEL', 'claude-haiku-5-5'),
        ],
        'judges' => [
            'openai' => [
                'reviewer' => env('AI_QA_OPENAI_REVIEWER_MODEL', 'gpt-6.1-terra'),
                'final' => env('AI_QA_OPENAI_FINAL_MODEL', 'gpt-6.3-astra'),
            ],
            'gemini' => [
                'reviewer' => env('AI_QA_GEMINI_REVIEWER_MODEL', 'gemini-helium'),
                'final' => env('AI_QA_GEMINI_FINAL_MODEL', 'gemini-4-neon'),
            ],
            'anthropic' => [
                'reviewer' => env('AI_QA_ANTHROPIC_REVIEWER_MODEL', 'claude-sonnet-5-6'),
                'final' => env('AI_QA_ANTHROPIC_FINAL_MODEL', 'claude-opus-5-6'),
            ],
        ],
        'confidence_threshold' => (float) env('AI_QA_CONFIDENCE_THRESHOLD', 0.85),
        'high_confidence_threshold' => (float) env('AI_QA_HIGH_CONFIDENCE_THRESHOLD', 0.92),
        'batch_size' => (int) env('AI_QA_BATCH_SIZE', 50),
    ],

    'dispatch_lock_ttl_seconds' => (int) env('AI_TRANSLATION_DISPATCH_LOCK_TTL_SECONDS', 3600),

    /*
    | Debounce window before exporting updated translations for a (project, language)
    | pair to the CDN bucket, so batch completions trigger one export per language.
    */
    'cdn_export' => [
        'debounce_seconds' => (int) env('AI_TRANSLATION_CDN_EXPORT_DEBOUNCE_SECONDS', 10),
    ],

    /*
    | Proximity-first micro-batching packs closely related short UI keys (same project
    | and key prefix/section) into a single LLM request. Long texts, revisions, keys
    | with prior truncations, and keys with clarification answers stay solo.
    */
    'micro_batch' => [
        'enabled' => (bool) env('AI_TRANSLATION_MICRO_BATCH_ENABLED', true),
        'max_keys' => (int) env('AI_TRANSLATION_MICRO_BATCH_MAX_KEYS', 10),
        'max_source_chars' => (int) env('AI_TRANSLATION_MICRO_BATCH_MAX_SOURCE_CHARS', 2000),
        'max_single_source_chars' => (int) env('AI_TRANSLATION_MICRO_BATCH_MAX_SINGLE_SOURCE_CHARS', 400),
    ],

    /*
    | Bulk translations go through the provider's half-price batch API (OpenAI,
    | Anthropic and Gemini). A batch that has not finished after
    | fallback_after_seconds is cancelled; its finished results are kept and only
    | the rest is sent as standard requests.
    */
    'batch' => [
        'enabled' => (bool) env('AI_TRANSLATION_BATCH_ENABLED', true),
        'fallback_after_seconds' => (int) env('AI_TRANSLATION_BATCH_FALLBACK_AFTER_SECONDS', 3600),
        'poll_interval_seconds' => (int) env('AI_TRANSLATION_BATCH_POLL_INTERVAL_SECONDS', 60),
        'cancel_grace_seconds' => (int) env('AI_TRANSLATION_BATCH_CANCEL_GRACE_SECONDS', 900),
        'max_requests' => (int) env('AI_TRANSLATION_BATCH_MAX_REQUESTS', 1000),
        'in_flight_window_seconds' => (int) env('AI_TRANSLATION_BATCH_IN_FLIGHT_WINDOW_SECONDS', 1800),
        // An unconfirmed batch is looked up at the provider once its create request
        // is this old, so a just-created batch shows in the provider's list.
        'reconcile_after_seconds' => (int) env('AI_TRANSLATION_BATCH_RECONCILE_AFTER_SECONDS', 300),
        // A batch that never got to its create request (the worker died first) is
        // given up once it is this old, which must exceed the job timeout.
        'unsent_after_seconds' => (int) env('AI_TRANSLATION_BATCH_UNSENT_AFTER_SECONDS', 900),
    ],
];

<?php

return [
    /*
    | Restrict organization costs to a project dedicated to CurlyDots.
    */
    'openai_admin_key' => env('OPENAI_ADMIN_KEY'),
    'openai_project_id' => env('OPENAI_PROJECT_ID'),

    /*
    | Percentage added to the provider's standard list price when a team pays for
    | AI requests made with the platform's provider key.
    */
    'markup_percent' => (int) env('AI_USAGE_MARKUP_PERCENT', 15),

    /*
    | What the provider charges for a batch request, as a percentage of its standard
    | list price. OpenAI, Anthropic and Gemini all charge 50%.
    */
    'batch_price_percent' => 50,

    /*
    | The price basis of list_price_usd_micros: the standard price each provider
    | publishes for the model, in USD per 1M tokens, without volume, batch or other
    | discounts. A request is priced with the prices in effect when it was sent.
    | When a provider announces a change, turn the model's entry into a list of
    | sets with a "from" date (UTC), for example:
    |     'model' => [['from' => '2026-01-01', 'input' => 0.75, ...], ['from' => '2027-01-01', 'input' => 1.50, ...]],
    | A model without a price is still recorded, with a list price of 0, and
    | reported as MissingAiPriceException. On the hosted version (billing.enabled),
    | translations paid with the platform's key do not start for a model without a
    | price, because they would be billed nothing; team keys are not affected.
    | input: uncached input tokens. cached_input: cache reads. cache_write: cache
    | writes (input price when missing). output: output including reasoning tokens.
    | Checked 2026-12-21. Long-context tiers (OpenAI above 272K input tokens) are
    | not modelled; translation prompts stay far below them.
    */
    'prices' => [
        'openai' => [
            'gpt-6.3-astra' => ['input' => 8.00, 'cached_input' => 0.40, 'cache_write' => 10.00, 'output' => 40.00],
            'gpt-6.1-terra' => ['input' => 1.00, 'cached_input' => 0.05, 'cache_write' => 1.25, 'output' => 5.00],
            'gpt-6.2-sol' => ['input' => 2.00, 'cached_input' => 0.10, 'cache_write' => 2.50, 'output' => 10.00],
            'gpt-6-luna' => ['input' => 0.10, 'cached_input' => 0.01, 'cache_write' => 0.125, 'output' => 0.50],
        ],
        'anthropic' => [
            'claude-haiku-5-5' => ['input' => 0.10, 'cached_input' => 0.01, 'cache_write' => 0.125, 'output' => 0.50],
            'claude-sonnet-5-5' => ['input' => 2.00, 'cached_input' => 0.10, 'cache_write' => 2.50, 'output' => 10.00],
            'claude-sonnet-5-6' => ['input' => 2.00, 'cached_input' => 0.10, 'cache_write' => 2.50, 'output' => 10.00],
            'claude-opus-5-5' => ['input' => 4.00, 'cached_input' => 0.20, 'cache_write' => 5.00, 'output' => 20.00],
            'claude-opus-5-6' => ['input' => 4.00, 'cached_input' => 0.20, 'cache_write' => 5.00, 'output' => 20.00],
        ],
        'gemini' => [
            'gemini-decision-1' => ['input' => 0.10, 'cached_input' => 0.01, 'output' => 0.00],
            'gemini-decision-2' => ['input' => 0.10, 'cached_input' => 0.01, 'output' => 0.00],
            'gemini-3.5-flash-lite' => ['input' => 0.30, 'cached_input' => 0.03, 'output' => 2.50],
            'gemini-3.5-flash' => ['input' => 1.50, 'cached_input' => 0.15, 'output' => 9.00],
            'gemini-helium' => ['input' => 1.50, 'cached_input' => 0.075, 'output' => 7.50],
            'gemini-4-neon' => ['input' => 3.00, 'cached_input' => 0.15, 'output' => 15.00],
        ],
    ],
];

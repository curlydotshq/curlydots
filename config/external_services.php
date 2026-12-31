<?php

return [
    'mode' => env('EXTERNAL_SERVICES_MODE', 'mock'),
    'ai_translation' => [
        'mock_prefix' => env('EXTERNAL_SERVICES_AI_TRANSLATION_MOCK_PREFIX', '[mock] '),
        'mock_batch_seconds' => (int) env('EXTERNAL_SERVICES_AI_TRANSLATION_MOCK_BATCH_SECONDS', 0),
    ],
    'social_login' => [
        'mock_emails' => [
            'google' => env('EXTERNAL_SERVICES_GOOGLE_MOCK_EMAIL', 'google.user@example.com'),
            'github' => env('EXTERNAL_SERVICES_GITHUB_MOCK_EMAIL', 'github.user@example.com'),
        ],
    ],
    'language_catalog' => [
        'output_path' => env('EXTERNAL_SERVICES_LANGUAGE_CATALOG_OUTPUT_PATH', app_path('Modules/Projects/Resources/languages/language-catalog.php')),
    ],
];

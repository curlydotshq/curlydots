<?php

use App\Modules\AiCredentials\Support\ErrorEventScrubber;

return [

    // Works with Sentry and GlitchTip. Empty turns reporting off.
    'dsn' => env('SENTRY_LARAVEL_DSN'),

    'release' => env('SENTRY_RELEASE'),

    'environment' => env('SENTRY_ENVIRONMENT'),

    // Provider keys and customer content must not leave the application, see SECURITY.md of the AiCredentials module.
    'before_send' => [ErrorEventScrubber::class, 'beforeSend'],
    'send_default_pii' => false,
    'max_request_body_size' => 'none',
    'max_breadcrumbs' => 0,

    'traces_sample_rate' => null,

];

<?php

namespace App\Modules\AiUsage\Exceptions;

use RuntimeException;

/**
 * Reported when the hosted version refuses to start AI work on the platform's key
 * because the model has no price in config/ai_usage.php and would be billed nothing.
 */
class UnpricedPlatformModelException extends RuntimeException
{
    public function __construct(public readonly string $provider, public readonly string $model)
    {
        parent::__construct("AI translations on the platform key are blocked: no price configured in ai_usage.prices for [{$provider}] model [{$model}].");
    }
}

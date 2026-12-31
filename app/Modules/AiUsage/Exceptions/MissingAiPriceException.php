<?php

namespace App\Modules\AiUsage\Exceptions;

use RuntimeException;

/**
 * Reported, not thrown: the request already happened, so its usage row is still
 * written, with a list price of 0 until the model gets a price in config/ai_usage.php.
 */
class MissingAiPriceException extends RuntimeException
{
    public function __construct(string $provider, string $model)
    {
        parent::__construct("No price configured in ai_usage.prices for [{$provider}] model [{$model}].");
    }
}

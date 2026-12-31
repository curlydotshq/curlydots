<?php

namespace App\Modules\AiUsage\Data;

use App\Modules\AiUsage\Enums\AiCredentialSource;
use Carbon\CarbonInterface;

/**
 * One provider request, or one batch item, about to be sent, with the usage
 * its hold is priced with: maxInputTokens is the UTF-8 byte length of the whole request body (a token
 * is at least one byte) and estimatedOutputTokens the output it is
 * expected to stay within, reasoning included, which nothing enforces. The key is unique per attempt and reused when the same job retries.
 */
final readonly class AiSpendRequest
{
    public function __construct(
        public int $teamId,
        public string $key,
        public AiCredentialSource $credentialSource,
        public string $provider,
        public string $model,
        public int $maxInputTokens,
        public int $estimatedOutputTokens,
        public CarbonInterface $expiresAt,
    ) {}
}

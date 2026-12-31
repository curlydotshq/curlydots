<?php

namespace App\Modules\AiUsage\Contracts;

/**
 * Recognises provider keys in text a provider controls, such as request, batch and
 * file IDs, before that text is stored or placed in a URL.
 */
interface AiSecretDetector
{
    public function containsSecret(string $text): bool;
}

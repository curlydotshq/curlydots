<?php

namespace App\Modules\Translations\Services\AiBatch;

use App\Modules\AiUsage\Data\AiTokenUsage;
use App\Modules\Translations\Data\AiTranslationQuestion;

/**
 * The provider's answer to one request of a batch. A result without a translated
 * value failed, but may still have used (and been charged for) tokens.
 */
final readonly class AiBatchItemResult
{
    public const TRUNCATED = 'output_truncated';

    /**
     * @param  array<int, array{translated_value: string, question: AiTranslationQuestion|null}>|null  $batchTranslations
     */
    public function __construct(
        public ?string $translatedValue,
        public AiTokenUsage $usage,
        public ?string $providerRequestId = null,
        public ?string $errorCode = null,
        public ?AiTranslationQuestion $question = null,
        public ?array $batchTranslations = null,
    ) {}

    /**
     * A response the provider cut off at the output cap ($truncated) is never used,
     * even when its text happens to parse: its translation may be incomplete.
     */
    public static function fromJson(?string $json, AiTokenUsage $usage, ?string $providerRequestId, bool $truncated = false): self
    {
        if ($truncated) {
            return new self(null, $usage, $providerRequestId, self::TRUNCATED);
        }

        $payload = json_decode((string) $json, true);

        if (is_array($payload) && is_string($payload['translated_value'] ?? null)) {
            return new self(trim($payload['translated_value']), $usage, $providerRequestId, question: AiTranslationQuestion::fromPayload($payload['question'] ?? null));
        }

        if (is_array($payload) && is_array($payload['translations'] ?? null)) {
            $parsed = [];

            foreach ($payload['translations'] as $entry) {
                if (! is_array($entry) || ! is_string($entry['id'] ?? null) || ! is_string($entry['translated_value'] ?? null)) {
                    continue;
                }

                $id = (int) trim($entry['id']);
                if ((string) $id !== trim($entry['id']) || array_key_exists($id, $parsed)) {
                    continue;
                }

                $parsed[$id] = [
                    'translated_value' => trim($entry['translated_value']),
                    'question' => AiTranslationQuestion::fromPayload($entry['question'] ?? null),
                ];
            }

            if ($parsed !== []) {
                return new self(null, $usage, $providerRequestId, batchTranslations: $parsed);
            }
        }

        return new self(null, $usage, $providerRequestId, 'malformed_response');
    }

    /**
     * The result of a request for one key: an answer for a group is unusable.
     */
    public function forSingleKey(): self
    {
        return $this->batchTranslations === null ? $this : $this->malformed();
    }

    /**
     * The result of a request for these keys: only their translations count, and an
     * answer without any of them is unusable.
     *
     * @param  list<int>  $translationKeyIds
     */
    public function forGroup(array $translationKeyIds): self
    {
        if ($this->batchTranslations === null) {
            return $this->translatedValue === null ? $this : $this->malformed();
        }

        $requested = array_intersect_key($this->batchTranslations, array_flip($translationKeyIds));

        return $requested === []
            ? $this->malformed()
            : new self(null, $this->usage, $this->providerRequestId, batchTranslations: $requested);
    }

    private function malformed(): self
    {
        return new self(null, $this->usage, $this->providerRequestId, 'malformed_response');
    }

    public static function failed(string $errorCode, ?string $providerRequestId = null): self
    {
        return new self(null, new AiTokenUsage, $providerRequestId, $errorCode);
    }
}

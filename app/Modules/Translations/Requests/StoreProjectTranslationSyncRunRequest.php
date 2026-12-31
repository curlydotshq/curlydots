<?php

namespace App\Modules\Translations\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreProjectTranslationSyncRunRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function idempotencyKey(): ?string
    {
        $idempotencyKey = $this->validated('idempotency_key');

        return is_string($idempotencyKey) ? $idempotencyKey : null;
    }

    public function sourceLanguage(): string
    {
        $sourceLanguage = $this->validated('source_language');

        return is_string($sourceLanguage) ? $sourceLanguage : '';
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'idempotency_key' => ['nullable', 'string', 'max:255'],
            'source_language' => ['required', 'string', 'max:191'],
            'keys' => ['required', 'array'],
            'keys.*.key' => ['required', 'string', 'max:255', 'distinct'],
            'keys.*.default_value' => ['required', 'string'],
            'keys.*.context' => ['sometimes', 'nullable', 'string'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $idempotencyKey = $this->header('Idempotency-Key');
        $this->merge([
            'idempotency_key' => is_string($idempotencyKey) && trim($idempotencyKey) !== ''
                ? trim($idempotencyKey)
                : null,
        ]);

        $keys = $this->input('keys');
        if (! is_array($keys)) {
            return;
        }

        $normalizedKeys = array_map(static function ($entry): array {
            if (! is_array($entry)) {
                return [];
            }

            $payload = $entry;

            if (isset($payload['key']) && is_string($payload['key'])) {
                $payload['key'] = trim($payload['key']);
            }

            if (array_key_exists('context', $payload) && is_string($payload['context'])) {
                $payload['context'] = trim($payload['context']);
            }

            return $payload;
        }, $keys);

        $this->merge([
            'keys' => array_values($normalizedKeys),
        ]);
    }
}

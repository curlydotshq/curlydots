<?php

namespace App\Modules\AiCredentials\Requests;

use App\Modules\AiCredentials\Enums\AiKeyProvider;
use App\Modules\AiCredentials\Middleware\ShieldProviderKey;
use App\Modules\AiCredentials\Support\SecretString;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\Validator;
use LogicException;

/**
 * The key itself is not part of this request's input: ShieldProviderKey moved it
 * into a SecretString before validation started. It is checked here without ever
 * being handed to the validator, whose data ends up in error bags and exceptions.
 */
class StoreTeamAiProviderKeyRequest extends FormRequest
{
    private const MIN_LENGTH = 20;

    private const MAX_LENGTH = 512;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<string|Enum>>
     */
    public function rules(): array
    {
        return [
            'provider' => ['required', 'string', Rule::enum(AiKeyProvider::class)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'provider.enum' => 'Choose OpenAI, Anthropic or Google Gemini.',
        ];
    }

    /**
     * @return list<Closure(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $problem = $this->apiKeyProblem();

                if ($problem !== null) {
                    $validator->errors()->add('api_key', $problem);
                }
            },
        ];
    }

    public function provider(): AiKeyProvider
    {
        return AiKeyProvider::from($this->string('provider')->toString());
    }

    /**
     * Hands over the submitted key and removes the last reference the request held.
     */
    public function takeApiKey(): SecretString
    {
        $key = $this->submittedKey() ?? throw new LogicException('The submitted key was not shielded from the request.');

        $this->attributes->remove(ShieldProviderKey::ATTRIBUTE);
        request()->attributes->remove(ShieldProviderKey::ATTRIBUTE);

        return $key;
    }

    /**
     * Printable ASCII without spaces only: the key becomes a request header.
     */
    private function apiKeyProblem(): ?string
    {
        $key = $this->submittedKey();

        if (config('ai_credentials.vault.enabled')) {
            return $key !== null && $key->length() <= 4096 && $key->matches('/\A[A-Za-z0-9_-]{40,100}\.[A-Za-z0-9_-]{512,1366}\.[A-Za-z0-9_-]{16}\.[A-Za-z0-9_-]{100,1600}\.[A-Za-z0-9_-]{22}\z/')
                ? null : 'Submit the key through the encrypted key form.';
        }

        return match (true) {
            $key === null => 'Paste the API key.',
            $key->length() < self::MIN_LENGTH => 'This does not look like a complete API key.',
            $key->length() > self::MAX_LENGTH => 'This does not look like an API key.',
            ! $key->matches('/\\A[\\x21-\\x7E]+\\z/') => 'The API key must not contain spaces or line breaks.',
            default => null,
        };
    }

    private function submittedKey(): ?SecretString
    {
        $key = $this->attributes->get(ShieldProviderKey::ATTRIBUTE);

        return $key instanceof SecretString ? $key : null;
    }
}

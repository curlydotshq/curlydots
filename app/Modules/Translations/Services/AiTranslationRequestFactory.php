<?php

namespace App\Modules\Translations\Services;

use App\Modules\AiCredentials\Services\ProviderTransport;
use App\Modules\AiUsage\Data\AiProviderCredentials;
use App\Modules\Translations\Data\AiTranslationQuestion;
use Prism\Prism\Enums\Provider;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Schema\ArraySchema;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Structured\PendingRequest;
use RuntimeException;

/**
 * Builds the one translation request that standard calls send through Prism and
 * batch gateways turn into their provider's batch line, so both modes send the same body.
 * The provider and key come from the credentials, and so does the model when the team
 * chose one for its own key; otherwise it comes from ai_translation.models.
 */
class AiTranslationRequestFactory
{
    public function model(AiProviderCredentials $credentials): string
    {
        if ($credentials->model !== null) {
            return $credentials->model;
        }

        $provider = $credentials->provider;
        $models = (array) config('ai_translation.models', []);
        $model = $models[$provider] ?? null;

        if (! is_string($model) || trim($model) === '') {
            throw new RuntimeException(sprintf(
                'No translation model configured for AI provider [%s]. Set AI_TRANSLATION_%s_MODEL.',
                $provider,
                strtoupper($provider),
            ));
        }

        return $model;
    }

    public function pendingRequest(string $prompt, AiProviderCredentials $credentials, ?ObjectSchema $schema = null, ?int $timeoutSeconds = null, ?string $reasoningEffort = null): PendingRequest
    {
        $provider = $this->prismProvider($credentials->provider);

        // Redirects would carry the key to a URL the provider chose. Prism replaces
        // client options on every call, so transport options set later for the same
        // request must keep allow_redirects false as well.
        $request = Prism::structured()
            ->withClientOptions(['allow_redirects' => false])
            ->using($provider, $this->model($credentials), $credentials->providerConfig())
            ->withSchema($schema ?? $this->schema())
            ->withPrompt($prompt);

        // No output cap: it would cut off models that reason a lot. Anthropic requires
        // a value; without one Prism sends 64,000.

        // Anthropic and Gemini models use their own default unless the caller asks for an effort.
        $request->withProviderOptions(match (true) {
            $provider === Provider::OpenAI => ['reasoning' => ['effort' => $reasoningEffort ?? (string) config('ai_translation.reasoning_effort', 'medium')]],
            $provider === Provider::Anthropic && $reasoningEffort !== null => ['effort' => $reasoningEffort],
            $provider === Provider::Gemini && $reasoningEffort !== null => ['thinkingLevel' => $reasoningEffort],
            default => [],
        });

        // Set last on purpose: Prism replaces all client options with each call, and a
        // team's key must never travel with anything but the transport's own options and
        // a timeout.
        return $request->withClientOptions([
            ...app(ProviderTransport::class)->clientOptionsFor($credentials),
            ...$timeoutSeconds === null ? [] : ['timeout' => $timeoutSeconds],
        ]);
    }

    /**
     * What credit is held for, not a cap: the model's reasoning plus a translation as
     * long as the source text (or the whole prompt for non-translation requests), up to
     * the configured limit. The request is charged what it really used.
     */
    public function estimatedOutputTokens(string $text): int
    {
        $allowance = (int) config('ai_translation.output_tokens.reasoning_allowance', 2048);
        $limit = (int) config('ai_translation.output_tokens.limit', 32768);

        return max(16, min($limit, $allowance + strlen($text)));
    }

    /**
     * An upper bound for the input tokens of a request with this prompt. Every token
     * of the providers' byte-level tokenizers covers at least one UTF-8 byte, so the
     * text the model reads bounds its tokens: the prompt, the schema twice (Prism's
     * Anthropic tool strategy sends it as the tool and in an instruction) and 1,024
     * tokens for framing such as Anthropic's tool-use system prompt. A response that
     * exceeds it is reported (AiInputBoundExceededException).
     */
    public function maxInputTokens(string $prompt, ?ObjectSchema $schema = null): int
    {
        return strlen($prompt) + 2 * strlen((string) json_encode(($schema ?? $this->schema())->toArray())) + 1024;
    }

    public function batchSchema(): ObjectSchema
    {
        return new ObjectSchema(
            name: 'batch_translation_output',
            description: 'Translations for each requested item, with an optional question per item.',
            properties: [
                new ArraySchema(
                    name: 'translations',
                    description: 'One entry per requested translation item.',
                    items: new ObjectSchema(
                        name: 'translation_item',
                        description: 'Translation and optional question for a single item.',
                        properties: [
                            new StringSchema('id', 'The exact numeric item id from the request'),
                            new StringSchema('translated_value', 'Translated text'),
                            AiTranslationQuestion::schema(),
                        ],
                        requiredFields: ['id', 'translated_value', 'question'],
                    ),
                ),
            ],
            requiredFields: ['translations'],
        );
    }

    private function schema(): ObjectSchema
    {
        return new ObjectSchema(
            name: 'translation_output',
            description: 'The translation and an optional question about the source text.',
            properties: [
                new StringSchema('translated_value', 'Translated text'),
                AiTranslationQuestion::schema(),
            ],
            requiredFields: ['translated_value', 'question'],
        );
    }

    private function prismProvider(string $provider): Provider
    {
        return match ($provider) {
            'openai' => Provider::OpenAI,
            'anthropic' => Provider::Anthropic,
            'mistral' => Provider::Mistral,
            'ollama' => Provider::Ollama,
            'groq' => Provider::Groq,
            'xai' => Provider::XAI,
            'gemini' => Provider::Gemini,
            'deepseek' => Provider::DeepSeek,
            'openrouter' => Provider::OpenRouter,
            default => throw new RuntimeException("Unsupported AI provider [{$provider}]."),
        };
    }
}

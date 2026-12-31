<?php

namespace App\Modules\AiCredentials\Services;

use App\Enums\ExternalServiceMode;
use App\Modules\AiCredentials\Enums\AiKeyProvider;
use App\Modules\AiCredentials\Support\SecretRedactor;
use App\Modules\AiUsage\Data\AiProviderCredentials;
use App\Modules\Translations\Exceptions\AiProviderRequestException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Asks a team's provider which models the team's key can use, and keeps those that
 * accept the requests AiTranslationRequestFactory builds: JSON schema output, room
 * for long translations and the batch API. Anthropic and Gemini describe this per
 * model. OpenAI lists IDs only, so its models are chosen by name: the general
 * reasoning models, because every OpenAI request sets a reasoning effort.
 */
class ProviderModelClient
{
    /** @var list<int> */
    private const RETRY_BACKOFF_MS = [500, 2000];

    /** What the private vault accepts as a model name; also keeps Gemini's URL path intact. */
    private const MODEL_ID = '/\A[\w-][\w.-]{0,127}\z/';

    /** Prism's max_tokens for Anthropic requests, which carry no cap of ours. */
    private const ANTHROPIC_MAX_TOKENS = 64000;

    private const OPENAI_REASONING_MODEL = '/\A(gpt-([5-9]|\d{2,})|o\d)/';

    private const SPECIALIZED_MODEL = '/(^|-)(audio|chat|codex|computer|image|instruct|live|pro|realtime|research|search|transcribe|tts)(-|$)/';

    public function __construct(
        private readonly ProviderTransport $transport,
        private readonly SecretRedactor $redactor,
    ) {}

    /**
     * @return list<array{id: string, label: string}> newest first where the provider says so
     *
     * @throws AiProviderRequestException
     */
    public function list(AiProviderCredentials $credentials): array
    {
        $provider = AiKeyProvider::from($credentials->provider);

        if (ExternalServiceMode::current()->usesMocks() && ! $credentials->usesVault) {
            return array_map(
                static fn (string $id): array => ['id' => $id, 'label' => $id],
                array_keys((array) config("ai_usage.prices.{$provider->value}")),
            );
        }

        $body = $this->request($provider, $credentials);

        $models = match ($provider) {
            AiKeyProvider::OpenAI => $this->openAiModels($body),
            AiKeyProvider::Anthropic => $this->anthropicModels($body),
            AiKeyProvider::Gemini => $this->geminiModels($body),
        };

        return array_values(array_filter($models, fn (array $model): bool => preg_match(self::MODEL_ID, $model['id']) === 1
            && ! $this->redactor->containsSecret($model['id'].' '.$model['label'])));
    }

    /**
     * @return array<mixed>
     */
    private function request(AiKeyProvider $provider, AiProviderCredentials $credentials): array
    {
        $config = $credentials->providerConfig();
        $http = Http::baseUrl((string) preg_replace('#/models$#', '', (string) $config['url']))
            ->unless($credentials->usesVault, fn (PendingRequest $http) => $http->withHeaders(match ($provider) {
                AiKeyProvider::OpenAI => ['Authorization' => 'Bearer '.$credentials->apiKey()],
                AiKeyProvider::Anthropic => ['x-api-key' => $credentials->apiKey(), 'anthropic-version' => (string) $config['version']],
                AiKeyProvider::Gemini => ['x-goog-api-key' => $credentials->apiKey()],
            }));

        try {
            $response = $this->transport->secure($http, $credentials)
                ->timeout(10)
                ->connectTimeout(5)
                ->acceptJson()
                ->retry(self::RETRY_BACKOFF_MS, when: static fn (Throwable $exception): bool => $exception instanceof ConnectionException
                    || ($exception instanceof RequestException && $exception->response->serverError()))
                ->get('models', match ($provider) {
                    AiKeyProvider::OpenAI => [],
                    AiKeyProvider::Anthropic => ['limit' => 1000],
                    AiKeyProvider::Gemini => ['pageSize' => 1000],
                });
        } catch (RequestException $exception) {
            throw new AiProviderRequestException('http_'.$exception->response->status(), "{$provider->label()} answered the model list request with HTTP {$exception->response->status()}.");
        } catch (ConnectionException) {
            throw new AiProviderRequestException('connection_failed', "{$provider->label()} could not be reached for its model list.");
        }

        $rows = $response->json($provider === AiKeyProvider::Gemini ? 'models' : 'data');

        if (! $response->ok() || ! is_array($rows)) {
            throw new AiProviderRequestException('malformed_model_list', "{$provider->label()} returned an unreadable model list.");
        }

        return array_filter($rows, is_array(...));
    }

    /**
     * @param  array<array<mixed>>  $rows
     * @return list<array{id: string, label: string}>
     */
    private function openAiModels(array $rows): array
    {
        return array_values(collect($rows)
            ->filter(fn (array $row): bool => preg_match(self::OPENAI_REASONING_MODEL, $this->text($row, 'id')) === 1
                && preg_match(self::SPECIALIZED_MODEL, $this->text($row, 'id')) !== 1)
            ->sortByDesc('created')
            ->map(fn (array $row): array => ['id' => $this->text($row, 'id'), 'label' => $this->text($row, 'id')])
            ->all());
    }

    /**
     * @param  array<array<mixed>>  $rows
     * @return list<array{id: string, label: string}>
     */
    private function anthropicModels(array $rows): array
    {
        return array_values(collect($rows)
            ->filter(fn (array $row): bool => data_get($row, 'capabilities.structured_outputs.supported') !== false
                && data_get($row, 'capabilities.batch.supported') !== false
                && $this->allowsOutput($row['max_tokens'] ?? null, self::ANTHROPIC_MAX_TOKENS))
            ->map(fn (array $row): array => $this->labelled($this->text($row, 'id'), $this->text($row, 'display_name')))
            ->all());
    }

    /**
     * @param  array<array<mixed>>  $rows
     * @return list<array{id: string, label: string}>
     */
    private function geminiModels(array $rows): array
    {
        return array_values(collect($rows)
            ->map(fn (array $row): array => [...$row, 'id' => Str::after($this->text($row, 'name'), 'models/')])
            ->filter(fn (array $row): bool => str_starts_with($row['id'], 'gemini-')
                && preg_match(self::SPECIALIZED_MODEL, $row['id']) !== 1
                && array_diff(['generateContent', 'batchGenerateContent'], (array) ($row['supportedGenerationMethods'] ?? [])) === []
                && $this->allowsOutput($row['outputTokenLimit'] ?? null, (int) config('ai_translation.output_tokens.limit', 32768)))
            ->map(fn (array $row): array => $this->labelled($row['id'], $this->text($row, 'displayName')))
            ->all());
    }

    private function allowsOutput(mixed $maximum, int $needed): bool
    {
        return ! is_int($maximum) || $maximum >= $needed;
    }

    /**
     * @return array{id: string, label: string}
     */
    private function labelled(string $id, string $name): array
    {
        return ['id' => $id, 'label' => $name === '' || $name === $id ? $id : Str::limit($name, 100)." ({$id})"];
    }

    /**
     * @param  array<mixed>  $row
     */
    private function text(array $row, string $field): string
    {
        return is_string($row[$field] ?? null) ? $row[$field] : '';
    }
}

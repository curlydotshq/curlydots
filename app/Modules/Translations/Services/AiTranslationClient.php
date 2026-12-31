<?php

namespace App\Modules\Translations\Services;

use App\Enums\ExternalServiceMode;
use App\Modules\AiUsage\Contracts\AiCredentialResolver;
use App\Modules\AiUsage\Contracts\AiSecretDetector;
use App\Modules\AiUsage\Data\AiProviderCredentials;
use App\Modules\AiUsage\Data\AiTokenUsage;
use App\Modules\AiUsage\Data\AiUsageContext;
use App\Modules\AiUsage\Enums\AiCredentialSource;
use App\Modules\AiUsage\Enums\AiProcessingMode;
use App\Modules\AiUsage\Enums\AiSpendReservation;
use App\Modules\AiUsage\Enums\AiUsageStatus;
use App\Modules\AiUsage\Exceptions\AiCredentialsUnavailableException;
use App\Modules\AiUsage\Exceptions\AiSpendAlreadySettledException;
use App\Modules\AiUsage\Exceptions\AiSpendNotAllowedException;
use App\Modules\AiUsage\Exceptions\AiSpendReservationRefusedException;
use App\Modules\AiUsage\Models\AiUsageRecord;
use App\Modules\AiUsage\Services\AiUsageRecorder;
use App\Modules\Billing\Enums\CreditHoldStatus;
use App\Modules\Billing\Models\CreditHold;
use App\Modules\Translations\Exceptions\AiInputBoundExceededException;
use App\Modules\Translations\Exceptions\AiOutputTruncatedException;
use App\Modules\Translations\Exceptions\AiProviderRequestException;
use App\Modules\Translations\Exceptions\RateLimitException;
use App\Modules\Translations\Models\AiTranslationOutput;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use JsonException;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Exceptions\PrismProviderOverloadedException;
use Prism\Prism\Exceptions\PrismRateLimitedException;
use Prism\Prism\Exceptions\PrismRequestTooLargeException;
use Prism\Prism\Schema\ObjectSchema;
use RuntimeException;
use Throwable;

/**
 * Sends one standard (synchronous) translation request and records it in the usage ledger.
 */
class AiTranslationClient
{
    private const HOLD_SECONDS = 3600;

    public function __construct(
        private AiTranslationRequestFactory $requests,
        private AiCredentialResolver $credentialResolver,
        private AiUsageRecorder $usageRecorder,
        private MockAiTranslator $mockTranslator,
        private AiTranslationPriceGuard $priceGuard,
        private AiSpendReservations $spendReservations,
        private AiProviderResponseCapture $responseCapture,
    ) {}

    /**
     * @return string JSON with translated_value and, when the model asked one, question
     */
    public function translate(string $prompt, AiUsageContext $context, ?string $sourceText = null): string
    {
        return $this->send(
            $prompt,
            $context,
            null,
            fn (): array => $this->mockTranslator->translate($prompt),
            static fn (array $payload): ?array => is_string($payload['translated_value'] ?? null)
                ? ['translated_value' => trim($payload['translated_value']), ...isset($payload['question']) ? ['question' => $payload['question']] : []]
                : null,
            sourceText: $sourceText,
        );
    }

    /**
     * Sends a micro-batched multi-key translation request and records it in the usage ledger.
     * When $perKeyOutputMeta is supplied, each matched item's output is persisted atomically
     * under its own solo spend_key inside the settlement transaction so mid-write crashes and
     * per-key QA repair deferrals recover cleanly without double-charging.
     *
     * @param  list<int>  $expectedIds
     * @param  array<int, array{spend_key: string, source_value_id: int|null, source_context_hash: string|null, target_version: int}>  $perKeyOutputMeta
     * @return string JSON with translations array of {id, translated_value, question}
     */
    public function translateBatch(string $prompt, AiUsageContext $context, string $combinedSourceText, array $expectedIds, array $perKeyOutputMeta = []): string
    {
        $allowed = array_flip($expectedIds);

        return $this->send(
            $prompt,
            $context,
            $this->requests->batchSchema(),
            fn (): array => $this->mockTranslator->translateBatch($prompt),
            static function (array $payload) use ($allowed): ?array {
                if (! is_array($payload['translations'] ?? null)) {
                    return null;
                }

                $entries = [];
                $seen = [];
                foreach ($payload['translations'] as $entry) {
                    if (! is_array($entry) || ! is_string($entry['id'] ?? null) || ! is_string($entry['translated_value'] ?? null)) {
                        continue;
                    }

                    $id = trim($entry['id']);
                    if ($id === '' || ! isset($allowed[$id]) || isset($seen[$id])) {
                        continue;
                    }

                    $seen[$id] = true;
                    $entries[] = [
                        'id' => $id,
                        'translated_value' => trim($entry['translated_value']),
                        ...isset($entry['question']) ? ['question' => $entry['question']] : [],
                    ];
                }

                return $entries === [] ? null : ['translations' => $entries];
            },
            sourceText: $combinedSourceText,
            perKeyOutputMeta: $perKeyOutputMeta,
        );
    }

    /**
     * Sends a request other than a translation, paid and recorded the same way.
     *
     * @param  Closure(): array<string, mixed>  $mockOutput
     * @param  (Closure(array<string, mixed>): (array<string, mixed>|null))|null  $readOutput  the part of the response to keep, or null when it is malformed
     * @param  string|null  $model  instead of the team's translation model
     * @return array<string, mixed>
     */
    public function structured(string $prompt, AiUsageContext $context, ObjectSchema $schema, Closure $mockOutput, int $timeoutSeconds, ?Closure $readOutput = null, ?string $model = null, ?string $reasoningEffort = null): array
    {
        $readOutput ??= static fn (array $payload): array => $payload;
        $output = $this->send(
            $prompt,
            $context,
            $schema,
            static fn (): array => [...$mockOutput(), 'usage' => new AiTokenUsage],
            $readOutput,
            $timeoutSeconds,
            model: $model,
            reasoningEffort: $reasoningEffort,
        );

        /** @var array<string, mixed> */
        return json_decode($output, true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * Records a request whose response was lost with its worker. Nobody knows whether the
     * provider ran it, so the team is not charged, and its hold ends. A request that was
     * paid already has its usage row, even if its output is gone.
     */
    public function recordLostRequest(AiUsageContext $context): void
    {
        if ($this->hasTeamReceipt((string) $context->spendKey)
            || CreditHold::query()->where('key', $context->spendKey)->where('status', CreditHoldStatus::Settled)->exists()) {
            return;
        }

        try {
            $credentials = $this->credentialResolver->forTeam((int) $context->teamId);
        } catch (AiCredentialsUnavailableException) {
            $this->spendReservations->release((string) $context->spendKey);

            return;
        }

        $this->record($context, $credentials, hrtime(true), AiUsageStatus::Failed, new AiTokenUsage, errorCode: 'response_lost');
    }

    /**
     * @param  Closure(): array<string, mixed>  $mock  the mock output, with its token usage under "usage"
     * @param  Closure(array<string, mixed>): (array<string, mixed>|null)  $readOutput  the part of the response to keep, or null when it is malformed
     * @param  array<int, array{spend_key: string, source_value_id: int|null, source_context_hash: string|null, target_version: int}>  $perKeyOutputMeta
     */
    private function send(string $prompt, AiUsageContext $context, ?ObjectSchema $schema, Closure $mock, Closure $readOutput, ?int $timeoutSeconds = null, ?string $sourceText = null, array $perKeyOutputMeta = [], ?string $model = null, ?string $reasoningEffort = null): string
    {
        if ($context->teamId === null) {
            throw new RuntimeException('AI translations need a team to resolve the provider key.');
        }

        $keepOutput = $context->spendKey !== null;
        $credentials = $this->credentialResolver->forTeam($context->teamId);
        $credentials = $model === null ? $credentials : $credentials->withModel($model);
        $this->authorizeSpending($context->teamId, $credentials);
        $this->priceGuard->ensurePriced($credentials, $context->teamId);
        $context = $context->withSpendKey($context->spendKey ?? 'standard:'.Str::uuid());

        match ($this->spendReservations->reserve((string) $context->spendKey, $context->teamId, $credentials, $prompt, self::HOLD_SECONDS, $schema, $sourceText)) {
            AiSpendReservation::Held => null,
            AiSpendReservation::AlreadySettled => throw new AiSpendAlreadySettledException((string) $context->spendKey),
            AiSpendReservation::Waiting => throw new AiSpendReservationRefusedException($context->teamId, (string) $context->spendKey, waiting: true),
            AiSpendReservation::Refused, AiSpendReservation::StandardOnly => throw new AiSpendReservationRefusedException($context->teamId, (string) $context->spendKey),
        };

        $startedAt = hrtime(true);

        if (ExternalServiceMode::current()->usesMocks() && ! $credentials->usesVault) {
            ['usage' => $usage] = $mocked = $mock();
            $mockPayload = array_diff_key($mocked, ['usage' => true]);
            $keptMock = $readOutput($mockPayload) ?? $mockPayload;
            $output = $this->encode($keptMock);
            $perKeyOutputs = $this->buildPerKeyOutputs($keptMock, $perKeyOutputMeta);
            $this->record($context, $credentials, $startedAt, AiUsageStatus::Succeeded, $usage, 'mock', keptOutput: $keepOutput && $perKeyOutputMeta === [] ? $output : null, perKeyOutputs: $perKeyOutputs);

            return $output;
        }

        try {
            $response = $this->responseCapture->during($credentials->provider, fn () => $this->requests->pendingRequest($prompt, $credentials, $schema, $timeoutSeconds, $reasoningEffort)->asStructured());
        } catch (PrismRateLimitedException $exception) {
            $this->record($context, $credentials, $startedAt, AiUsageStatus::Failed, new AiTokenUsage, errorCode: 'rate_limited', settle: false);
            $this->spendReservations->release((string) $context->spendKey);

            throw new RateLimitException(retryAfterSeconds: $exception->retryAfter);
        } catch (Throwable $exception) {
            // Prism throws on some cut-off responses before returning their usage; the
            // provider charged for them, and the same request would be cut off again.
            $captured = $this->responseCapture->captured();

            if ($captured !== null && $captured['truncated']) {
                $this->record($context, $credentials, $startedAt, AiUsageStatus::Failed, $captured['usage'], $captured['provider_request_id'], 'output_truncated');

                throw new AiOutputTruncatedException;
            }

            $status = $this->httpStatus($exception);
            $errorCode = match (true) {
                $status !== null => 'http_'.$status,
                $this->couldNotConnect($exception) => 'connection_failed',
                default => 'provider_error',
            };
            $this->record($context, $credentials, $startedAt, AiUsageStatus::Failed, $captured['usage'] ?? new AiTokenUsage, $captured['provider_request_id'] ?? null, $errorCode);

            // A 403 for a model the team did not choose may only mean the key cannot use that one.
            if ($status === 401 || ($status === 403 && $model === null)) {
                $this->credentialResolver->reportRejected($credentials);
            }

            if ($credentials->source === AiCredentialSource::Team) {
                throw new AiProviderRequestException($errorCode, "Standard translation request with a team key failed ({$errorCode}).");
            }

            throw $exception;
        }

        $usage = AiTokenUsage::fromPrism($response->usage);
        $payload = $response->structured ?? null;

        $maxInputTokens = $this->requests->maxInputTokens($prompt, $schema);

        if ($usage->inputTokens > $maxInputTokens) {
            report(new AiInputBoundExceededException($credentials->provider, $usage->inputTokens, $maxInputTokens));
        }

        if ($response->finishReason === FinishReason::Length) {
            $this->record($context, $credentials, $startedAt, AiUsageStatus::Failed, $usage, $response->meta->id, 'output_truncated');

            throw new AiOutputTruncatedException;
        }

        $kept = is_array($payload) ? $readOutput($payload) : null;

        if ($kept === null) {
            $this->record($context, $credentials, $startedAt, AiUsageStatus::Failed, $usage, $response->meta->id, 'malformed_response');

            throw new RuntimeException('AI translation response was malformed.');
        }

        $output = $this->encode($kept);
        $perKeyOutputs = $this->buildPerKeyOutputs($kept, $perKeyOutputMeta);
        $this->record($context, $credentials, $startedAt, AiUsageStatus::Succeeded, $usage, $response->meta->id, keptOutput: $keepOutput && $perKeyOutputMeta === [] ? $output : null, perKeyOutputs: $perKeyOutputs);

        return $output;
    }

    /**
     * The spending decision is taken here, for the very credentials the request is
     * sent with. A caller's earlier check may have seen other credentials: a team
     * that removed its own key in between now runs on the platform's key and has to
     * be allowed to spend like any other team.
     */
    private function authorizeSpending(int $teamId, AiProviderCredentials $credentials): void
    {
        if (! $this->spendReservations->mayStart($teamId, $credentials->source)) {
            throw new AiSpendNotAllowedException($teamId);
        }
    }

    /**
     * The usage row, the end of its hold and the paid output are written together,
     * the output into the row its caller bound to the spend key (bindOutput). After
     * a crash the caller either finds the hold still held at the job's original rate
     * and sends again, or finds the paid output and recovers it without sending, or,
     * once it has written and forgotten it (forgetOutput), gets AlreadySettled. The
     * team is never charged twice and never at another rate.
     *
     * @param  list<array{spend_key: string, source_value_id: int|null, source_context_hash: string|null, target_version: int, response: string}>  $perKeyOutputs
     */
    private function record(
        AiUsageContext $context,
        AiProviderCredentials $credentials,
        int|float $startedAt,
        AiUsageStatus $status,
        AiTokenUsage $usage,
        ?string $providerRequestId = null,
        ?string $errorCode = null,
        bool $settle = true,
        ?string $keptOutput = null,
        array $perKeyOutputs = [],
    ): void {
        $hadHold = false;

        DB::transaction(function () use ($context, $credentials, $startedAt, $status, $usage, $providerRequestId, $errorCode, $settle, $keptOutput, $perKeyOutputs, &$hadHold): void {
            $record = $this->usageRecorder->record(
                context: $context,
                provider: $credentials->provider,
                model: $this->requests->model($credentials),
                processingMode: AiProcessingMode::Standard,
                credentialSource: $credentials->source,
                status: $status,
                usage: $usage,
                providerRequestId: $providerRequestId,
                errorCode: $errorCode,
                durationMs: (int) ((hrtime(true) - $startedAt) / 1_000_000),
            );

            if ($settle && $context->spendKey !== null) {
                if ($credentials->source === AiCredentialSource::Platform && $context->teamId !== null && ! ExternalServiceMode::current()->usesMocks()) {
                    $hadHold = CreditHold::query()->where('key', $context->spendKey)->where('status', CreditHoldStatus::Held)->exists();
                }

                $this->spendReservations->finish($context->spendKey, $record);
            }

            if (($keptOutput !== null || $perKeyOutputs !== []) && $context->spendKey !== null && $credentials->source === AiCredentialSource::Team) {
                $record->forceFill(['team_translation_request_hash' => hash('sha256', $context->spendKey)])->save();
            }

            if ($context->projectId !== null && $record->project_id === null) {
                return;
            }

            $secretDetector = app(AiSecretDetector::class);

            // An output holding a known provider key is never stored; the write
            // discards it too, and a refused insert must not roll back the usage row.
            if ($keptOutput !== null && $context->spendKey !== null && ! $secretDetector->containsSecret($keptOutput)) {
                AiTranslationOutput::query()->where('spend_key', $context->spendKey)->update(['response' => $keptOutput]);
            }

            foreach ($perKeyOutputs as $perKey) {
                AiTranslationOutput::query()->updateOrCreate(['spend_key' => $perKey['spend_key']], [
                    'source_value_id' => $perKey['source_value_id'],
                    'source_context_hash' => $perKey['source_context_hash'],
                    'answered_question_id' => null,
                    'target_version' => $perKey['target_version'],
                    'response' => $secretDetector->containsSecret($perKey['response']) ? '' : $perKey['response'],
                ]);
            }
        });

        if ($hadHold && $context->teamId !== null) {
            $this->spendReservations->resumeDeferredForTeams([$context->teamId], onlyWhenNoHoldsRemain: true);
        }
    }

    /**
     * @param  array<string, mixed>  $kept
     * @param  array<int, array{spend_key: string, source_value_id: int|null, source_context_hash: string|null, target_version: int}>  $perKeyOutputMeta
     * @return list<array{spend_key: string, source_value_id: int|null, source_context_hash: string|null, target_version: int, response: string}>
     */
    private function buildPerKeyOutputs(array $kept, array $perKeyOutputMeta): array
    {
        if ($perKeyOutputMeta === [] || ! is_array($kept['translations'] ?? null)) {
            return [];
        }

        $outputs = [];
        foreach ($kept['translations'] as $entry) {
            if (! is_array($entry) || ! is_string($entry['id'] ?? null) || ! is_string($entry['translated_value'] ?? null)) {
                continue;
            }

            $meta = $perKeyOutputMeta[(int) $entry['id']] ?? null;
            if ($meta === null) {
                continue;
            }

            $outputs[] = [
                'spend_key' => $meta['spend_key'],
                'source_value_id' => $meta['source_value_id'],
                'source_context_hash' => $meta['source_context_hash'],
                'target_version' => $meta['target_version'],
                'response' => $this->encode([
                    'group' => true,
                    'translated_value' => $entry['translated_value'],
                    ...isset($entry['question']) ? ['question' => $entry['question']] : [],
                ]),
            ];
        }

        return $outputs;
    }

    /**
     * Keeps the paid output of the request under $spendKey once it is recorded, tied
     * to what its prompt was built from. Requests nobody bound keep nothing.
     * Team keys have no settled credit hold, so their usage row is the receipt
     * after the output is discarded, even if the team later switches credentials.
     */
    public function bindOutput(string $spendKey, ?int $sourceValueId, ?string $sourceContextHash, int $targetVersion, ?int $answeredQuestionId = null): void
    {
        if ($this->hasTeamReceipt($spendKey) || AiTranslationOutput::query()->where('spend_key', $spendKey)->where('response', '')->exists()) {
            throw new AiSpendAlreadySettledException($spendKey);
        }

        AiTranslationOutput::query()->updateOrCreate(['spend_key' => $spendKey], [
            'source_value_id' => $sourceValueId,
            'source_context_hash' => $sourceContextHash,
            'answered_question_id' => $answeredQuestionId,
            'target_version' => $targetVersion,
            'response' => null,
        ]);
    }

    private function hasTeamReceipt(string $spendKey): bool
    {
        return AiUsageRecord::query()->where('team_translation_request_hash', hash('sha256', $spendKey))->exists();
    }

    /**
     * Whether the logical request was already paid for, alone or as part of a group,
     * so it must not become part of another group.
     */
    public function wasPaid(string $spendKey): bool
    {
        return AiTranslationOutput::query()->where('spend_key', $spendKey)->whereNotNull('response')->exists()
            || CreditHold::query()->where('key', $spendKey)->where('status', CreditHoldStatus::Settled)->exists()
            || $this->hasTeamReceipt($spendKey);
    }

    /**
     * The paid output kept under $spendKey, if any.
     */
    public function keptOutput(string $spendKey): ?AiTranslationOutput
    {
        return AiTranslationOutput::query()->where('spend_key', $spendKey)->whereNotNull('response')->where('response', '!=', '')->first();
    }

    /**
     * Ends keeping a logical request's paid output once the caller has written it. A
     * key paid as part of a group has no settled hold or usage row of its own, so its
     * emptied row stays as the receipt until it is pruned.
     */
    public function forgetOutput(string $spendKey): void
    {
        $output = AiTranslationOutput::query()->where('spend_key', $spendKey);

        if ((clone $output)->where('response', 'like', AiTranslationOutput::GROUP_RESPONSE)->update(['response' => '']) === 0) {
            $output->where(fn ($query) => $query->whereNull('response')->orWhere('response', '!=', ''))->delete();
        }
    }

    /**
     * The status the provider refused a request with. Prism reports some without the response.
     */
    public function httpStatus(Throwable $exception): ?int
    {
        if ($exception instanceof AiProviderRequestException && preg_match('/^http_(\d{3})$/', $exception->errorCode, $matches) === 1) {
            return (int) $matches[1];
        }

        for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof PrismProviderOverloadedException) {
                return 503;
            }

            if ($current instanceof PrismRequestTooLargeException) {
                return 413;
            }

            if ($current instanceof RequestException) {
                return $current->response->status();
            }
        }

        return null;
    }

    /**
     * Whether the request was never sent: its host was not found (cURL error 6) or did not
     * accept a connection (7). After any other connection error it may have arrived.
     */
    public function couldNotConnect(Throwable $exception): bool
    {
        return $exception instanceof AiProviderRequestException
            ? $exception->errorCode === 'connection_failed'
            : $exception instanceof ConnectionException && preg_match('/^cURL error [67]:/', $exception->getMessage()) === 1;
    }

    /**
     * @param  array<string, mixed>  $output
     */
    private function encode(array $output): string
    {
        try {
            return json_encode($output, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('AI translation response could not be encoded.', 0, $exception);
        }
    }
}

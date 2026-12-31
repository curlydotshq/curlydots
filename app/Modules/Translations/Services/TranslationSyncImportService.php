<?php

namespace App\Modules\Translations\Services;

use App\Models\Project;
use App\Modules\Billing\Services\TeamBilling;
use App\Modules\Projects\Services\LanguageTokenService;
use App\Modules\Projects\Services\ProjectSettingsService;
use App\Modules\Translations\Enums\TranslationSyncRunStatus;
use App\Modules\Translations\Jobs\BatchTranslateTranslationKeysJob;
use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Models\TranslationSyncRun;
use App\Modules\Translations\Repositories\TranslationValueRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class TranslationSyncImportService
{
    public function __construct(
        private ProjectSettingsService $projectSettingsService,
        private LanguageTokenService $languageTokenService,
        private TranslationValueRepository $translationValueRepository,
        private TranslationSyncRunService $translationSyncRunService,
        private TeamBilling $billing,
    ) {}

    /**
     * @param  list<array{key: string, default_value: string, context?: ?string}>  $keys
     */
    public function startCliRun(
        Project $project,
        string $sourceLanguage,
        array $keys,
        ?string $idempotencyKey = null,
    ): TranslationSyncRun {
        $settings = $this->projectSettingsService->getForProject($project);
        $defaultLanguage = $this->languageTokenService->bcp47Tag($settings->default_language);

        if ($sourceLanguage !== $defaultLanguage) {
            throw ValidationException::withMessages([
                'source_language' => "The source language must match the project default language ({$defaultLanguage}).",
            ]);
        }

        $targetLanguages = array_values(array_filter(
            $settings->translated_languages,
            static fn (string $language): bool => $language !== $settings->default_language,
        ));

        $run = $this->translationSyncRunService->findOrCreateCliRun(
            $project,
            count($keys),
            $idempotencyKey,
            $this->requestHash($sourceLanguage, $keys),
        );

        if (! $run->wasRecentlyCreated) {
            return $run->refresh();
        }

        try {
            $keyNames = array_map(
                static fn (array $payload): string => $payload['key'],
                $keys,
            );

            /** @var array{changed_key_ids: list<int>, target_languages: list<string>} $importResult */
            $importResult = $this->billing->withSourceKeyCapacity(
                $project,
                $keyNames,
                fn (): array => DB::transaction(function () use ($project, $keys, $keyNames, $run, $targetLanguages, $settings): array {

                $translationKeys = TranslationKey::query()
                    ->where('project_id', $project->id)
                    ->whereIn('key', $keyNames)
                    ->get()
                    ->keyBy('key');

                $orderedTranslationKeys = [];
                foreach ($keys as $payload) {
                    $translationKey = $translationKeys->get($payload['key']);

                    if ($translationKey === null) {
                        $translationKey = TranslationKey::query()->create([
                            'project_id' => $project->id,
                            'key' => $payload['key'],
                            'context' => array_key_exists('context', $payload) ? $payload['context'] : null,
                        ]);
                        $translationKeys->put($payload['key'], $translationKey);
                    } elseif (array_key_exists('context', $payload) && $translationKey->context !== $payload['context']) {
                        $translationKey->context = $payload['context'];
                        $translationKey->save();
                    }

                    $orderedTranslationKeys[] = $translationKey;
                }

                $latestDefaultValues = $this->translationValueRepository->getLatestValuesForKeysByLanguage(
                    array_map(
                        static fn (TranslationKey $translationKey): int => (int) $translationKey->id,
                        $orderedTranslationKeys,
                    ),
                    $settings->default_language,
                );

                $changedKeyIds = [];
                foreach ($keys as $index => $payload) {
                    $translationKey = $orderedTranslationKeys[$index];
                    $latestDefaultValue = $latestDefaultValues->get($translationKey->id);
                    $currentValue = $latestDefaultValue?->translation_value;

                    if ($currentValue !== null && (string) $currentValue === $payload['default_value']) {
                        continue;
                    }

                    $this->translationValueRepository->createNextVersions(
                        $translationKey,
                        [[
                            'language_code' => $settings->default_language,
                            'expected_version' => $latestDefaultValue->version ?? 0,
                            'value' => $payload['default_value'],
                        ]],
                        false,
                    );

                    $changedKeyIds[] = (int) $translationKey->id;
                }

                $changedKeyIds = array_values(array_unique($changedKeyIds));
                $queuedBatchesCount = $changedKeyIds === [] ? 0 : count($targetLanguages);
                $this->translationSyncRunService->updateQueuedWork($run, count($changedKeyIds), $queuedBatchesCount);

                return [
                    'changed_key_ids' => $changedKeyIds,
                    'target_languages' => $targetLanguages,
                ];
            }));

            if ($importResult['changed_key_ids'] !== [] && $importResult['target_languages'] !== []) {
                foreach ($importResult['target_languages'] as $targetLanguage) {
                    (new BatchTranslateTranslationKeysJob(
                        translationKeyIds: $importResult['changed_key_ids'],
                        targetLanguage: $targetLanguage,
                        defaultLanguage: $settings->default_language,
                        syncRunId: $run->id,
                    ))->dispatchTracked([$project->id]);
                }

                return $run->refresh();
            }

            return $this->translationSyncRunService->completeWithoutBatches($run);
        } catch (Throwable $exception) {
            $this->translationSyncRunService->markRunFailed(
                $run->id,
                $exception->getMessage(),
                TranslationSyncRunStatus::Processing,
            );

            throw $exception;
        }
    }

    /**
     * @param  list<array{key: string, default_value: string, context?: ?string}>  $keys
     */
    private function requestHash(string $sourceLanguage, array $keys): string
    {
        $canonicalKeys = array_map(static function (array $payload): array {
            $canonicalPayload = [
                'key' => $payload['key'],
                'default_value' => $payload['default_value'],
            ];

            if (array_key_exists('context', $payload)) {
                $canonicalPayload['context'] = $payload['context'];
            }

            return $canonicalPayload;
        }, $keys);

        usort(
            $canonicalKeys,
            static fn (array $left, array $right): int => strcmp($left['key'], $right['key']),
        );

        return hash('sha256', json_encode([
            'source_language' => $sourceLanguage,
            'keys' => $canonicalKeys,
        ], JSON_THROW_ON_ERROR));
    }
}

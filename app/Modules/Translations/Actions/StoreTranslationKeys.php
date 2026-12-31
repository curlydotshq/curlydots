<?php

namespace App\Modules\Translations\Actions;

use App\Models\Project;
use App\Modules\AiCredentials\Services\KeyDeployment;
use App\Modules\Billing\Services\TeamBilling;
use App\Modules\Projects\Services\ProjectSettingsService;
use App\Modules\Translations\Exceptions\SkippedTranslationJobDispatchException;
use App\Modules\Translations\Jobs\BatchTranslateTranslationKeysJob;
use App\Modules\Translations\Jobs\ExportProjectLanguageToCdnJob;
use App\Modules\Translations\Models\TranslationValue;
use App\Modules\Translations\Services\TranslationDispatchLockService;
use App\Modules\Translations\Services\TranslationKeyUploadService;
use Illuminate\Support\Facades\Bus;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

class StoreTranslationKeys
{
    public function __construct(
        private TranslationKeyUploadService $uploadService,
        private ProjectSettingsService $projectSettingsService,
        private TeamBilling $billing,
        private ?TranslationDispatchLockService $translationDispatchLockService = null,
    ) {}

    /**
     * Store translation keys and dispatch translation jobs.
     *
     * @param array{
     *   entries: list<array{
     *     translationKey: string,
     *     sourceValue: string,
     *     sourceLanguage: string,
     *     codeContext?: string|list<string|array{
     *       filePath?: string,
     *       lineNumber?: int,
     *       snippet?: string
     *     }>
     *   }>
     * } $payload
     * @return array{accepted: int, skipped: int, duplicates: int, dispatchable_key_ids: list<int>, first_source_key_ids: list<int>}
     */
    public function execute(Project $project, array $payload): array
    {
        $result = $this->billing->withSourceKeyCapacity(
            $project,
            array_column($payload['entries'], 'translationKey'),
            fn () => $this->uploadService->storeTranslationKeys($project, $payload),
        );

        if ($result['dispatchable_key_ids'] !== []) {
            try {
                $this->dispatchTranslationJobs(
                    $project,
                    $result['dispatchable_key_ids'],
                    $result['first_source_key_ids'],
                );
            } catch (UnprocessableEntityHttpException $exception) {
                report(new SkippedTranslationJobDispatchException($project->id, $exception));
            }
        }

        return $result;
    }

    /**
     * Dispatch translation jobs for all non-default languages.
     *
     * @param  list<int>  $dispatchableKeyIds
     * @param  list<int>  $firstSourceKeyIds
     */
    private function dispatchTranslationJobs(Project $project, array $dispatchableKeyIds, array $firstSourceKeyIds): void
    {
        $settings = $this->projectSettingsService->getForProject($project);
        $languages = $settings->translated_languages;
        $defaultLanguage = $settings->default_language;

        if ($dispatchableKeyIds === []) {
            return;
        }

        ExportProjectLanguageToCdnJob::schedule($project->id, $defaultLanguage);

        $jobs = [];
        foreach ($languages as $language) {
            if ($language === $defaultLanguage) {
                continue;
            }

            $eligibleKeyIds = $dispatchableKeyIds;
            if ($firstSourceKeyIds !== []) {
                // Imported targets already have wording. Fill only missing languages when their source first arrives.
                $existingTargetIds = TranslationValue::query()
                    ->where('language_code', $language)
                    ->whereIntegerInRaw('translation_key_id', $firstSourceKeyIds)
                    ->distinct()
                    ->pluck('translation_key_id')
                    ->all();
                $eligibleKeyIds = array_values(array_diff($eligibleKeyIds, $existingTargetIds));
            }

            $reservedKeyIds = $this->translationDispatchLockService?->reserveMany($eligibleKeyIds, $language) ?? $eligibleKeyIds;

            if ($reservedKeyIds === []) {
                continue;
            }

            $jobs[] = (new BatchTranslateTranslationKeysJob(
                translationKeyIds: $reservedKeyIds,
                targetLanguage: $language,
                defaultLanguage: $defaultLanguage,
            ))->captureTargetVersions();
        }

        if (! empty($jobs)) {
            Bus::batch($jobs)->onQueue(KeyDeployment::workerQueue())->dispatch();
        }
    }
}

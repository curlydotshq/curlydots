<?php

namespace App\Modules\Translations\Services\Qa;

use App\Models\Project;
use App\Models\User;
use App\Modules\Projects\Services\ProjectSettingsService;
use App\Modules\Translations\Data\TranslationQaIssue;
use App\Modules\Translations\Enums\TranslationQaSeverity;
use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Models\TranslationQaFinding;
use App\Modules\Translations\Models\TranslationValue;
use App\Modules\Translations\Repositories\TranslationValueRepository;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Keeps the stored findings in step with the current source and target texts. Every write
 * rechecks what it changed in its own transaction; checkOutdated() covers everything else.
 */
class TranslationQaService
{
    /** Enough to see what is wrong with one translation. */
    private const MAX_FINDINGS = 25;

    public const MAX_VALUE_LENGTH = 500;

    public function __construct(
        private TranslationQaChecker $checker,
        private TranslationValueRepository $values,
        private ProjectSettingsService $settings,
    ) {}

    /**
     * Checks the translations in the written languages, or all of them when the source
     * text is among these.
     *
     * @param  list<string>|null  $writtenLanguages  null checks all, for a change of the key itself
     */
    public function recheck(TranslationKey $translationKey, ?array $writtenLanguages = null): void
    {
        $values = $this->values->getLatestValuesForKey($translationKey);

        if ($values->count() < 2) {
            return;
        }

        try {
            $sourceLanguage = $this->settings->getDefaultLanguage($translationKey->project);
        } catch (UnprocessableEntityHttpException) {
            return;
        }

        $source = $values->get($sourceLanguage);

        if ($source === null) {
            return;
        }

        $all = $writtenLanguages === null || in_array($sourceLanguage, $writtenLanguages, true);
        $findings = TranslationQaFinding::query()->where('translation_key_id', $translationKey->id)->get()->groupBy('language_code');

        foreach ($values as $language => $target) {
            $isWritten = in_array($language, $writtenLanguages ?? [], true);

            if ($language !== $sourceLanguage && ($all || $isWritten)) {
                $this->sync($translationKey, $source, $target, $findings->get($language, new Collection), $isWritten);
            }
        }
    }

    /**
     * Checks up to $limit current translations that were never compared with the current
     * source text: catalogs from before these checks existed, texts written past the
     * application, and all of them after the source language changed.
     *
     * @return bool whether more may be left
     */
    public function checkOutdated(Project $project, int $limit): bool
    {
        try {
            $settings = $this->settings->getForProject($project);
        } catch (UnprocessableEntityHttpException) {
            return false;
        }

        $targetLanguages = array_values(array_diff($settings->translated_languages, [$settings->default_language]));

        return DB::transaction(function () use ($project, $settings, $targetLanguages, $limit): bool {
            // Findings of a replaced version are left behind when two writes overlap.
            TranslationQaFinding::query()->where('project_id', $project->id)
                ->whereHas('targetValue', static fn (Builder $target) => $target->whereExists(static fn ($newer) => $newer->from('translation_values as newer')
                    ->whereColumn('newer.translation_key_id', 'translation_values.translation_key_id')
                    ->whereColumn('newer.language_code', 'translation_values.language_code')
                    ->whereColumn('newer.version', '>', 'translation_values.version')))
                ->pluck('id')->chunk(500)->each(static fn ($ids) => TranslationQaFinding::query()->whereKey($ids)->delete());

            $sourceIds = TranslationValue::query()->from('translation_values as target')
                ->join('translation_keys as tk', 'tk.id', '=', 'target.translation_key_id')
                ->join('translation_values as source', static fn ($join) => $join->on('source.translation_key_id', '=', 'target.translation_key_id')
                    ->where('source.language_code', $settings->default_language))
                ->where('tk.project_id', $project->id)
                ->whereIn('target.language_code', $targetLanguages)
                ->where(static fn ($query) => $query->whereNull('target.qa_source_value_id')->orWhereColumn('target.qa_source_value_id', '!=', 'source.id'))
                ->tap(fn ($query) => array_map(static fn (string $table) => $query->whereNotExists(static fn ($newer) => $newer->from("translation_values as newer_{$table}")
                    ->whereColumn("newer_{$table}.translation_key_id", "{$table}.translation_key_id")
                    ->whereColumn("newer_{$table}.language_code", "{$table}.language_code")
                    ->whereColumn("newer_{$table}.version", '>', "{$table}.version")), ['target', 'source']))
                ->orderBy('target.id')->limit($limit)
                ->pluck('source.id as source_id', 'target.id as target_id');

            // A write to one of these translations waits for this lock and then checks its own text.
            $targets = TranslationValue::query()->whereKey($sourceIds->keys())->with('translationKey')->orderBy('id')->lockForUpdate()->get();
            $sources = TranslationValue::query()->whereKey($sourceIds->unique()->values())->get()->keyBy('id');
            $findings = TranslationQaFinding::query()->whereIn('translation_key_id', $targets->pluck('translation_key_id'))->get()
                ->groupBy(static fn (TranslationQaFinding $finding): string => "{$finding->translation_key_id}:{$finding->language_code}");

            foreach ($targets as $target) {
                $source = $sources->get($sourceIds[$target->id]);

                if ($source !== null) {
                    $this->sync($target->translationKey, $source, $target, $findings->get("{$target->translation_key_id}:{$target->language_code}", new Collection), false);
                }
            }

            return $sourceIds->count() === $limit;
        });
    }

    /**
     * What is worth one paid correction in a candidate for this key and language. Leaves
     * out a discrepancy a person dismissed before or an earlier correction could not
     * resolve: paying for it again would most likely buy nothing.
     *
     * @return list<TranslationQaIssue>
     */
    public function repairableIssues(TranslationKey $translationKey, string $language, string $source, string $candidate): array
    {
        $issues = array_values(array_filter($this->issues($translationKey, $source, $candidate), static fn (TranslationQaIssue $issue): bool => $issue->isAutoRepairable()));

        return $this->unsettledIssues($translationKey, $language, $issues);
    }

    /**
     * Leaves out what a person dismissed before or an earlier correction could not resolve.
     *
     * @param  list<TranslationQaIssue>  $issues
     * @return list<TranslationQaIssue>
     */
    public function unsettledIssues(TranslationKey $translationKey, string $language, array $issues): array
    {
        if ($issues === []) {
            return [];
        }

        $settled = TranslationQaFinding::query()
            ->where('translation_key_id', $translationKey->id)
            ->where('language_code', $language)
            ->where(static fn (Builder $finding) => $finding->whereNotNull('dismissed_at')->orWhereNotNull('repair_attempted_at'))
            ->pluck('fingerprint')->all();

        return array_values(array_filter($issues, static fn (TranslationQaIssue $issue): bool => ! in_array($issue->fingerprint(), $settled, true)));
    }

    /**
     * Notes that the team paid for a correction that did not resolve these.
     *
     * @param  list<TranslationQaIssue>  $issues
     * @param  TranslationValue|null  $target  only when they are still about this version
     */
    public function markRepairAttempted(TranslationKey $translationKey, string $language, array $issues, ?TranslationValue $target = null): void
    {
        TranslationQaFinding::query()
            ->where('translation_key_id', $translationKey->id)
            ->where('language_code', $language)
            ->when($target !== null, static fn (Builder $finding) => $finding->where('target_value_id', $target->id))
            ->whereIn('fingerprint', array_map(static fn (TranslationQaIssue $issue): string => $issue->fingerprint(), $issues))
            ->update(['repair_attempted_at' => now()]);
    }

    /**
     * @return list<TranslationQaIssue>
     */
    public function issues(TranslationKey $translationKey, string $source, string $target): array
    {
        return array_slice($this->checker->check($source, $target, $translationKey->key, (string) $translationKey->context), 0, self::MAX_FINDINGS);
    }

    /**
     * Unresolved findings by project and language.
     *
     * @param  list<int>  $projectIds
     * @return array<int, array<string, array{errors: int, warnings: int}>>
     */
    public function counts(array $projectIds): array
    {
        $counts = [];
        $rows = TranslationQaFinding::query()->unresolved()->whereIn('project_id', $projectIds)
            ->selectRaw('project_id, language_code, severity, COUNT(*) as findings_count')
            ->groupBy('project_id', 'language_code', 'severity')
            ->toBase()->get();

        foreach ($rows as $row) {
            $counts[(int) $row->project_id][$row->language_code] ??= ['errors' => 0, 'warnings' => 0];
            $counts[(int) $row->project_id][$row->language_code][$row->severity === TranslationQaSeverity::Error->value ? 'errors' : 'warnings'] = (int) $row->findings_count;
        }

        return $counts;
    }

    /**
     * Dismisses a finding for the versions the person looked at, or takes that back.
     */
    public function setDismissed(Project $project, string $findingId, User $user, int $sourceVersion, int $targetVersion, bool $isDismissed): TranslationKey
    {
        return DB::transaction(function () use ($project, $findingId, $user, $sourceVersion, $targetVersion, $isDismissed): TranslationKey {
            $finding = TranslationQaFinding::query()
                ->where('project_id', $project->id)
                ->where('public_id', $findingId)
                ->with(['sourceValue', 'targetValue', 'translationKey'])
                ->lockForUpdate()
                ->firstOrFail();

            if ((int) $finding->sourceValue->version !== $sourceVersion || (int) $finding->targetValue->version !== $targetVersion) {
                throw new ConflictHttpException('The texts changed meanwhile. Reload the page and check again.');
            }

            $finding->update([
                'dismissed_at' => $isDismissed ? now() : null,
                'dismissed_by_user_id' => $isDismissed ? $user->id : null,
                'dismissed_source_value_id' => $isDismissed ? $finding->source_value_id : null,
                'dismissed_target_value_id' => $isDismissed ? $finding->target_value_id : null,
            ]);

            return $finding->translationKey;
        });
    }

    /**
     * @param  Collection<int, TranslationQaFinding>  $findings  the stored ones of this translation
     * @param  bool  $isWritten  Whether the translation was just written. What the first check of an older one finds is not news.
     */
    private function sync(TranslationKey $translationKey, TranslationValue $source, TranslationValue $target, Collection $findings, bool $isWritten): void
    {
        $issues = $this->issues($translationKey, $source->translation_value, $target->translation_value);
        $known = $findings->keyBy('fingerprint');
        $versions = ['source_value_id' => $source->id, 'target_value_id' => $target->id];
        $current = [];

        foreach ($issues as $issue) {
            $fingerprint = $issue->fingerprint();
            $current[] = $fingerprint;
            $attributes = [
                ...$versions,
                'severity' => $issue->severity,
                'confidence' => $issue->confidence,
                'repairable' => $issue->repairable,
            ];
            $finding = $known->get($fingerprint);

            if ($finding !== null) {
                $finding->update($attributes);

                continue;
            }

            TranslationQaFinding::query()->createOrFirst([
                'translation_key_id' => $translationKey->id,
                'language_code' => $target->language_code,
                'fingerprint' => $fingerprint,
            ], [
                ...$attributes,
                'project_id' => $translationKey->project_id,
                'check_type' => $issue->check,
                'expected' => $issue->expected === null ? null : Str::limit($issue->expected, self::MAX_VALUE_LENGTH),
                'actual' => $issue->actual === null ? null : Str::limit($issue->actual, self::MAX_VALUE_LENGTH),
                'is_notifiable' => $isWritten || $target->qa_source_value_id !== null,
            ]);
        }

        $resolved = $findings
            ->reject(static fn (TranslationQaFinding $finding): bool => $finding->check_type->isAiCheck()
                && $finding->source_value_id === $source->id
                && $finding->target_value_id === $target->id)
            ->whereNotIn('fingerprint', $current)
            ->pluck('id');

        if ($resolved->isNotEmpty()) {
            TranslationQaFinding::query()->whereKey($resolved)->delete();
        }

        if ($target->qa_source_value_id !== $source->id) {
            // Not a change of the translation, so its timestamps stay.
            TranslationValue::query()->whereKey($target->id)->toBase()->update(['qa_source_value_id' => $source->id]);
        }
    }

    /**
     * Stores high-impact AI QA findings for a specific (source, target) pair without
     * disturbing deterministic findings. Any previous AI findings for the same key and
     * language that were not reported in this pass are removed.
     *
     * @param  list<TranslationQaIssue>  $issues
     * @param  bool  $isComplete  false when a judge did not answer: earlier findings then stay
     * @return bool false when one of the versions is no longer current, so nothing was stored
     */
    public function storeAiIssues(TranslationKey $translationKey, TranslationValue $source, TranslationValue $target, array $issues, bool $isComplete = true): bool
    {
        $issues = array_slice(
            array_values(array_filter($issues, static fn (TranslationQaIssue $issue): bool => $issue->check->isAiCheck())),
            0,
            self::MAX_FINDINGS,
        );

        return DB::transaction(function () use ($translationKey, $source, $target, $issues, $isComplete): bool {
            // Re-verify inside the transaction that both analyzed versions are still current
            // so a late AI response cannot recreate findings after an edit or retranslation.
            $latestSourceId = TranslationValue::query()
                ->where('translation_key_id', $translationKey->id)
                ->where('language_code', $source->language_code)
                ->orderByDesc('version')
                ->lockForUpdate()
                ->value('id');
            $latestTargetId = TranslationValue::query()
                ->where('translation_key_id', $translationKey->id)
                ->where('language_code', $target->language_code)
                ->orderByDesc('version')
                ->lockForUpdate()
                ->value('id');

            if ((int) $latestSourceId !== (int) $source->id || (int) $latestTargetId !== (int) $target->id) {
                return false;
            }

            $existing = TranslationQaFinding::query()
                ->where('translation_key_id', $translationKey->id)
                ->where('language_code', $target->language_code)
                ->get()
                ->filter(static fn (TranslationQaFinding $finding): bool => $finding->check_type->isAiCheck());

            $known = $existing->keyBy('fingerprint');
            $versions = ['source_value_id' => $source->id, 'target_value_id' => $target->id];
            $current = [];

            foreach ($issues as $issue) {
                $fingerprint = $issue->fingerprint();
                $current[] = $fingerprint;
                $attributes = [
                    ...$versions,
                    'severity' => $issue->severity,
                    'confidence' => $issue->confidence,
                    'repairable' => $issue->repairable,
                    'actual' => $issue->actual === null ? null : Str::limit($issue->actual, self::MAX_VALUE_LENGTH),
                ];
                $finding = $known->get($fingerprint);

                if ($finding !== null) {
                    $finding->update($attributes);

                    continue;
                }

                TranslationQaFinding::query()->createOrFirst([
                    'translation_key_id' => $translationKey->id,
                    'language_code' => $target->language_code,
                    'fingerprint' => $fingerprint,
                ], [
                    ...$attributes,
                    'project_id' => $translationKey->project_id,
                    'check_type' => $issue->check,
                    'expected' => $issue->expected === null ? null : Str::limit($issue->expected, self::MAX_VALUE_LENGTH),
                    'is_notifiable' => false,
                ]);
            }

            $resolved = $isComplete ? $existing->whereNotIn('fingerprint', $current)->pluck('id') : collect();

            if ($resolved->isNotEmpty()) {
                TranslationQaFinding::query()->whereKey($resolved)->delete();
            }

            return true;
        });
    }
}

<?php

namespace App\Modules\Dashboard\Services;

use App\Models\Project;
use App\Models\ProjectSetting;
use App\Models\User;
use App\Modules\Billing\Models\CreditTransaction;
use App\Modules\Dashboard\Data\DashboardChartData;
use App\Modules\Dashboard\Data\DashboardLanguageStatusData;
use App\Modules\Dashboard\Data\DashboardNeedsSetupCardData;
use App\Modules\Dashboard\Data\DashboardNeedsSetupData;
use App\Modules\Dashboard\Data\DashboardNeedsSetupProjectData;
use App\Modules\Dashboard\Data\DashboardProjectSeriesData;
use App\Modules\Dashboard\Data\DashboardProjectStatusData;
use App\Modules\Dashboard\Data\DashboardShowResponseData;
use App\Modules\Projects\Enums\ProjectSettingKey;
use App\Modules\Projects\Services\LanguageTokenService;
use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Models\TranslationValue;
use App\Modules\Translations\Services\ActiveTranslationTracker;
use App\Modules\Translations\Services\AiSpendReservations;
use App\Modules\Translations\Services\AiTranslationBlockNotice;
use App\Modules\Translations\Services\Qa\TranslationQaService;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class DashboardService
{
    private const CHART_DAYS = 14;

    /**
     * @var list<string>
     */
    private const ISSUE_ORDER = [
        'incomplete_settings',
        'missing_translation_rules',
        'missing_translation_context',
        'no_target_languages',
    ];

    public function __construct(
        private LanguageTokenService $tokens,
        private ActiveTranslationTracker $tracker,
        private AiTranslationBlockNotice $blockNotice,
        private TranslationQaService $qa,
        private AiSpendReservations $spendReservations,
    ) {}

    public function projectStatus(Project $project): DashboardProjectStatusData
    {
        return $this->projectStatuses(collect([$project]), [$project->id])[0];
    }

    public function build(User $user): DashboardShowResponseData
    {
        $projects = $user->accessibleProjects()
            ->with(['team:id,slug,name'])
            ->orderBy('projects.name')
            ->get();

        /** @var list<int> $projectIds */
        $projectIds = $projects->pluck('id')->all();

        [$days, $startDate] = $this->chartDays();

        $chartSeries = $this->buildChartSeries(
            $projects,
            $projectIds,
            $days,
            $startDate,
        );

        $statuses = $this->projectStatuses($projects, $projectIds);
        $needsSetup = $this->buildNeedsSetup($statuses);
        usort($statuses, static fn (DashboardProjectStatusData $a, DashboardProjectStatusData $b): int => $b->is_translating <=> $a->is_translating
            ?: $b->missing_translations <=> $a->missing_translations
            ?: $b->qa_errors <=> $a->qa_errors
            ?: ($b->needs_setup_issues !== []) <=> ($a->needs_setup_issues !== [])
            ?: strcasecmp($a->project_name, $b->project_name)
        );

        return new DashboardShowResponseData(
            chart: new DashboardChartData(
                days: $days,
                series: $chartSeries,
            ),
            needs_setup: $needsSetup,
            projects: $statuses,
        );
    }

    /**
     * @return array{0: list<string>, 1: Carbon}
     */
    private function chartDays(): array
    {
        $today = now()->startOfDay();
        $startDate = $today->copy()->subDays(self::CHART_DAYS - 1);

        $days = [];
        for ($offset = 0; $offset < self::CHART_DAYS; $offset++) {
            $days[] = $startDate->copy()->addDays($offset)->toDateString();
        }

        return [$days, $startDate];
    }

    /**
     * @param  Collection<int, Project>  $projects
     * @param  list<int>  $projectIds
     * @param  list<string>  $days
     * @return array<int, DashboardProjectSeriesData>
     */
    private function buildChartSeries(Collection $projects, array $projectIds, array $days, Carbon $startDate): array
    {
        if ($projectIds === []) {
            return [];
        }

        $valueRows = TranslationValue::query()
            ->join('translation_keys', 'translation_values.translation_key_id', '=', 'translation_keys.id')
            ->selectRaw('translation_keys.project_id as project_id, DATE(translation_values.created_at) as day, COUNT(*) as values_count')
            ->whereIn('translation_keys.project_id', $projectIds)
            ->where('translation_values.created_at', '>=', $startDate)
            ->groupBy('translation_keys.project_id')
            ->groupBy(DB::raw('DATE(translation_values.created_at)'))
            ->get();

        $countsByProject = [];
        foreach ($valueRows as $row) {
            /** @var object{project_id: int|string, day: string, values_count: int|string} $row */
            $projectId = (int) $row->project_id;
            $day = (string) $row->day;
            $countsByProject[$projectId][$day] = (int) $row->values_count;
        }

        $series = [];
        foreach ($projects as $project) {
            $values = [];
            foreach ($days as $day) {
                $values[] = $countsByProject[$project->id][$day] ?? 0;
            }

            $series[] = new DashboardProjectSeriesData(
                project_id: $project->public_id,
                project_name: $project->name,
                project_slug: $project->slug,
                team_slug: (string) $project->team->slug,
                values: $values,
            );
        }

        return $series;
    }

    /**
     * @param  Collection<int, Project>  $projects
     * @param  list<int>  $projectIds
     * @return list<DashboardProjectStatusData>
     */
    private function projectStatuses(Collection $projects, array $projectIds): array
    {
        $settingKeys = ProjectSettingKey::requiredValues();

        $settingsByProject = ProjectSetting::query()
            ->whereIn('project_id', $projectIds)
            ->whereIn('setting_key', $settingKeys)
            ->get()
            ->groupBy('project_id');

        $defaults = $targets = $issues = [];
        foreach ($projects as $project) {
            $id = $project->id;
            $settings = $settingsByProject->get($id, collect())->keyBy('setting_key');
            $default = $this->settingValue($settings, ProjectSettingKey::DefaultLanguage->value);
            $defaults[$id] = $default === '' ? '' : $this->tokens->normalizeTokenOrLanguage($default);
            $configured = $this->decodeLanguages($this->settingValue($settings, ProjectSettingKey::TranslatedLanguages->value));
            $targets[$id] = array_values(array_diff($configured, [$defaults[$id]]));
            $issues[$id] = $this->projectIssues($settings, $settingKeys, $targets[$id] !== []);
        }

        $counts = $this->coverageCounts($defaults);
        $active = $this->tracker->activeLanguages($targets);
        $teamIds = array_values($projects->pluck('team_id')->unique()->all());
        $blockedReasons = $this->blockNotice->reasons($teamIds);
        foreach ($teamIds as $teamId) {
            $blockedReasons[$teamId] = $this->spendReservations->pausedReason($teamId) ?? $blockedReasons[$teamId] ?? null;
        }
        $starting = $this->startingProjectIds($projects, $blockedReasons);
        $qaCounts = $this->qa->counts($projectIds);
        $statuses = [];
        foreach ($projects as $project) {
            $id = $project->id;
            $total = $counts[$id][$defaults[$id]] ?? 0;
            $languages = [];
            $missing = 0;
            foreach ($targets[$id] as $language) {
                $translated = $counts[$id][$language] ?? 0;
                $missing += $total - $translated;
                $languages[] = new DashboardLanguageStatusData(
                    language: $language,
                    translated_keys: $translated,
                    total_keys: $total,
                    missing_keys: $total - $translated,
                    is_translating: isset($active[$id][$language]),
                    qa_errors: $qaCounts[$id][$language]['errors'] ?? 0,
                    qa_warnings: $qaCounts[$id][$language]['warnings'] ?? 0,
                );
            }

            $statuses[] = new DashboardProjectStatusData(
                project_id: $project->public_id,
                project_name: $project->name,
                project_slug: $project->slug,
                team_slug: $project->team->slug,
                team_name: $project->team->name,
                default_language: $defaults[$id],
                translated_languages: $targets[$id],
                total_keys: $total,
                missing_translations: $missing,
                is_translating: isset($active[$id]),
                qa_errors: array_sum(array_map(static fn (DashboardLanguageStatusData $language): int => $language->qa_errors, $languages)),
                qa_warnings: array_sum(array_map(static fn (DashboardLanguageStatusData $language): int => $language->qa_warnings, $languages)),
                is_starting: $missing > 0 && ! isset($active[$id]) && ! in_array('incomplete_settings', $issues[$id], true) && in_array($id, $starting, true),
                needs_setup_issues: $issues[$id],
                languages: $languages,
                ai_translation_blocked_reason: $blockedReasons[$project->team_id],
            );
        }

        return $statuses;
    }

    /**
     * Projects that got new texts, or whose team got credit, within the last minute and
     * that nothing keeps from being translated: their translations are about to start.
     *
     * @param  Collection<int, Project>  $projects
     * @param  array<int, string|null>  $blockedReasons  By team ID.
     * @return list<int>
     */
    private function startingProjectIds(Collection $projects, array $blockedReasons): array
    {
        $since = now()->subMinute();
        $candidates = $projects->reject(static fn (Project $project): bool => isset($blockedReasons[$project->team_id]));
        $withNewKeys = TranslationKey::query()->whereIn('project_id', $candidates->pluck('id'))->where('created_at', '>=', $since)->distinct()->pluck('project_id');
        $withNewCredit = ! config('billing.enabled') ? collect() : CreditTransaction::query()->whereIn('team_id', $candidates->pluck('team_id')->unique())->where('created_at', '>=', $since)->where('amount_usd_micros', '>', 0)->distinct()->pluck('team_id');
        $candidates = $candidates->filter(static fn (Project $project): bool => $withNewKeys->contains($project->id) || $withNewCredit->contains($project->team_id));

        return array_values($candidates->map(static fn (Project $project): int => $project->id)->all());
    }

    /**
     * @param  array<int, string>  $defaults
     * @return array<int, array<string, int>>
     */
    private function coverageCounts(array $defaults): array
    {
        $byLanguage = [];
        foreach ($defaults as $id => $language) {
            if ($language !== '') {
                $byLanguage[$language][] = $id;
            }
        }
        if ($byLanguage === []) {
            return [];
        }

        $sourceKeys = DB::table('translation_keys as k')
            ->join('translation_values as source', 'source.translation_key_id', '=', 'k.id')
            ->where(function (Builder $query) use ($byLanguage): void {
                foreach ($byLanguage as $language => $ids) {
                    $query->orWhere(fn (Builder $group) => $group->whereIn('k.project_id', $ids)
                        ->where('source.language_code', $language));
                }
            })
            ->distinct()->select('k.project_id', 'k.id');

        $rows = DB::query()->fromSub($sourceKeys, 'keys_with_source')
            ->join('translation_values as v', 'v.translation_key_id', '=', 'keys_with_source.id')
            ->selectRaw('keys_with_source.project_id, v.language_code, COUNT(DISTINCT keys_with_source.id) as key_count')
            ->groupBy('keys_with_source.project_id', 'v.language_code')->get();

        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row->project_id][(string) $row->language_code] = (int) $row->key_count;
        }

        return $counts;
    }

    /** @param list<DashboardProjectStatusData> $projects */
    private function buildNeedsSetup(array $projects): DashboardNeedsSetupData
    {
        $cardCounts = array_fill_keys(self::ISSUE_ORDER, 0);
        $projectsWithIssues = [];

        foreach ($projects as $project) {
            $issues = $project->needs_setup_issues;
            if ($issues === []) {
                continue;
            }

            foreach ($issues as $issue) {
                $cardCounts[$issue]++;
            }

            $projectsWithIssues[] = new DashboardNeedsSetupProjectData(
                project_id: $project->project_id,
                project_name: $project->project_name,
                project_slug: $project->project_slug,
                team_slug: $project->team_slug,
                issues: $issues,
            );
        }

        $cards = [];
        foreach (self::ISSUE_ORDER as $issueKey) {
            $cards[] = new DashboardNeedsSetupCardData(
                key: $issueKey,
                count: (int) $cardCounts[$issueKey],
            );
        }

        return new DashboardNeedsSetupData(
            projects_total: count($projects),
            projects_needing_setup: count($projectsWithIssues),
            cards: $cards,
            projects: $projectsWithIssues,
        );
    }

    /**
     * @param  Collection<string, ProjectSetting>  $projectSettings
     * @param  list<string>  $expectedKeys
     * @return list<string>
     */
    private function projectIssues(Collection $projectSettings, array $expectedKeys, bool $hasTargets): array
    {
        $issues = [];

        foreach ($expectedKeys as $expectedKey) {
            if (! $projectSettings->has($expectedKey)) {
                $issues[] = 'incomplete_settings';
                break;
            }
        }

        $translationRules = $this->settingValue($projectSettings, ProjectSettingKey::TranslationRules->value);
        $translationContext = $this->settingValue($projectSettings, ProjectSettingKey::TranslationContext->value);
        if ($translationRules === '') {
            $issues[] = 'missing_translation_rules';
        }

        if ($translationContext === '') {
            $issues[] = 'missing_translation_context';
        }

        if (! $hasTargets) {
            $issues[] = 'no_target_languages';
        }

        return array_values(array_unique($issues));
    }

    /**
     * @param  Collection<string, ProjectSetting>  $projectSettings
     */
    private function settingValue(Collection $projectSettings, string $key): string
    {
        $setting = $projectSettings->get($key);

        if ($setting === null) {
            return '';
        }

        return trim((string) $setting->setting_value);
    }

    /**
     * @return list<string>
     */
    private function decodeLanguages(string $raw): array
    {
        if ($raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);

        if (! is_array($decoded)) {
            return [];
        }

        $languages = [];
        foreach ($decoded as $language) {
            if (is_string($language) && trim($language) !== '') {
                $languages[] = $this->tokens->normalizeTokenOrLanguage($language);
            }
        }

        return array_values(array_unique($languages));
    }
}

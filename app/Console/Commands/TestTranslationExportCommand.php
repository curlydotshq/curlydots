<?php

namespace App\Console\Commands;

use App\Models\Project;
use App\Models\Team;
use App\Modules\Projects\Services\ProjectSettingsService;
use App\Modules\Translations\Services\Exports\TranslationExportService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Throwable;

class TestTranslationExportCommand extends Command
{
    protected $signature = 'translations:test-export
        {team : Team slug}
        {project : Project slug}
        {--language= : Optional language token/tag to export only one language}';

    protected $description = 'Tests real translation export for a project using the production export pipeline.';

    public function handle(
        TranslationExportService $translationExportService,
        ProjectSettingsService $projectSettingsService,
    ): int {
        $teamSlug = (string) $this->argument('team');
        $projectSlug = (string) $this->argument('project');

        $team = Team::query()
            ->where('slug', $teamSlug)
            ->first();

        if ($team === null) {
            $this->error(sprintf('Team not found for slug "%s".', $teamSlug));

            return self::FAILURE;
        }

        $project = Project::query()
            ->where('team_id', $team->id)
            ->where('slug', $projectSlug)
            ->first();

        if ($project === null) {
            $this->error(sprintf('Project "%s" not found in team "%s".', $projectSlug, $teamSlug));

            return self::FAILURE;
        }

        $this->line(sprintf(
            'Testing export for team=%s project=%s (public_id=%s)',
            $team->slug,
            $project->slug,
            $project->public_id,
        ));

        $settings = $projectSettingsService->getForProject($project);
        $configuredLanguages = $projectSettingsService->getOrderedLanguages($project);

        $this->line(sprintf('cdn_output_format: %s', $settings->cdn_output_format));

        $trimmedTransformer = trim($settings->cdn_output_transformer);
        if ($trimmedTransformer === '') {
            $this->line('custom transformer: inactive (fallback to cdn_output_format)');
        } else {
            $this->line(sprintf(
                'custom transformer: active (length: %d chars)',
                mb_strlen($trimmedTransformer),
            ));
            $this->line('transformer output filenames are determined by getOutputFiles(...)');
        }

        $this->line(sprintf(
            'configured languages: %s',
            implode(', ', $configuredLanguages),
        ));

        $languageOption = $this->option('language');
        $selectedLanguage = is_string($languageOption) ? trim($languageOption) : '';

        if ($selectedLanguage !== '') {
            $languages = [$selectedLanguage];
        } else {
            $languages = $configuredLanguages;
        }

        if ($languages === []) {
            $this->error('No languages configured for export.');

            return self::FAILURE;
        }

        $projectRoot = sprintf('projects/%s', $project->public_id);
        $totalChangedFiles = 0;

        foreach ($languages as $language) {
            $this->line(sprintf('Exporting %s...', $language));
            $beforeSnapshot = $this->snapshotProjectFiles($projectRoot);

            try {
                $translationExportService->export($project, $language);
            } catch (Throwable $exception) {
                $this->error(sprintf('FAILED %s: %s', $language, $exception->getMessage()));

                return self::FAILURE;
            }

            $afterSnapshot = $this->snapshotProjectFiles($projectRoot);
            $changedFiles = $this->detectChangedFiles($beforeSnapshot, $afterSnapshot);

            $this->info(sprintf('OK %s', $language));

            if ($changedFiles === []) {
                $this->line('  - (no file changes detected)');
                continue;
            }

            foreach ($changedFiles as $changedFile) {
                $this->line(sprintf('  - %s', $changedFile));
            }

            $totalChangedFiles += count($changedFiles);
        }

        $this->info(sprintf(
            'Completed: %d language(s), %d file(s) written',
            count($languages),
            $totalChangedFiles,
        ));

        return self::SUCCESS;
    }

    /**
     * @return array<string, string>
     */
    private function snapshotProjectFiles(string $projectRoot): array
    {
        $snapshot = [];
        $files = Storage::allFiles($projectRoot);
        sort($files);

        foreach ($files as $file) {
            $snapshot[$file] = md5((string) Storage::get($file));
        }

        return $snapshot;
    }

    /**
     * @param array<string, string> $beforeSnapshot
     * @param array<string, string> $afterSnapshot
     * @return list<string>
     */
    private function detectChangedFiles(array $beforeSnapshot, array $afterSnapshot): array
    {
        $changedFiles = [];

        foreach ($afterSnapshot as $path => $hash) {
            if (! isset($beforeSnapshot[$path]) || $beforeSnapshot[$path] !== $hash) {
                $changedFiles[] = $path;
            }
        }

        sort($changedFiles);

        return $changedFiles;
    }
}

<?php

namespace App\Modules\Translations\Jobs;

use App\Models\Team;
use App\Modules\AiUsage\Contracts\AiSpendGate;
use App\Modules\AiUsage\Contracts\AiSpendStatus;
use App\Modules\Projects\Services\ProjectSettingsService;
use App\Modules\Translations\Services\AiTranslationBlockNotice;
use App\Modules\Translations\Services\DeferredTranslationJobs;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Starts a team's missing translations at once after it got credit or paid an overdue
 * plan, instead of with the next scheduled run. Running it twice is harmless: keys
 * already on their way keep their dispatch reservation. A team whose credit still does
 * not suffice is told so by the translation jobs.
 */
class ResumeTeamTranslationsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public int $teamId) {}

    public function handle(
        AiSpendStatus $spendStatus,
        AiSpendGate $spendGate,
        AiTranslationBlockNotice $blockNotice,
        DeferredTranslationJobs $deferredJobs,
        ProjectSettingsService $projectSettings,
    ): void {
        $team = Team::query()->find($this->teamId);

        if ($team === null || $spendStatus->paymentFailed($team)) {
            return;
        }

        if ($spendGate->canSpend($team)) {
            $blockNotice->clear($team->id);
        }

        $deferredJobs->runNow($team->id);

        foreach ($team->projects as $project) {
            try {
                $projectSettings->getForProject($project);
            } catch (UnprocessableEntityHttpException) {
                continue;
            }

            AutotranslateProjectJob::dispatch($project->id, includeRecentKeys: true);
        }
    }
}

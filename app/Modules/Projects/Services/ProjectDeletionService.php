<?php

namespace App\Modules\Projects\Services;

use App\Enums\CliTokenActivityEvent;
use App\Models\Project;
use App\Modules\CliAuth\Models\CliPairingSession;
use App\Modules\CliAuth\Models\CliToken;
use App\Modules\CliAuth\Services\CliTokenActivityService;
use App\Modules\Projects\Jobs\DeleteProjectCdnArtifactsJob;
use App\Modules\Translations\Models\AiTranslationOutput;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Normalizer;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Hard-deletes a project and all owned relational, CLI auth, temporary AI output,
 * and CDN resources while preserving team-level AI usage and billing records.
 */
class ProjectDeletionService
{
    public function __construct(
        private ProjectLifecycleLock $lifecycleLock,
    ) {}

    public function delete(
        Project $project,
        ?Request $request = null,
        ?string $expectedProjectId = null,
        ?string $confirmName = null,
    ): void {
        $projectId = $project->id;
        $projectPublicId = $project->public_id;

        try {
            $this->lifecycleLock->withLock($projectPublicId, function () use ($projectId, $request, $expectedProjectId, $confirmName): void {
                DB::transaction(function () use ($projectId, $request, $expectedProjectId, $confirmName): void {
                    $lockedProject = Project::query()
                        ->whereKey($projectId)
                        ->lockForUpdate()
                        ->first();

                    if ($lockedProject === null) {
                        throw new NotFoundHttpException('Project not found.');
                    }

                    if ($expectedProjectId !== null && $lockedProject->public_id !== $expectedProjectId) {
                        throw new ConflictHttpException('Project details changed. Refresh the page before deleting.');
                    }

                    if ($confirmName !== null && ! self::namesMatch($lockedProject->name, $confirmName)) {
                        throw new ConflictHttpException('Project name has changed or does not match confirmation. Refresh and try again.');
                    }

                    $this->deleteRecords($lockedProject, $request, 'project_deleted');
                }, attempts: 3);
            });
        } catch (LockTimeoutException $exception) {
            throw new ConflictHttpException(
                'This project has an active export in progress. Please try deleting again in a moment.',
                $exception,
            );
        }

        DB::afterCommit(static function () use ($projectPublicId): void {
            DeleteProjectCdnArtifactsJob::dispatch($projectPublicId);
        });
    }

    /**
     * Deletes the project's rows and credentials. Runs inside a transaction that locked
     * the project, under its lifecycle lock.
     */
    public function deleteRecords(Project $project, ?Request $request, string $reason): void
    {
        $projectId = $project->id;

        $this->scrubTemporaryAiOutputs($projectId);

        $projectTokens = CliToken::query()
            ->where('project_id', $projectId)
            ->get();

        foreach ($projectTokens as $token) {
            if ($request !== null) {
                CliTokenActivityService::log($request, $token, CliTokenActivityEvent::Deleted, [
                    'secret_suffix' => $token->secret_suffix,
                    'reason' => $reason,
                ]);
            }

            $token->delete();
        }

        $pairingSessionIds = CliPairingSession::query()
            ->where('project_id', $projectId)
            ->pluck('id')
            ->all();

        if ($pairingSessionIds !== []) {
            CliToken::query()
                ->whereIn('issued_via_pairing_id', $pairingSessionIds)
                ->update(['issued_via_pairing_id' => null]);

            CliPairingSession::query()
                ->whereIn('id', $pairingSessionIds)
                ->delete();
        }

        DB::table('personal_access_tokens')
            ->where('abilities', 'like', sprintf('%%"translation-sync:project:%d"%%', $projectId))
            ->delete();

        $project->delete();
    }

    /**
     * Remove cached provider response text for the deleted project while preserving
     * empty group payment receipts needed for billing deduplication.
     */
    private function scrubTemporaryAiOutputs(int $projectId): void
    {
        $questionSpendKeys = DB::table('translation_question_runs')
            ->where('project_id', $projectId)
            ->pluck('spend_key')
            ->all();

        $repairSpendKeys = DB::table('translation_repairs')
            ->where('project_id', $projectId)
            ->pluck('spend_key')
            ->all();

        $spendKeys = array_values(array_unique(array_merge($questionSpendKeys, $repairSpendKeys)));

        if ($spendKeys !== []) {
            AiTranslationOutput::query()
                ->whereIn('spend_key', $spendKeys)
                ->delete();
        }

        $glossaryIds = DB::table('translation_glossaries')
            ->where('project_id', $projectId)
            ->pluck('id')
            ->all();

        foreach ($glossaryIds as $glossaryId) {
            AiTranslationOutput::query()
                ->where('spend_key', 'like', sprintf('glossary:%d:%%', (int) $glossaryId))
                ->delete();
        }

        $sourceValueIds = DB::table('translation_values')
            ->join('translation_keys', 'translation_values.translation_key_id', '=', 'translation_keys.id')
            ->where('translation_keys.project_id', $projectId)
            ->pluck('translation_values.id')
            ->all();

        if ($sourceValueIds !== []) {
            foreach (array_chunk($sourceValueIds, 500) as $chunk) {
                AiTranslationOutput::query()
                    ->whereIn('source_value_id', $chunk)
                    ->where('response', 'like', AiTranslationOutput::GROUP_RESPONSE)
                    ->update(['response' => '']);

                AiTranslationOutput::query()
                    ->whereIn('source_value_id', $chunk)
                    ->where(function ($query): void {
                        $query->whereNull('response')
                            ->orWhere('response', '!=', '');
                    })
                    ->delete();
            }
        }
    }

    public static function namesMatch(string $actual, string $confirmation): bool
    {
        if (class_exists(Normalizer::class)) {
            $normalizedActual = Normalizer::normalize($actual, Normalizer::FORM_C);
            $normalizedConfirmation = Normalizer::normalize($confirmation, Normalizer::FORM_C);
            if (is_string($normalizedActual) && is_string($normalizedConfirmation)) {
                return $normalizedActual === $normalizedConfirmation;
            }
        }

        return $actual === $confirmation;
    }
}

<?php

namespace App\Modules\Teams\Services;

use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use App\Modules\AiCredentials\Services\TeamAiKeyVault;
use App\Modules\Billing\Services\TeamBilling;
use App\Modules\Projects\Jobs\DeleteProjectCdnArtifactsJob;
use App\Modules\Projects\Services\ProjectDeletionService;
use App\Modules\Projects\Services\ProjectLifecycleLock;
use App\Modules\Teams\Enums\TeamDeletionBlocker;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Hard-deletes a team with its projects, members, invitations and credentials. Contracts
 * and AI usage records stay without a team, as evidence and for accounting.
 */
class TeamDeletionService
{
    public function __construct(
        private readonly TeamDeletionGuard $guard,
        private readonly TeamBilling $billing,
        private readonly TeamAiKeyVault $keyVault,
        private readonly TeamAccessRevoker $access,
        private readonly ProjectDeletionService $projectDeletion,
        private readonly ProjectLifecycleLock $projectLock,
    ) {}

    public function delete(Team $team, User $actor, Request $request, string $expectedTeamId, string $confirmName): void
    {
        $projectIds = $this->withCheckoutLock($team, function () use ($team, $actor, $request, $expectedTeamId, $confirmName): array {
            $this->ensureConfirmed($team, $expectedTeamId, $confirmName);
            $this->ensureNotBlocked($this->guard->blockers($team));

            $projectIds = $this->projectIds($team);

            try {
                $this->withProjectLocks($projectIds, function () use ($team, $actor, $request, $expectedTeamId, $confirmName, $projectIds): void {
                    DB::transaction(function () use ($team, $actor, $request, $expectedTeamId, $confirmName, $projectIds): void {
                        $locked = Team::query()->whereKey($team->id)->lockForUpdate()->first()
                            ?? throw new NotFoundHttpException('Team not found.');

                        abort_unless($locked->isOwnedBy($actor), 403, 'You are not the owner of this team.');
                        $this->ensureConfirmed($locked, $expectedTeamId, $confirmName);
                        $this->ensureNotBlocked($this->guard->localBlockers($locked));
                        if ($this->projectIds($locked) !== $projectIds) {
                            throw new ConflictHttpException("The team's projects just changed. Please try again.");
                        }

                        $this->deleteRecords($locked, $actor, $request);
                    }, attempts: 3);
                });
            } catch (LockTimeoutException $exception) {
                throw new ConflictHttpException(
                    'A project of this team has an active export in progress. Please try deleting again in a moment.',
                    $exception,
                );
            }

            return $projectIds;
        });

        DB::afterCommit(static function () use ($projectIds): void {
            foreach ($projectIds as $projectId) {
                DeleteProjectCdnArtifactsJob::dispatch($projectId);
            }
        });
    }

    private function deleteRecords(Team $team, User $actor, Request $request): void
    {
        $team->projects()->orderBy('id')->lockForUpdate()->get()
            ->each(fn (Project $project) => $this->projectDeletion->deleteRecords($project, $request, 'team_deleted'));

        $this->access->deleteForTeam($request, $team);
        $this->keyVault->remove($team, $actor);

        $team->delete();
    }

    private function ensureConfirmed(Team $team, string $expectedTeamId, string $confirmName): void
    {
        if ($team->public_id !== $expectedTeamId) {
            throw new ConflictHttpException('Team details changed. Refresh the page before deleting.');
        }

        if (! ProjectDeletionService::namesMatch($team->name, $confirmName)) {
            throw new ConflictHttpException('Team name has changed or does not match confirmation. Refresh and try again.');
        }
    }

    /**
     * @param  list<TeamDeletionBlocker>  $blockers
     */
    private function ensureNotBlocked(array $blockers): void
    {
        if ($blockers !== []) {
            throw new ConflictHttpException($blockers[0]->message());
        }
    }

    /**
     * @return list<string>
     */
    private function projectIds(Team $team): array
    {
        return array_values($team->projects()->orderBy('id')->pluck('public_id')->all());
    }

    /**
     * Holds every project's lifecycle lock, so no export or pull request that is under
     * way recreates files of a project after it is gone.
     *
     * @param  list<string>  $projectIds
     * @param  Closure(): void  $callback
     */
    private function withProjectLocks(array $projectIds, Closure $callback): void
    {
        $projectId = array_shift($projectIds);
        if ($projectId === null) {
            $callback();

            return;
        }

        $this->projectLock->withLock($projectId, fn () => $this->withProjectLocks($projectIds, $callback));
    }

    /**
     * Shares the lock of the billing page, so no purchase starts during the deletion.
     *
     * @param  Closure(): list<string>  $callback
     * @return list<string>
     */
    private function withCheckoutLock(Team $team, Closure $callback): array
    {
        if (! $this->billing->enabled()) {
            return $callback();
        }

        $lock = Cache::lock(TeamBilling::checkoutLockKey($team), 600);
        if (! $lock->get()) {
            throw new ConflictHttpException('A checkout is just starting for this team. Please try again in a moment.');
        }

        try {
            return $callback();
        } finally {
            $lock->release();
        }
    }
}

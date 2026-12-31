<?php

namespace App\Modules\Translations\Services;

use App\Models\Project;
use App\Modules\Translations\Jobs\BatchTranslateTranslationKeysJob;
use Closure;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * The translation jobs of a team that wait because its credit did not cover their next
 * request. They hold their keys' dispatch reservations, so new credit has to start
 * these jobs themselves. The queued job still runs at its time if nothing started it
 * earlier; whichever of the two runs first claims the work.
 */
class DeferredTranslationJobs
{
    private const TTL_SECONDS = 86400;

    /**
     * @param  list<int>  $projectIds
     * @return list<int> team IDs the job was remembered for
     */
    public function remember(string $deferralId, BatchTranslateTranslationKeysJob $job, array $projectIds, bool $waitingForHolds = true): array
    {
        $teamIds = [];

        try {
            $teamIds = Project::query()->whereIn('id', $projectIds)->distinct()->pluck('team_id')->map(static fn (mixed $id): int => (int) $id)->all();

            foreach ($teamIds as $teamId) {
                $this->locked($teamId, function (string $key) use ($deferralId, $job, $waitingForHolds): void {
                    $now = now()->getTimestamp();
                    $jobs = array_filter(Cache::get($key, []), static fn (array $entry): bool => $entry['due_at'] > $now);
                    $jobs[$deferralId] = [
                        'due_at' => $now + (int) config('ai_translation.spend_deferral.delay_seconds', 900),
                        'job' => serialize($job),
                        'waiting' => $waitingForHolds,
                    ];
                    Cache::put($key, $jobs, self::TTL_SECONDS);
                });
            }
        } catch (Throwable $exception) {
            report($exception);
        }

        return array_values($teamIds);
    }

    public function hasPending(int $teamId, bool $waitingOnly = false): bool
    {
        try {
            $jobs = Cache::get("deferred-translations:{$teamId}", []);
            if (! is_array($jobs) || $jobs === []) {
                return false;
            }

            if (! $waitingOnly) {
                return true;
            }

            foreach ($jobs as $entry) {
                if (($entry['waiting'] ?? true) === true) {
                    return true;
                }
            }

            return false;
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }
    }

    public function runNow(int $teamId, bool $waitingOnly = false): void
    {
        $jobs = $this->locked($teamId, static function (string $key) use ($waitingOnly): array {
            $all = Cache::get($key, []);
            if (! is_array($all) || $all === []) {
                return [];
            }

            if (! $waitingOnly) {
                Cache::forget($key);

                return $all;
            }

            $run = [];
            $keep = [];
            foreach ($all as $id => $entry) {
                if (($entry['waiting'] ?? true) === true) {
                    $run[$id] = $entry;
                } else {
                    $keep[$id] = $entry;
                }
            }

            if ($keep === []) {
                Cache::forget($key);
            } else {
                Cache::put($key, $keep, self::TTL_SECONDS);
            }

            return $run;
        });

        foreach ($jobs as $entry) {
            /** @var BatchTranslateTranslationKeysJob $job */
            $job = unserialize($entry['job']);
            $job->dispatchNowInsteadOfLater();
        }
    }

    /**
     * Whether this copy of the job may do the work. A queue retry of the copy that
     * claimed it may go on.
     */
    public function claim(string $deferralId, string $copyId): bool
    {
        $key = "deferred-translation-claim:{$deferralId}";

        return Cache::add($key, $copyId, self::TTL_SECONDS) || Cache::get($key) === $copyId;
    }

    /**
     * Undoes a claim held by $copyId when immediate dispatch fails, so the original
     * delayed copy can still claim and execute the work.
     */
    public function releaseClaim(string $deferralId, string $copyId): void
    {
        try {
            $key = "deferred-translation-claim:{$deferralId}";
            if (Cache::get($key) === $copyId) {
                Cache::forget($key);
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * @template T
     *
     * @param  Closure(string): T  $callback
     * @return T
     */
    private function locked(int $teamId, Closure $callback): mixed
    {
        $key = "deferred-translations:{$teamId}";

        return Cache::lock("{$key}:lock", 10)->block(5, static fn (): mixed => $callback($key));
    }
}

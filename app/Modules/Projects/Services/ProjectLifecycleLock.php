<?php

namespace App\Modules\Projects\Services;

use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Facades\Cache;

/**
 * Serializes project deletion against external publication (CDN uploads, GitHub PRs)
 * and CDN artifact cleanup so in-flight writes cannot recreate deleted output.
 */
class ProjectLifecycleLock
{
    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function withLock(string $projectPublicId, callable $callback, int $ttlSeconds = 360, int $waitSeconds = 30): mixed
    {
        $store = Cache::store(config('ai_translation.database_locks') ? 'database' : null)->getStore();

        if (! $store instanceof LockProvider) {
            return $callback();
        }

        return $store->lock(sprintf('project-lifecycle:%s', $projectPublicId), $ttlSeconds)
            ->block($waitSeconds, $callback);
    }
}

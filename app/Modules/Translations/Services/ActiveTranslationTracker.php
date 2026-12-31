<?php

namespace App\Modules\Translations\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class ActiveTranslationTracker
{
    private const TTL = 300;

    public function start(int $projectId, string $language, string $batchId): void
    {
        $this->update($projectId, $language, $batchId, true);
    }

    public function finish(int $projectId, string $language, string $batchId): void
    {
        $this->update($projectId, $language, $batchId, false);
    }

    /**
     * @param  array<int, list<string>>  $targets
     * @return array<int, array<string, true>>
     */
    public function activeLanguages(array $targets): array
    {
        $pairs = [];
        foreach ($targets as $id => $languages) {
            foreach ($languages as $language) {
                $pairs[$this->key($id, $language)] = [$id, $language];
            }
        }

        $active = [];
        try {
            foreach (Cache::many(array_keys($pairs)) as $key => $batches) {
                if ($batches && max($batches) > now()->getTimestamp()) {
                    [$id, $language] = $pairs[$key];
                    $active[$id][$language] = true;
                }
            }
        } catch (Throwable $e) {
            Log::warning('Failed to read active translation status.', ['exception' => $e]);
        }

        return $active;
    }

    private function key(int $projectId, string $language): string
    {
        return "active-translation:$projectId:".sha1($language);
    }

    private function update(int $projectId, string $language, string $batchId, bool $starting): void
    {
        $key = $this->key($projectId, $language);
        try {
            Cache::lock("$key:lock", 5)->block(2, static function () use ($key, $batchId, $starting): void {
                $now = now()->getTimestamp();
                $batches = array_filter(Cache::get($key, []), static fn (int $expiry): bool => $expiry > $now);
                unset($batches[$batchId]);
                if ($starting) {
                    $batches[$batchId] = $now + self::TTL;
                }

                if ($batches === []) {
                    Cache::forget($key);
                } else {
                    Cache::put($key, $batches, self::TTL);
                }
            });
        } catch (Throwable $e) {
            Log::warning('Failed to update active translation status.', ['exception' => $e]);
        }
    }
}

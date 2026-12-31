<?php

namespace App\Modules\Translations\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;

/**
 * Prevents duplicate dispatch of translation work for the same key/language pair.
 *
 * Business intent:
 * - Multiple triggers (upload flow, periodic jobs, retries) can target the same key.
 * - We only want one dispatch "winner" for a key/language within the lock TTL window.
 * - Workers still use their own processing locks; this service only protects dispatch fan-out.
 */
class TranslationDispatchLockService
{
    /**
     * @param  list<int>  $translationKeyIds
     * @return list<int>
     */
    public function reserveMany(array $translationKeyIds, string $targetLanguage, ?int $ttlSeconds = null): array
    {
        $reserved = [];

        // Dedupe upfront so repeated IDs in one batch cannot dispatch duplicate jobs.
        foreach (array_values(array_unique($translationKeyIds)) as $translationKeyId) {
            // Only IDs that successfully acquire the dispatch lock should be scheduled.
            if ($this->reserve($translationKeyId, $targetLanguage, $ttlSeconds)) {
                $reserved[] = $translationKeyId;
            }
        }

        return $reserved;
    }

    public function reserve(int $translationKeyId, string $targetLanguage, ?int $ttlSeconds = null): bool
    {
        // Use explicit TTL when provided; otherwise rely on the configured default.
        $ttl = $ttlSeconds ?? $this->configuredTtlSeconds();

        if (config('ai_translation.database_locks')) {
            return Cache::store('database')->add($this->lockKey($translationKeyId, $targetLanguage), 1, $ttl);
        }

        /** @var bool */
        return (bool) Redis::command('set', [
            $this->lockKey($translationKeyId, $targetLanguage),
            '1',
            // EX: expire lock automatically if process crashes.
            // NX: only create lock if it does not already exist.
            ['EX' => $ttl, 'NX'],
        ]);
    }

    /**
     * Takes over the reservation with a fresh TTL, whether or not one exists, for work
     * that continues a reservation the caller already owns (such as a batch fallback).
     */
    public function renew(int $translationKeyId, string $targetLanguage, int $delaySeconds = 0): void
    {
        if (config('ai_translation.database_locks')) {
            Cache::store('database')->put($this->lockKey($translationKeyId, $targetLanguage), 1, $this->configuredTtlSeconds() + max(0, $delaySeconds));

            return;
        }

        Redis::command('set', [
            $this->lockKey($translationKeyId, $targetLanguage),
            '1',
            ['EX' => $this->configuredTtlSeconds() + max(0, $delaySeconds)],
        ]);
    }

    public function release(int $translationKeyId, string $targetLanguage): void
    {
        if (config('ai_translation.database_locks')) {
            Cache::store('database')->forget($this->lockKey($translationKeyId, $targetLanguage));

            return;
        }

        // Explicit release allows immediate re-dispatch after successful scheduling/short-circuit.
        Redis::command('del', [$this->lockKey($translationKeyId, $targetLanguage)]);
    }

    private function configuredTtlSeconds(): int
    {
        // Centralized default keeps behavior tunable without code changes.
        return (int) config('ai_translation.dispatch_lock_ttl_seconds', 3600);
    }

    private function lockKey(int $translationKeyId, string $targetLanguage): string
    {
        // Hash language to normalize potentially long/complex tokens into stable key segments.
        // Because users can define their own language codes.
        $targetLanguageHash = sha1($targetLanguage);

        return "translation-key:{$translationKeyId}:auto-translate:dispatch-lock:{$targetLanguageHash}";
    }
}

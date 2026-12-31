<?php

namespace App\Modules\Translations\Services;

use Illuminate\Support\Facades\Cache;

/**
 * Why a team's AI translations did not start, so its dashboard can say so. Only what
 * a job ran into is stored here (MODEL_NOT_PRICED, SPEND_PAUSED, WAITING), for a day
 * unless a later translation for the team starts and clears it. What is true of the
 * team right now, such as used-up credit, comes from AiSpendReservations::pausedReason.
 */
class AiTranslationBlockNotice
{
    public const MODEL_NOT_PRICED = 'model_not_priced';

    public const INSUFFICIENT_CREDIT = 'insufficient_credit';

    /**
     * The spend gate refused new work although the team has credit: a hosted pause
     * or a provider's daily limit.
     */
    public const SPEND_PAUSED = 'spend_paused';

    /**
     * The team's running requests hold its credit; the rest starts when they end.
     */
    public const WAITING = 'waiting_for_running';

    /**
     * The team's plan payment failed, which pauses its AI work until it is paid.
     */
    public const PAYMENT_FAILED = 'payment_failed';

    private const TTL_SECONDS = 86400;

    public function block(int $teamId, string $reason): void
    {
        Cache::put($this->key($teamId), $reason, self::TTL_SECONDS);
    }

    public function clear(int $teamId): void
    {
        Cache::forget($this->key($teamId));
    }

    /**
     * @param  list<int>  $teamIds
     * @return array<int, string>
     */
    public function reasons(array $teamIds): array
    {
        $reasons = [];
        foreach (array_unique($teamIds) as $teamId) {
            $reason = Cache::get($this->key($teamId));
            if (is_string($reason)) {
                $reasons[$teamId] = $reason;
            }
        }

        return $reasons;
    }

    private function key(int $teamId): string
    {
        return "ai-translation-blocked:{$teamId}";
    }
}

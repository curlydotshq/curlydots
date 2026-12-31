<?php

namespace App\Modules\Translations\Jobs;

use App\Models\User;
use App\Modules\Translations\Services\Qa\TranslationQaDigest;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Access, preference and the 24-hour limit are checked again when it runs. A digest that
 * could not be sent is tried again by the next scheduled run.
 */
class SendTranslationQaDigestJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct(public int $userId) {}

    public function handle(TranslationQaDigest $digest): void
    {
        $user = User::query()->find($this->userId);

        if ($user !== null) {
            $digest->send($user);
        }
    }
}

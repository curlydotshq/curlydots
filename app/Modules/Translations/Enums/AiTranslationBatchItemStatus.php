<?php

namespace App\Modules\Translations\Enums;

enum AiTranslationBatchItemStatus: string
{
    /** Waiting for the provider's batch result. */
    case Pending = 'pending';
    /** The batch result was used (or the key no longer needs it). */
    case Completed = 'completed';
    /** No usable batch result; the key was sent as a standard request instead. */
    case Fallback = 'fallback';
    /** The batch was rate limited at submission; the key was queued for a later batch. */
    case Requeued = 'requeued';
}

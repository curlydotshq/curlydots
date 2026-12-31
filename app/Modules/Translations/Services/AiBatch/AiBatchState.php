<?php

namespace App\Modules\Translations\Services\AiBatch;

enum AiBatchState
{
    case InProgress;
    /** Cancellation was requested and the provider has not settled yet. */
    case Cancelling;
    /** Finished, failed, expired or cancelled: the results that exist can be read. */
    case Ended;
}

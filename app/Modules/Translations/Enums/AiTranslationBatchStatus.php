<?php

namespace App\Modules\Translations\Enums;

enum AiTranslationBatchStatus: string
{
    case Submitted = 'submitted';

    /**
     * The create request went out, but no batch ID came back or was stored, so the
     * provider may be processing it. Its items stay in flight and keep their holds
     * until the batch is found (then Submitted) or shown not to exist.
     */
    case Unconfirmed = 'unconfirmed';

    /**
     * Given up on and fallen back, but the provider may still finish and charge
     * requests until its processing window ends; those are recorded, never billed.
     */
    case AwaitingLateResults = 'late_results';
    case Finished = 'finished';
}

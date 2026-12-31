<?php

namespace App\Modules\Translations\Exceptions;

use RuntimeException;

/**
 * An AI check stopped before it was done, because its time was up or the team's credit is
 * held or used up. The same job continues where it stopped.
 */
class TranslationCheckPausedException extends RuntimeException
{
    public function __construct(public readonly int $delaySeconds)
    {
        parent::__construct('The AI check of translations is paused.');
    }
}

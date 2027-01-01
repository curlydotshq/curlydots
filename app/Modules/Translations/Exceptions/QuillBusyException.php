<?php

namespace App\Modules\Translations\Exceptions;

use RuntimeException;

/**
 * Another Quill run uses this server's memory. The analysis did not start and can be tried again later.
 */
class QuillBusyException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Another Quill run is in progress on this server.');
    }
}

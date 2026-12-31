<?php

namespace App\Modules\AiCredentials\Exceptions;

use RuntimeException;

/**
 * This process cannot store or use team keys: the key material is missing or
 * malformed, or the process is not allowed to decrypt.
 */
class KeyVaultUnavailableException extends RuntimeException {}

<?php

namespace App\Modules\AiCredentials\Exceptions;

use RuntimeException;

/**
 * A stored key did not decrypt: it was altered, moved to another team or provider,
 * or encrypted with a master key this process does not have.
 */
class KeyDecryptionFailedException extends RuntimeException {}

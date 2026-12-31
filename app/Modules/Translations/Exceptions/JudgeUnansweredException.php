<?php

namespace App\Modules\Translations\Exceptions;

use RuntimeException;

/**
 * A judge gave no usable answer, so nobody knows whether the suspicion is an error.
 */
class JudgeUnansweredException extends RuntimeException {}

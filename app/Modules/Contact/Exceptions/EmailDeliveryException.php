<?php

namespace App\Modules\Contact\Exceptions;

use RuntimeException;

/**
 * Cloudflare rejected an email (4xx), kept failing after retries (5xx), or was
 * unreachable. It keeps no previous exception, because the HTTP client's
 * exceptions carry the request headers, which hold the API token.
 */
class EmailDeliveryException extends RuntimeException {}

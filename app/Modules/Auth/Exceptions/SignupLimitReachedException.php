<?php

namespace App\Modules\Auth\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * No account may be created: the hosted version reached today's limit, in total or for one
 * visitor's network, or this installation only accepts invited people. The reason is the social_error code of the sign-in page.
 */
class SignupLimitReachedException extends RuntimeException implements ShouldntReport
{
    private function __construct(string $message, public readonly string $reason)
    {
        parent::__construct($message);
    }

    public static function total(): self
    {
        return new self('We cannot create more accounts today. Please try again tomorrow.', 'signup_limit');
    }

    public static function network(): self
    {
        return new self('Too many accounts were created from your network today. Please try again tomorrow.', 'signup_network_limit');
    }

    public static function invitedOnly(): self
    {
        return new self('Only invited people can create an account here. Please open the link in your invitation and use the email address it was sent to.', 'signup_invited_only');
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], 422);
    }
}

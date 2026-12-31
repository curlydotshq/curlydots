<?php

namespace App\Modules\Billing\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Hides billing endpoints on installations without billing, such as self-hosted ones.
 */
class EnsureBillingEnabled
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless((bool) config('billing.enabled'), 404);

        return $next($request);
    }
}

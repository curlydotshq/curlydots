<?php

namespace App\Modules\Auth\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Holds personal access tokens to the abilities they were issued with. Without arguments,
 * reading requires mcp:read and everything else mcp:write, as in the MCP tools. With
 * arguments, any one of them suffices; '*' admits only tokens that hold every ability.
 *
 * Browser sessions hold every ability. CLI tokens have no Sanctum token, their scope is
 * checked by AuthenticateCliToken. Routes that manage credentials use RequireBrowserSession.
 */
class EnsureTokenAbility
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, string ...$abilities): Response
    {
        $token = $request->user()?->currentAccessToken();

        if ($token === null) {
            return $next($request);
        }

        $abilities = $abilities ?: [$request->isMethodSafe() ? 'mcp:read' : 'mcp:write'];

        foreach ($abilities as $ability) {
            if ($token->can($ability)) {
                return $next($request);
            }
        }

        abort(403, 'This token requires '.implode(' or ', $abilities).'.');
    }
}

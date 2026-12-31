<?php

namespace App\Modules\CliAuth\Middleware;

use App\Enums\CliTokenScope;
use App\Modules\CliAuth\Models\CliToken;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateCliToken
{
    /**
     * Routes that are publicly accessible with any valid CLI token (no scope required).
     *
     * SECURITY: When adding CLI API endpoints, you MUST either:
     * 1. Specify a scope: middleware('cli.token:specific:scope')
     * 2. Add route name to this allowlist AND document why it's public
     *
     * Routes without a scope that are NOT in this allowlist will be rejected.
     * Tokens with wildcard scope ['*'] can access any endpoint.
     *
     * @var array<string>
     */
    protected array $publicRoutes = [
        'cli.auth.status', // Public: allows CLI to check authentication status
        'cli.projects.index', // Public: allows CLI to list accessible projects available to the user.
        'cli.translation-keys.index', // Public: allows CLI to fetch existing translation keys for a project.
    ];

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next, ?string $requiredScope = null, string $fallbackGuard = ''): Response
    {
        $bearerToken = $request->bearerToken();
        if (! $bearerToken) {
            if ($request->user()) {
                return $next($request);
            }

            $sanctumUser = Auth::guard('sanctum')->user();
            if ($sanctumUser) {
                Auth::setUser($sanctumUser);

                return $next($request);
            }

            abort(401, 'Unauthenticated.');
        }

        $token = CliToken::query()
            ->where('token_hash', hash('sha256', $bearerToken))
            ->first();

        if (! $token) {
            if ($fallbackGuard === 'sanctum' && ($user = Auth::guard('sanctum')->user()) !== null) {
                Auth::setUser($user);

                return $next($request);
            }

            abort(401, 'Unauthenticated.');
        }

        if ($token->deactivated_at !== null) {
            abort(403, 'Token has been deactivated.');
        }

        if ($token->expires_at !== null && $token->expires_at->isPast()) {
            abort(401, 'Token has expired.');
        }

        if (! $token->ownerHasTeamAccess()) {
            abort(403, 'The creator of this token is no longer a member of the team.');
        }

        $routeName = $request->route()?->getName();
        $isPublicRoute = $routeName && in_array($routeName, $this->publicRoutes, true);

        $requiredScope = $requiredScope === '' ? null : $requiredScope;
        if ($requiredScope === null && ! $isPublicRoute) {
            abort(403, 'This endpoint requires a specific scope. If this is intentional, add the route name to the publicRoutes allowlist in AuthenticateCliToken middleware.');
        }

        if ($requiredScope !== null) {
            $scopes = $token->scopes;

            if (! in_array(CliTokenScope::Wildcard->value, $scopes, true) && ! in_array($requiredScope, $scopes, true)) {
                abort(403, 'Token does not have the required scope.');
            }
        }

        $owner = $token->owner;

        Auth::forgetUser();

        if ($owner !== null) {
            // Set the owner as the authenticated user for the request so that Laravel's auth system works as expected
            Auth::setUser($owner);
        }

        $request->attributes->set('cli_token', $token);

        if ($token->last_used_at === null || $token->last_used_at->lt(now()->subMinutes(5))) {
            $token->last_used_at = now();
            $token->save();
        }

        return $next($request);
    }
}

<?php

namespace App\Modules\AiCredentials\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Personal access tokens given to scripts, CLIs and MCP clients cannot manage
 * billing, team keys, CLI tokens or sign-in details, or act as a person on translation
 * questions or the glossary, whatever their abilities. MCP clients answer questions through their own tool.
 */
class RequireBrowserSession
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->signedInThroughSession()) {
            abort(403, 'Sign in to CurlyDots in a browser to do this. API tokens cannot do this.');
        }

        return $next($request);
    }

    /**
     * Sanctum accepts either a session of one of its stateful guards or a personal
     * access token. Only the session counts here.
     */
    private function signedInThroughSession(): bool
    {
        foreach (Arr::wrap(config('sanctum.guard', 'web')) as $guard) {
            if (Auth::guard($guard)->check()) {
                return true;
            }
        }

        return false;
    }
}

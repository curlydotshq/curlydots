<?php

use App\Modules\AiCredentials\Middleware\ShieldProviderKey;
use App\Modules\Auth\Middleware\EnsureTokenAbility;
use App\Modules\Billing\Middleware\EnsureBillingEnabled;
use App\Modules\CliAuth\Middleware\AuthenticateCliToken;
use App\Modules\Teams\Middleware\EnsureTeamOwner;
use App\Modules\Teams\Middleware\ResolveTeamFromSlug;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Sentry\Laravel\Integration;
use Symfony\Component\HttpKernel\Exception\HttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->statefulApi();
        $middleware->prepend(ShieldProviderKey::class);
        // The verification email may be opened where nobody is signed in. The frontend signs them in and returns to the link.
        $middleware->redirectGuestsTo(fn (Request $request): string => $request->routeIs('verification.verify')
            ? rtrim((string) config('app.frontend_url'), '/').'/login?'.http_build_query(['redirect' => $request->getRequestUri()])
            : route('login'));
        $middleware->validateCsrfTokens(except: ['api/contact-messages']);
        $middleware->trimStrings(except: [
            'entries.*.translationKey',
            'entries.*.sourceValue',
            'entries.*.translations.*',
            'keys.*.key',
            'params.arguments.key',
            static fn (Request $request): bool => $request->is('api/projects/*/translation-keys/translate')
                || ($request->isMethod('DELETE') && $request->is('api/projects/*/translation-keys')),
        ]);

        $middleware->alias([
            'team.member' => ResolveTeamFromSlug::class,
            'cli.token' => AuthenticateCliToken::class,
            'token.ability' => EnsureTokenAbility::class,
            'team.owner' => EnsureTeamOwner::class,
            'billing.enabled' => EnsureBillingEnabled::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        Integration::handles($exceptions);
        $exceptions->dontFlash(['api_key']);
        // An expired verification link, or one for another email address
        $exceptions->render(fn (HttpException $exception, Request $request): ?RedirectResponse => $exception->getStatusCode() === 403 && $request->routeIs('verification.verify') && ! $request->expectsJson()
            ? redirect()->away(rtrim((string) config('app.frontend_url'), '/').'/dashboard?verified=0')
            : null);
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('mcp') || $request->expectsJson());
    })->create();

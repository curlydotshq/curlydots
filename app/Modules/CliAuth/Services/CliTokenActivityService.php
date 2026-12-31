<?php

namespace App\Modules\CliAuth\Services;

use App\Enums\CliTokenActivityEvent;
use App\Modules\CliAuth\Models\CliToken;
use Illuminate\Http\Request;

class CliTokenActivityService
{
    /**
     * @param array<string, mixed> $extraContext
     */
    public static function log(Request $request, CliToken $token, CliTokenActivityEvent $event, array $extraContext = []): void
    {
        $context = [
            'performed_by_user_id' => $request->user()?->id,
            'source' => $extraContext['source'] ?? self::resolveSource($request),
            'cli_version' => $extraContext['cli_version']
                ?? $request->header('X-Curlydots-Cli-Version')
                ?? $request->input('cli_version')
                ?? $token->pairingSession?->cli_version,
        ];

        $token->activities()->create([
            'event' => $event->value,
            'context' => array_filter(
                array_merge($context, $extraContext),
                static fn ($value): bool => $value !== null
            ),
            'occurred_at' => now(),
        ]);
    }

    private static function resolveSource(Request $request): string
    {
        if ($request->attributes->get('cli_token') instanceof CliToken) {
            return 'cli';
        }

        if ($request->header('X-Curlydots-Cli-Version') || $request->input('cli_version')) {
            return 'cli';
        }

        return 'api';
    }
}

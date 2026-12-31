<?php

namespace App\Modules\CliAuth\Controllers\Api;

use App\Enums\CliTokenScope;
use App\Http\Controllers\Controller;
use App\Modules\CliAuth\Exceptions\CliPairingCodeGenerationFailedException;
use App\Modules\CliAuth\Data\CliPairingSessionData;
use App\Modules\CliAuth\Data\CliPairingStatusData;
use App\Modules\CliAuth\Models\CliPairingSession;
use App\Modules\CliAuth\Requests\CancelPairingRequest;
use App\Modules\CliAuth\Requests\ShowPairingRequest;
use App\Modules\CliAuth\Requests\StorePairingRequest;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class CliPairingController extends Controller
{
    private const MAX_PAIRING_CODE_ATTEMPTS = 50;

    public function store(StorePairingRequest $request): CliPairingSessionData
    {
        $validated = $request->validated();

        $pollToken = Str::random(64);
        $pollTokenHash = CliPairingSession::pollTokenHash($pollToken);
        $expiresAt = now()->addMinutes(CliPairingSession::EXPIRATION_MINUTES);

        [$session, $pairingCode] = $this->createPendingSession(
            (string) $validated['device_label'],
            (string) $validated['fingerprint_hash'],
            (string) $validated['cli_version'],
            $pollTokenHash,
            $expiresAt,
        );

        return new CliPairingSessionData(
            code: (string) $pairingCode,
            verification_url: route('cli.pair', ['code' => $pairingCode]),
            expires_at: $expiresAt->toIso8601String(),
            device_label: $session->device_label,
            poll_token: $pollToken,
        );
    }

    /**
     * @return array{0: CliPairingSession, 1: string}
     */
    private function createPendingSession(string $deviceLabel, string $fingerprintHash, string $cliVersion, string $pollTokenHash, Carbon $expiresAt): array
    {
        for ($attempt = 0; $attempt < self::MAX_PAIRING_CODE_ATTEMPTS; $attempt++) {
            $pairingCode = (string) Str::upper(Str::random(CliPairingSession::PAIRING_CODE_LENGTH));
            $pairingCodeHash = CliPairingSession::pairingCodeHash($pairingCode);

            try {
                $session = CliPairingSession::query()->create([
                    'pairing_code_hash' => $pairingCodeHash,
                    'device_label' => $deviceLabel,
                    'fingerprint_hash' => $fingerprintHash,
                    'cli_version' => $cliVersion,
                    'status' => CliPairingSession::STATUS_PENDING,
                    'scopes' => [CliTokenScope::TranslationsWrite->value],
                    'expires_at' => $expiresAt,
                    'poll_token_hash' => $pollTokenHash,
                ]);

                return [$session, $pairingCode];
            } catch (QueryException $exception) {
                if (! $this->isPendingPairingCodeCollision($exception)) {
                    throw $exception;
                }
            }
        }

        $exception = new CliPairingCodeGenerationFailedException(self::MAX_PAIRING_CODE_ATTEMPTS);

        throw $exception;
    }

    private function isPendingPairingCodeCollision(QueryException $exception): bool
    {
        $sqlState = (string) ($exception->errorInfo[0] ?? '');

        if (! in_array($sqlState, ['23000', '23505'], true)) {
            return false;
        }

        $message = Str::lower($exception->getMessage());

        return str_contains($message, 'cli_pairing_pending_code_unique')
            || str_contains($message, 'pending_pairing_code_hash');
    }

    public function show(ShowPairingRequest $request, string $code): JsonResponse
    {
        $session = CliPairingSession::query()
            ->where('pairing_code_hash', CliPairingSession::pairingCodeHash($code))
            ->latest()
            ->first();

        if ($session === null) {
            return response()->json([
                'message' => 'Pairing session not found.',
            ], 404);
        }

        if ($session->poll_token_hash !== CliPairingSession::pollTokenHash($request->validated('poll_token'))) {
            return response()->json([
                'message' => 'Pairing session not found.',
            ], 404);
        }

        if ($session->expires_at->isPast()) {
            $session->markExpired();
            return response()->json([
                'message' => 'Pairing session not found.',
            ], 404);
        }

        $tokenPayload = null;
        if ($session->status === CliPairingSession::STATUS_APPROVED) {
            $tokenPayload = Cache::get("cli_pairing_token:{$session->id}");
        }

        $statusData = new CliPairingStatusData(
            status: $session->status,
            token_payload: $tokenPayload,
            denied_reason: $session->denied_reason,
            updated_at: $session->updated_at?->toIso8601String(),
        );

        /** @var \Illuminate\Http\JsonResponse $response */
        $response = $statusData->toResponse($request);

        return $response;
    }

    public function cancel(CancelPairingRequest $request, string $code): JsonResponse
    {
        $session = CliPairingSession::query()
            ->where('pairing_code_hash', CliPairingSession::pairingCodeHash($code))
            ->latest()
            ->first();

        if ($session === null) {
            return response()->json([
                'message' => 'Pairing session not found.',
            ], 404);
        }

        if ($session->poll_token_hash !== CliPairingSession::pollTokenHash($request->validated('poll_token'))) {
            return response()->json([
                'message' => 'Pairing session not found.',
            ], 404);
        }

        if ($session->expires_at->isPast()) {
            $session->markExpired();
            return response()->json([
                'message' => 'Pairing session not found.',
            ], 404);
        }

        if ($session->status === CliPairingSession::STATUS_PENDING) {
            $session->markDenied('Cancelled by CLI.');
        }

        $statusData = new CliPairingStatusData(
            status: $session->status,
            token_payload: null,
            denied_reason: $session->denied_reason,
            updated_at: $session->updated_at?->toIso8601String(),
        );

        /** @var \Illuminate\Http\JsonResponse $response */
        $response = $statusData->toResponse($request);

        return $response->setStatusCode(200);
    }
}

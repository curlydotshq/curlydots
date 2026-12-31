<?php

namespace App\Modules\CliAuth\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Team;
use App\Models\User;
use App\Enums\CliTokenActivityEvent;
use App\Modules\CliAuth\Exceptions\CliTokenGenerationFailedException;
use App\Modules\CliAuth\Models\CliPairingSession;
use App\Modules\CliAuth\Models\CliToken;
use App\Http\Requests\CliAuth\ShowWebPairingStatusRequest;
use App\Modules\CliAuth\Requests\ApprovePairingRequest;
use App\Modules\CliAuth\Services\CliTokenActivityService;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class PairingApprovalController extends Controller
{
    public function create(Request $request): RedirectResponse
    {
        $frontendUrl = rtrim((string) config('app.frontend_url'), '/');
        $query = http_build_query([
            'code' => $request->query('code'),
        ]);

        return redirect()->away("{$frontendUrl}/cli/pair?{$query}");
    }

    public function store(ApprovePairingRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $user = $request->user();
        $team = null;

        if (! $user) {
            return response()->json([
                'message' => 'Unauthorized.',
            ], 401);
        }

        if ($validated['decision'] === 'approve') {
            $teamId = $validated['team_id'] ?? null;
            $team = is_string($teamId)
                ? Team::query()->where('public_id', $teamId)->first()
                : null;

            if (! $team) {
                return response()->json([
                    'message' => 'The selected team is invalid.',
                    'errors' => [
                        'team_id' => ['The selected team is invalid.'],
                    ],
                ], 422);
            }

            $hasTeamAccess = $user->teams()
                ->where('teams.id', $team->id)
                ->exists();

            if (! $hasTeamAccess) {
                return response()->json([
                    'message' => 'You do not have access to this team.',
                ], 403);
            }
        }

        $session = CliPairingSession::query()
            ->where('pairing_code_hash', CliPairingSession::pairingCodeHash($validated['code']))
            ->orderByDesc('id')
            ->first();

        if ($session === null) {
            return response()->json([
                'message' => 'Pairing request not found.',
            ], 404);
        }

        /** @var array{response: JsonResponse, cachePayload: array<string, mixed>|null} $result */
        $result = DB::transaction(function () use ($session, $validated, $user, $request, $team): array {
            $session = CliPairingSession::query()
                ->whereKey($session->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($session->expires_at->isPast()) {
                $session->markExpired();

                return [
                    'response' => response()->json([
                        'message' => 'Pairing request expired.',
                    ], 410),
                    'cachePayload' => null,
                ];
            }

            if ($session->status !== CliPairingSession::STATUS_PENDING) {
                return [
                    'response' => response()->json([
                        'status' => $session->status,
                        'message' => 'Pairing request is no longer pending.',
                    ], 409),
                    'cachePayload' => null,
                ];
            }

            if ($validated['decision'] === 'deny') {
                $session->markDenied($validated['denied_reason'] ?? 'Denied by user.');

                return [
                    'response' => response()->json([
                        'status' => $session->status,
                        'denied_reason' => $session->denied_reason,
                    ]),
                    'cachePayload' => null,
                ];
            }

            $expiresAt = now()->addDays(CliToken::DEFAULT_EXPIRATION_DAYS);

            [$token, $plainToken, $wasCreated] = $this->issueSessionToken($session, $user, $team, $expiresAt);

            if ($wasCreated) {
                CliTokenActivityService::log($request, $token, CliTokenActivityEvent::Created, [
                    'secret_suffix' => $token->secret_suffix,
                ]);
            }

            $session->user()->associate($user);

            if ($team === null) {
                $session->team()->dissociate();
            } else {
                $session->team()->associate($team);
            }

            $session->markApproved();

            Cache::put(
                "cli_pairing_token:{$session->id}",
                [
                    'accessToken' => $plainToken,
                    'expiresAt' => $expiresAt->toIso8601String(),
                    'scope' => $token->scopes,
                ],
                $session->expires_at,
            );

            return [
                'response' => response()->json([
                    'status' => $session->status,
                ]),
                'cachePayload' => [
                    'accessToken' => $plainToken,
                ],
            ];
        });

        return $result['response'];
    }

    public function status(ShowWebPairingStatusRequest $request, string $code): JsonResponse
    {
        $session = CliPairingSession::query()
            ->where('pairing_code_hash', CliPairingSession::pairingCodeHash($code))
            ->orderByDesc('id')
            ->first();

        if ($session === null) {
            return response()->json([
                'message' => 'Pairing request not found.',
            ], 404);
        }

        if ($session->expires_at->isPast()) {
            $session->markExpired();
            return response()->json([
                'message' => 'Pairing request not found.',
            ], 404);
        }

        return response()->json([
            'status' => $session->status,
        ]);
    }

    /**
     * @return array{0: CliToken, 1: string, 2: bool}
     */
    private function issueSessionToken(CliPairingSession $session, User $user, ?Team $team, Carbon $expiresAt): array
    {
        for ($attempt = 0; $attempt < CliToken::MAX_GENERATION_ATTEMPTS; $attempt++) {
            $plainToken = Str::random(40);
            $token = $session->issuedToken()->first();
            $wasCreated = $token === null;

            if ($token === null) {
                $token = new CliToken();
                $token->type = CliToken::TYPE_CLI_SESSION;
                $token->name = $session->device_label;
                $token->scopes = $session->scopes ?? ['translations:write'];
                $token->owner()->associate($user);
                $token->pairingSession()->associate($session);
            }

            $token->token_hash = hash('sha256', $plainToken);
            $token->secret_suffix = (string) Str::upper(Str::substr($plainToken, -6));

            if ($team === null) {
                $token->team()->dissociate();
            } else {
                $token->team()->associate($team);
            }

            $token->project()->dissociate();
            $token->expires_at = $expiresAt;

            try {
                $token->save();

                return [$token, $plainToken, $wasCreated];
            } catch (QueryException $exception) {
                if (! CliToken::isTokenHashCollision($exception)) {
                    throw $exception;
                }
            }
        }

        throw new CliTokenGenerationFailedException(CliToken::MAX_GENERATION_ATTEMPTS);
    }
}

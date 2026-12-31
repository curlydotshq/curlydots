<?php

namespace App\Modules\CliAuth\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Enums\CliTokenActivityEvent;
use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\User;
use App\Modules\CliAuth\Data\CliTokenData;
use App\Modules\CliAuth\Data\CliTokenIndexResponseData;
use App\Modules\CliAuth\Data\CliTokenMessageResponseData;
use App\Modules\CliAuth\Data\CliTokenStoreResponseData;
use App\Modules\CliAuth\Data\CliTokenTeamData;
use App\Modules\CliAuth\Data\PaginationMetaData;
use App\Modules\CliAuth\Exceptions\CliTokenGenerationFailedException;
use App\Modules\CliAuth\Models\CliToken;
use App\Modules\CliAuth\Requests\GenerateApiTokenRequest;
use App\Modules\CliAuth\Services\CliTokenActivityService;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class ApiTokenController extends Controller
{
    public function index(Request $request): CliTokenIndexResponseData
    {
        $user = $request->user();
        $memberTeamIds = $user->teams()->pluck('teams.id');
        $adminTeamIds = $user->teams()
            ->wherePivotIn('role', [TeamRole::Admin->value, TeamRole::Owner->value])
            ->pluck('teams.id');

        $perPage = (int) $request->query('per_page', 15);
        $perPage = max(1, min(50, $perPage));

        $tokensPaginator = CliToken::query()
            ->select('cli_tokens.*')
            ->leftJoin('projects', 'cli_tokens.project_id', '=', 'projects.id')
            ->where('cli_tokens.type', CliToken::TYPE_API_TOKEN)
            ->where(function ($query) use ($user, $memberTeamIds, $adminTeamIds) {
                // Only show api tokens where the user has created it and still
                // belongs to its team, or is an admin/owner of the token's team.
                $query->where(fn ($query) => $query
                    ->where('cli_tokens.user_id', $user->id)
                    ->where(fn ($query) => $query
                        ->whereIn('cli_tokens.team_id', $memberTeamIds)
                        ->orWhereIn('projects.team_id', $memberTeamIds)
                        ->orWhere(fn ($query) => $query
                            ->whereNull('cli_tokens.team_id')
                            ->whereNull('cli_tokens.project_id'))))
                    ->orWhereIn('cli_tokens.team_id', $adminTeamIds)
                    ->orWhereIn('projects.team_id', $adminTeamIds);
            })
            ->with(['team:id,public_id,name', 'project:id,public_id,name,team_id', 'owner:id,name'])
            ->orderBy('cli_tokens.created_at', 'desc')
            ->paginate($perPage)
            ->withQueryString();

        $tokens = $tokensPaginator->getCollection()
            ->map(static fn (CliToken $token): CliTokenData => CliTokenData::fromModel($token))
            ->values()
            ->all();

        return new CliTokenIndexResponseData(
            data: $tokens,
            meta: new PaginationMetaData(
                current_page: $tokensPaginator->currentPage(),
                last_page: $tokensPaginator->lastPage(),
                per_page: $tokensPaginator->perPage(),
                total: $tokensPaginator->total(),
            ),
        );
    }

    public function store(GenerateApiTokenRequest $request): CliTokenStoreResponseData|JsonResponse
    {
        $validated = $request->validated();
        $user = $request->user();

        $team = Team::query()->where('public_id', $validated['team_id'])->first();

        if (! $team) {
            return response()->json([
                'message' => 'Team not found.',
            ], 404);
        }

        if (! $user->teams()->where('teams.id', $team->id)->exists()) {
            return response()->json([
                'message' => 'You do not have access to this team.',
            ], 403);
        }

        /** @var array{token: CliToken, plainToken: string} $issuedToken */
        $issuedToken = DB::transaction(function () use ($request, $validated, $user, $team): array {
            [$token, $plainToken] = $this->createApiToken((string) $validated['name'], $user, $team);

            CliTokenActivityService::log($request, $token, CliTokenActivityEvent::Created, [
                'secret_suffix' => $token->secret_suffix,
            ]);

            return [
                'token' => $token,
                'plainToken' => $plainToken,
            ];
        });

        return new CliTokenStoreResponseData(
            token: $issuedToken['plainToken'],
            token_id: $issuedToken['token']->public_id,
            name: $issuedToken['token']->name,
            team: new CliTokenTeamData(
                id: $team->public_id,
                name: $team->name,
            ),
            secret_suffix: $issuedToken['token']->secret_suffix,
            created_at: $issuedToken['token']->created_at->toIso8601String(),
        );
    }

    /**
     * @return array{0: CliToken, 1: string}
     */
    private function createApiToken(string $name, User $user, Team $team): array
    {
        for ($attempt = 0; $attempt < CliToken::MAX_GENERATION_ATTEMPTS; $attempt++) {
            $plainToken = 'sk-'.Str::random(40);
            $token = new CliToken();
            $token->type = CliToken::TYPE_API_TOKEN;
            $token->name = $name;
            $token->scopes = ['translations:write'];
            $token->token_hash = hash('sha256', $plainToken);
            $token->secret_suffix = (string) Str::upper(Str::substr($plainToken, -6));
            $token->user_id = $user->id;
            $token->team()->associate($team);
            $token->project()->dissociate();
            $token->expires_at = null;

            try {
                $token->save();

                return [$token, $plainToken];
            } catch (QueryException $exception) {
                if (! CliToken::isTokenHashCollision($exception)) {
                    throw $exception;
                }
            }
        }

        throw new CliTokenGenerationFailedException(CliToken::MAX_GENERATION_ATTEMPTS);
    }

    public function revoke(Request $request, CliToken $token): CliTokenMessageResponseData
    {
        Gate::authorize('update', $token);

        DB::transaction(function () use ($request, $token): void {
            $token->update(['deactivated_at' => now()]);
            CliTokenActivityService::log($request, $token, CliTokenActivityEvent::Deactivated);
        });

        return new CliTokenMessageResponseData(message: 'Token deactivated successfully');
    }

    public function reactivate(Request $request, CliToken $token): CliTokenMessageResponseData
    {
        Gate::authorize('reactivate', $token);

        DB::transaction(function () use ($request, $token): void {
            $token->update(['deactivated_at' => null]);
            CliTokenActivityService::log($request, $token, CliTokenActivityEvent::Activated);
        });

        return new CliTokenMessageResponseData(message: 'Token activated successfully');
    }

    public function destroy(Request $request, CliToken $token): CliTokenMessageResponseData
    {
        Gate::authorize('delete', $token);

        DB::transaction(function () use ($request, $token): void {
            CliTokenActivityService::log($request, $token, CliTokenActivityEvent::Deleted, [
                'secret_suffix' => $token->secret_suffix,
            ]);
            $token->delete();
        });

        return new CliTokenMessageResponseData(message: 'Token deleted successfully');
    }
}

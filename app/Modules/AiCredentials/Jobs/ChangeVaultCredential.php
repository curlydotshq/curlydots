<?php

namespace App\Modules\AiCredentials\Jobs;

use App\Models\Team;
use App\Models\User;
use App\Modules\AiCredentials\Contracts\TeamKeyEntitlement;
use App\Modules\AiCredentials\Enums\AiKeyProvider;
use App\Modules\AiCredentials\Enums\TeamAiProviderKeyStatus;
use App\Modules\AiCredentials\Exceptions\KeyVaultUnavailableException;
use App\Modules\AiCredentials\Models\TeamAiProviderKey;
use App\Modules\AiCredentials\Services\KeyDeployment;
use App\Modules\AiCredentials\Services\PrivateVaultClient;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Throwable;

final class ChangeVaultCredential implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    private const STALE_MINUTES = 15;

    public int $tries = 8;

    public int $timeout = 25;

    /** @var list<int> */
    public array $backoff = [2, 5, 10, 30, 60, 120, 300];

    public function __construct(
        private readonly int $teamId,
        private readonly string $id,
        private readonly bool $recovery = false,
    ) {
        $this->onQueue(KeyDeployment::workerQueue());
    }

    public static function enqueue(Team $team, User $actor, ?AiKeyProvider $provider = null, ?string $envelope = null): void
    {
        $queue = KeyDeployment::workerQueue();
        abort_unless($queue && KeyDeployment::isDedicatedQueue($queue) && in_array(config('queue.connections.'.config('queue.default').'.driver'), ['redis', 'database'], true), 503);
        $accepted = $team->getConnection()->transaction(function () use ($team, $actor, $provider, $envelope): bool {
            Team::query()->lockForUpdate()->findOrFail($team->id);
            $ops = $team->getConnection()->table('team_vault_operations');
            $op = (clone $ops)->where('team_id', $team->id)->first();
            if ($op && $op->encrypted_request !== null) {
                if ($op->status === 'failed' || $op->created_at < now()->subMinutes(self::STALE_MINUTES)->toDateTimeString()) {
                    $ops->where('team_id', $team->id)->update(['status' => 'recovering', 'created_at' => now()]);
                    self::dispatch($team->id, $op->operation_id, true)->beforeCommit();
                }

                return false;
            }

            $stored = $team->aiProviderKey()->first();
            $id = (string) Str::ulid();
            $payload = [
                'team_id' => (string) $team->id,
                'id' => $id,
                'provider' => ($provider ?? $stored?->provider)?->value,
                'previous' => $stored->version ?? '',
                'action' => $provider ? 'store' : 'remove',
                'envelope' => $envelope ?? '',
            ];
            $ops->updateOrInsert(['team_id' => $team->id], [
                'operation_id' => $id,
                'status' => 'pending',
                'encrypted_request' => Crypt::encryptString(json_encode([$actor->id, $payload], JSON_THROW_ON_ERROR)),
                'created_at' => now(),
            ]);
            self::dispatch($team->id, $id)->beforeCommit();

            return true;
        });
        abort_unless($accepted, 409, 'A previous key change is being checked. Reload before trying again.');
    }

    /** @return array{id: string, status: string}|null */
    public static function latest(Team $team): ?array
    {
        $op = $team->getConnection()->table('team_vault_operations')->where('team_id', $team->id)->first();

        return $op ? ['id' => $op->operation_id, 'status' => $op->status === 'recovering' ? 'pending' : $op->status] : null;
    }

    /** A lost response is not proof that the vault rolled back. Keep the exact request until reconciled. */
    public function failed(?Throwable $exception): void
    {
        $changed = (new Team)->getConnection()->table('team_vault_operations')
            ->where('team_id', $this->teamId)->where('operation_id', $this->id)
            ->where('status', $this->recovery ? 'recovering' : 'pending')->update(['status' => 'failed']);
        if ($changed && ! $this->recovery) {
            self::dispatch($this->teamId, $this->id, true);
        }
    }

    public function handle(PrivateVaultClient $vault, KeyDeployment $deployment, TeamKeyEntitlement $entitlement): void
    {
        if (! config('ai_credentials.vault.enabled') || $deployment->role() !== KeyDeployment::ROLE_WORKER || $this->queue !== KeyDeployment::workerQueue()) {
            throw new KeyVaultUnavailableException('Private vault worker required.');
        }

        (new Team)->getConnection()->transaction(function () use ($vault, $deployment, $entitlement): void {
            $team = Team::query()->lockForUpdate()->find($this->teamId);
            $ops = (new Team)->getConnection()->table('team_vault_operations')->where('team_id', $this->teamId)->where('operation_id', $this->id);
            $op = (clone $ops)->whereIn('status', $this->recovery ? ['recovering', 'failed'] : ['pending'])->first();
            if (! $team || ! $op || ! $op->encrypted_request) {
                return;
            }

            [$actorId, $payload] = json_decode(Crypt::decryptString($op->encrypted_request), true, flags: JSON_THROW_ON_ERROR);
            if (! is_int($actorId) || $payload['team_id'] !== (string) $team->id || $payload['id'] !== $this->id) {
                throw new KeyVaultUnavailableException('Invalid vault request.');
            }
            $actor = User::query()->find($actorId);
            $stored = TeamAiProviderKey::query()->where('team_id', $team->id)->first();
            $status = 'forbidden';
            if ($stored?->encrypted_key === null && ($stored->version ?? '') === $payload['previous']) {
                $remove = $payload['action'] === 'remove';
                $allowed = ! $this->recovery && $op->created_at >= now()->subMinutes(self::STALE_MINUTES)->toDateTimeString()
                    && $actor && $team->isOwnedBy($actor)
                    && ($remove || ($entitlement->allows($team) && $deployment->canUseKeys()));
                $payload['replay_only'] = ! $allowed;
                $status = $remove && ! $stored ? ($allowed ? 'succeeded' : 'forbidden')
                    : $this->apply($vault, $team, $stored, $actor, $payload);
            }
            $ops->update(['status' => $status, 'encrypted_request' => null]);
        });
    }

    /** @param array<string, mixed> $payload */
    private function apply(PrivateVaultClient $vault, Team $team, ?TeamAiProviderKey $stored, ?User $actor, array $payload): string
    {
        $receipt = $vault->mutate($payload);
        if (in_array($receipt['status'], ['rejected', 'forbidden', 'failed'], true)) {
            return $receipt['status'];
        }
        $store = $payload['action'] === 'store';
        if ($receipt['status'] !== 'succeeded' || ($store && (! is_string($receipt['hint'] ?? null) || ! preg_match('/\A[!-~]{4}\z/', $receipt['hint'])))) {
            throw new KeyVaultUnavailableException('Invalid vault receipt.');
        }
        $stored?->delete();
        if ($store) {
            $key = new TeamAiProviderKey([
                'team_id' => $team->id,
                'created_by_user_id' => $actor?->id,
                'provider' => $payload['provider'],
                'model' => $stored?->modelFor(AiKeyProvider::from($payload['provider'])),
                'key_hint' => $receipt['hint'],
                'verified_at' => now(),
                'status' => TeamAiProviderKeyStatus::Active,
            ]);
            $key->version = $this->id;
            $key->save();
        }

        return 'succeeded';
    }
}

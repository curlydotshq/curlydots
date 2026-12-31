<?php

namespace App\Modules\AiCredentials\Models;

use App\Models\Team;
use App\Models\User;
use App\Modules\AiCredentials\Enums\AiKeyProvider;
use App\Modules\AiCredentials\Enums\TeamAiProviderKeyStatus;
use Database\Factories\TeamAiProviderKeyFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A team's own AI provider key. A team has at most one, and its AI requests then run
 * on that provider with that key.
 *
 * encrypted_key is ciphertext only (TeamKeyCipher). There is deliberately no cast or
 * accessor that decrypts it, so no model instance ever holds the key itself; only
 * TeamAiKeyVault::reveal() returns it. key_hint is the last characters of the key,
 * shown so people can tell keys apart. version names this stored key without
 * revealing anything about it; work that started with a key remembers the version,
 * so a replacement key is never mistaken for the key the work began with.
 *
 * @property int $id
 * @property int $team_id
 * @property string $version
 * @property AiKeyProvider $provider
 * @property string|null $model The team's choice for all its AI requests; null for the default.
 * @property string|null $encrypted_key Null for a private vault reference.
 * @property string $key_hint
 * @property TeamAiProviderKeyStatus $status
 * @property int|null $created_by_user_id
 * @property Carbon|null $verified_at
 * @property Carbon|null $last_used_at
 * @property Carbon|null $rejected_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Team $team
 * @property-read User|null $createdBy
 */
class TeamAiProviderKey extends Model
{
    /**
     * @use HasFactory<TeamAiProviderKeyFactory>
     */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'team_id',
        'provider',
        'model',
        'encrypted_key',
        'key_hint',
        'status',
        'created_by_user_id',
        'verified_at',
        'last_used_at',
        'rejected_at',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'encrypted_key',
    ];

    protected static function newFactory(): TeamAiProviderKeyFactory
    {
        return TeamAiProviderKeyFactory::new();
    }

    protected static function booted(): void
    {
        static::creating(function (self $key): void {
            $key->version ??= (string) Str::ulid();
        });
    }

    /**
     * @return BelongsTo<Team, $this>
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /**
     * What the ciphertext is bound to. A ciphertext copied to another team's row, or
     * a row whose provider was changed, no longer decrypts.
     */
    public function encryptionContext(): string
    {
        return self::encryptionContextFor($this->team_id, $this->provider);
    }

    public static function encryptionContextFor(int $teamId, AiKeyProvider $provider): string
    {
        return sprintf('team:%d|provider:%s', $teamId, $provider->value);
    }

    /**
     * The model a replacement key keeps: replacing a key does not change the team's
     * choice, unless the new key belongs to another provider.
     */
    public function modelFor(AiKeyProvider $provider): ?string
    {
        return $this->provider === $provider ? $this->model : null;
    }

    public function isUsable(): bool
    {
        return $this->status === TeamAiProviderKeyStatus::Active;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'provider' => AiKeyProvider::class,
            'status' => TeamAiProviderKeyStatus::class,
            'verified_at' => 'datetime',
            'last_used_at' => 'datetime',
            'rejected_at' => 'datetime',
        ];
    }
}

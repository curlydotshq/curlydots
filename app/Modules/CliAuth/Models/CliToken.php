<?php

namespace App\Modules\CliAuth\Models;

use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use App\Traits\HasPublicId;
use Database\Factories\CliTokenFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;

/**
 * @mixin IdeHelperCliToken
 */
#[UseFactory(CliTokenFactory::class)]
class CliToken extends Model
{
    /**
     * @use HasFactory<CliTokenFactory>
     * @use HasPublicId<CliToken>
     */
    use HasFactory, HasPublicId;

    public const TYPE_CLI_SESSION = 'cli_session';
    public const TYPE_API_TOKEN = 'api_token';
    public const MAX_GENERATION_ATTEMPTS = 10;

    public const DEFAULT_EXPIRATION_DAYS = 30;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'public_id',
        'type',
        'name',
        'scopes',
        'token_hash',
        'secret_suffix',
        'refresh_token_hash',
        'refresh_secret_suffix',
        'user_id',
        'team_id',
        'project_id',
        'issued_via_pairing_id',
        'automation_meta',
        'last_used_at',
        'expires_at',
        'deactivated_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'scopes' => 'array',
            'automation_meta' => 'array',
            'last_used_at' => 'datetime',
            'expires_at' => 'datetime',
            'deactivated_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * @return BelongsTo<CliPairingSession, $this>
     */
    public function pairingSession(): BelongsTo
    {
        return $this->belongsTo(CliPairingSession::class, 'issued_via_pairing_id');
    }

    /**
     * @return HasMany<CliTokenActivity, $this>
     */
    public function activities(): HasMany
    {
        return $this->hasMany(CliTokenActivity::class);
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * @return BelongsTo<Team, $this>
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /**
     * The team whose data the token reaches, or null for tokens that follow their owner's memberships.
     */
    public function scopedTeam(): ?Team
    {
        return $this->project_id !== null ? $this->project?->team : $this->team;
    }

    /**
     * Whether the owner still belongs to the token's team. Tokens without an owner or a team have no membership to lose.
     */
    public function ownerHasTeamAccess(): bool
    {
        $team = $this->scopedTeam();

        return $this->owner === null || $team === null || $team->hasMember($this->owner);
    }

    public static function isTokenHashCollision(QueryException $exception): bool
    {
        $sqlState = (string) ($exception->errorInfo[0] ?? '');

        if (! in_array($sqlState, ['23000', '23505'], true)) {
            return false;
        }

        $message = Str::lower($exception->getMessage());

        return str_contains($message, 'cli_tokens_token_hash_unique')
            || str_contains($message, 'token_hash');
    }
}

<?php

namespace App\Modules\CliAuth\Models;

use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use App\Modules\CliAuth\Models\CliToken;
use App\Traits\HasPublicId;
use Database\Factories\CliPairingSessionFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * @mixin IdeHelperCliPairingSession
 */
#[UseFactory(CliPairingSessionFactory::class)]
class CliPairingSession extends Model
{
    /**
     * @use HasFactory<CliPairingSessionFactory>
     * @use HasPublicId<CliPairingSession>
     */
    use HasFactory, HasPublicId;

    public const STATUS_PENDING = 'pending';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_DENIED = 'denied';
    public const STATUS_EXPIRED = 'expired';

    public const EXPIRATION_MINUTES = 5;
    public const PAIRING_CODE_LENGTH = 12;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'public_id',
        'pairing_code_hash',
        'poll_token_hash',
        'device_label',
        'fingerprint_hash',
        'cli_version',
        'status',
        'scopes',
        'user_id',
        'team_id',
        'project_id',
        'expires_at',
        'approved_at',
        'denied_at',
        'denied_reason',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'scopes' => 'array',
            'expires_at' => 'datetime',
            'approved_at' => 'datetime',
            'denied_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Team, $this>
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * @return HasOne<CliToken, $this>
     */
    public function issuedToken(): HasOne
    {
        return $this->hasOne(CliToken::class, 'issued_via_pairing_id');
    }

    public function markApproved(): void
    {
        $this->status = self::STATUS_APPROVED;
        $this->approved_at = now();
        $this->save();
    }

    public function markDenied(?string $reason = null): void
    {
        $this->status = self::STATUS_DENIED;
        $this->denied_at = now();
        $this->denied_reason = $reason;
        $this->save();
    }

    public function markExpired(): void
    {
        $this->status = self::STATUS_EXPIRED;
        $this->save();
    }

    // Implemented to make a deterministic (not salted) hash we can query directly.
    // That is why the code length is 12 characters to compensate for non salted hashing.
    public static function hash(string $value): string
    {
        return hash_hmac('sha256', $value, (string) config('app.key'));
    }

    public static function pairingCodeHash(string $code): string
    {
        return self::hash($code);
    }

    public static function pollTokenHash(string $token): string
    {
        return self::hash($token);
    }

    /**
     * @return list<string>
     */
    public static function statusOptions(): array
    {
        return [
            self::STATUS_PENDING,
            self::STATUS_APPROVED,
            self::STATUS_DENIED,
            self::STATUS_EXPIRED,
        ];
    }
}

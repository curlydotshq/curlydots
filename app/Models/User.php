<?php

namespace App\Models;

use App\Modules\Auth\Models\SocialAccount;
use App\Modules\Teams\Models\TeamInvitation;
use App\Traits\HasPublicId;
// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Sanctum\HasApiTokens;

/**
 * @mixin IdeHelperUser
 */
class User extends Authenticatable
{
    /**
     * @use HasFactory<\Database\Factories\UserFactory>
     * @use HasPublicId<User>
     */
    use HasApiTokens, HasFactory, HasPublicId, Notifiable, TwoFactorAuthenticatable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'two_factor_confirmed_at' => 'datetime',
            'is_superadmin' => 'boolean',
            'translation_qa_emails' => 'boolean',
            'translation_qa_emails_enabled_at' => 'datetime',
            'translation_qa_emailed_at' => 'datetime',
        ];
    }

    /**
     * Change the email address and drop its verification in one statement, so that a
     * verification of the old address in a parallel request cannot carry over.
     */
    public function changeEmail(string $email): void
    {
        if ($this->email === $email) {
            return;
        }

        $changes = ['email' => $email, 'email_verified_at' => null];
        static::query()->whereKey($this->getKey())->update($changes);
        $this->forceFill($changes)->syncOriginalAttributes(array_keys($changes));
    }

    /**
     * Refuse the verification when a parallel request has changed the address since this
     * user was loaded.
     */
    public function markEmailAsVerified(): bool
    {
        return DB::transaction(function (): bool {
            $currentUser = static::query()->whereKey($this->getKey())->lockForUpdate()->first();

            return $currentUser?->email === $this->email
                && $this->forceFill(['email_verified_at' => $this->freshTimestamp()])->save();
        });
    }

    /**
     * Whether the user holds the global superadmin flag. Missing or unloaded
     * attributes count as not privileged.
     */
    public function isSuperadmin(): bool
    {
        return array_key_exists('is_superadmin', $this->attributes)
            && $this->getAttribute('is_superadmin') === true;
    }

    /**
     * Google and GitHub identities the user can sign in with.
     *
     * @return HasMany<SocialAccount, $this>
     */
    public function socialAccounts(): HasMany
    {
        return $this->hasMany(SocialAccount::class);
    }

    /**
     * Get the teams that the user belongs to.
     *
     * @return BelongsToMany<Team, $this>
     */
    public function teams(): BelongsToMany
    {
        return $this->belongsToMany(Team::class)
            ->withPivot('role')
            ->withTimestamps();
    }

    /**
     * Query projects this user can access through team membership.
     *
     * @return Builder<Project>
     */
    public function accessibleProjects(): Builder
    {
        return Project::query()
            ->select('projects.*')
            ->join('team_user', 'team_user.team_id', '=', 'projects.team_id')
            ->where('team_user.user_id', $this->id)
            ->distinct();
    }

    /**
     * Invitations sent by the user as team owner.
     *
     * @return HasMany<TeamInvitation, $this>
     */
    public function sentInvitations(): HasMany
    {
        return $this->hasMany(TeamInvitation::class, 'inviter_id');
    }
}

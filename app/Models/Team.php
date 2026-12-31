<?php

namespace App\Models;

use App\Enums\TeamRole;
use App\Modules\Billing\Models\CreditTransaction;
use App\Modules\AiCredentials\Models\TeamAiProviderKey;
use App\Modules\Teams\Models\TeamInvitation;
use App\Traits\HasPublicId;
use Database\Factories\TeamFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Laravel\Cashier\Billable;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * @mixin IdeHelperTeam
 */
class Team extends Model
{
    /**
     * @use HasFactory<TeamFactory>
     * @use HasPublicId<Team>
     */
    use Billable, HasFactory, HasPublicId;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'slug',
    ];

    /**
     * Get the users that belong to the team.
     *
     * @return BelongsToMany<User, $this>
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)
            ->withPivot('role')
            ->withTimestamps();
    }

    /**
     * Get the projects for the team.
     *
     * @return HasMany<Project, $this>
     */
    public function projects(): HasMany
    {
        return $this->hasMany(Project::class);
    }

    /**
     * Get the pending invitations for the team.
     *
     * @return HasMany<TeamInvitation, $this>
     */
    public function invitations(): HasMany
    {
        return $this->hasMany(TeamInvitation::class);
    }

    /**
     * Get the AI credit added to the team's balance.
     *
     * @return HasMany<CreditTransaction, $this>
     */
    public function creditTransactions(): HasMany
    {
        return $this->hasMany(CreditTransaction::class);
    }

    /**
     * A business that gave its company name is known to Stripe by it.
     */
    public function stripeName(): ?string
    {
        return $this->billing_company_name ?? $this->name;
    }

    /**
     * The team owner's address receives Stripe receipts and invoices.
     */
    public function stripeEmail(): ?string
    {
        $email = $this->users()->wherePivot('role', 'owner')->orderBy('team_user.created_at')->value('email');

        return is_string($email) ? $email : null;
    }

    /**
     * Get the team's own AI provider key, if it brought one.
     *
     * @return HasOne<TeamAiProviderKey, $this>
     */
    public function aiProviderKey(): HasOne
    {
        return $this->hasOne(TeamAiProviderKey::class);
    }

    /**
     * Check if the given user is the owner of this team.
     */
    public function isOwnedBy(User $user): bool
    {
        return $this->users()
            ->wherePivot('role', 'owner')
            ->where('users.id', $user->id)
            ->exists();
    }

    /**
     * Check if the given user is an owner or admin of this team.
     */
    public function isAdminOrOwner(User $user): bool
    {
        return $this->users()
            ->wherePivotIn('role', [TeamRole::Owner->value, TeamRole::Admin->value])
            ->where('users.id', $user->id)
            ->exists();
    }

    /**
     * Check if the given user is a member of this team.
     */
    public function hasMember(User $user): bool
    {
        return $this->users()
            ->where('users.id', $user->id)
            ->exists();
    }
}

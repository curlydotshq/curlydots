<?php

namespace App\Models;

use App\Modules\Translations\Models\TranslationKey;
use App\Traits\HasPublicId;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @mixin IdeHelperProject
 */
class Project extends Model
{
    /**
     * @use HasFactory<\Database\Factories\ProjectFactory>
     * @use HasPublicId<Project>
     */
    use HasFactory, HasPublicId;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'team_id',
        'name',
        'slug',
    ];

    /**
     * Get the team that owns the project.
     *
     * @return BelongsTo<Team, $this>
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /**
     * Get the translation keys for the project.
     *
     * @return HasMany<TranslationKey, $this>
     */
    public function translationKeys(): HasMany
    {
        return $this->hasMany(TranslationKey::class);
    }

    /**
     * Get the settings for the project.
     *
     * @return HasMany<ProjectSetting, $this>
     */
    public function settings(): HasMany
    {
        return $this->hasMany(ProjectSetting::class);
    }
}

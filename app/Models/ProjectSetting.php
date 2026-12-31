<?php

namespace App\Models;

use App\Traits\HasPublicId;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @mixin IdeHelperProjectSetting
 */
class ProjectSetting extends Model
{
    /**
     * @use HasFactory<\Database\Factories\ProjectSettingFactory>
     * @use HasPublicId<ProjectSetting>
     */
    use HasFactory, HasPublicId;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'project_id',
        'setting_key',
        'setting_value',
    ];

    /**
     * Get the project that owns the setting.
     *
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}

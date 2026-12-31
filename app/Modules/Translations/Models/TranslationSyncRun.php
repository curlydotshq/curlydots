<?php

namespace App\Modules\Translations\Models;

use App\Models\Project;
use App\Traits\HasPublicId;
use Database\Factories\TranslationSyncRunFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @mixin IdeHelperTranslationSyncRun
 *
 * @property Carbon|null $completed_at
 * @property Carbon|null $failed_at
 */
class TranslationSyncRun extends Model
{
    /**
     * @use HasFactory<TranslationSyncRunFactory>
     * @use HasPublicId<TranslationSyncRun>
     */
    use HasFactory, HasPublicId;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'project_id',
        'idempotency_key',
        'request_hash',
        'source',
        'status',
        'pending_batch_jobs',
        'imported_keys_count',
        'changed_keys_count',
        'queued_batches_count',
        'automatic_pr_creation',
        'github_repository',
        'github_base_branch',
        'pr_output_transformer',
        'pull_request_status',
        'pull_request_url',
        'failure_reason',
        'completed_at',
        'failed_at',
    ];

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * @return HasMany<GithubWebhookDelivery, $this>
     */
    public function webhookDeliveries(): HasMany
    {
        return $this->hasMany(GithubWebhookDelivery::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'completed_at' => 'datetime',
            'failed_at' => 'datetime',
        ];
    }

    protected static function newFactory(): TranslationSyncRunFactory
    {
        return TranslationSyncRunFactory::new();
    }
}

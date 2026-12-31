<?php

namespace App\Modules\Translations\Models;

use App\Models\Project;
use App\Traits\HasPublicId;
use Database\Factories\GithubWebhookDeliveryFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Records incoming GitHub webhook deliveries matched to a project together with the
 * subsequent CLI sandbox sync status so project members can diagnose misconfigured
 * secrets, branch mismatches, and failed checkouts without inspecting server logs.
 *
 * @property int $id
 * @property string $public_id
 * @property int $project_id
 * @property int|null $translation_sync_run_id
 * @property string|null $delivery_id
 * @property string $event
 * @property string $repository
 * @property string|null $ref
 * @property string|null $branch
 * @property string|null $commit_sha
 * @property string $receipt_status
 * @property string|null $cli_sync_status
 * @property string|null $reason_code
 * @property string|null $message
 * @property int $http_status
 * @property Carbon $received_at
 * @property Carbon|null $completed_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class GithubWebhookDelivery extends Model
{
    /**
     * @use HasFactory<GithubWebhookDeliveryFactory>
     * @use HasPublicId<GithubWebhookDelivery>
     */
    use HasFactory, HasPublicId, MassPrunable;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'project_id',
        'translation_sync_run_id',
        'delivery_id',
        'event',
        'repository',
        'ref',
        'branch',
        'commit_sha',
        'receipt_status',
        'cli_sync_status',
        'reason_code',
        'message',
        'http_status',
        'received_at',
        'completed_at',
    ];

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * @return BelongsTo<TranslationSyncRun, $this>
     */
    public function translationSyncRun(): BelongsTo
    {
        return $this->belongsTo(TranslationSyncRun::class);
    }

    /**
     * @return Builder<self>
     */
    public function prunable(): Builder
    {
        return self::query()->where('received_at', '<', now()->subDays(30));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'http_status' => 'integer',
            'received_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    protected static function newFactory(): GithubWebhookDeliveryFactory
    {
        return GithubWebhookDeliveryFactory::new();
    }
}

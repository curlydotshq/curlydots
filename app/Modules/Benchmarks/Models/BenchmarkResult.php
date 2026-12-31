<?php

namespace App\Modules\Benchmarks\Models;

use App\Models\User;
use App\Modules\Benchmarks\Enums\BenchmarkResultStatus;
use App\Traits\HasPublicId;
use Database\Factories\BenchmarkResultFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Model judgments (auto_*) and human reviews are stored separately. Human reviews
 * are append-only; the latest decision supersedes the auto verdict for display.
 *
 * @phpstan-type BenchmarkHumanReview array{
 *     id: string,
 *     decision: string,
 *     preference_only: bool,
 *     notes: string|null,
 *     reviewer_id: string|null,
 *     reviewer_name: string|null,
 *     created_at: string,
 *     approved_reference: array{reference_id: string, text: string, dataset_version: int}|null
 * }
 *
 * @property int $id
 * @property string $public_id
 * @property int $benchmark_run_id
 * @property int|null $benchmark_case_id
 * @property int $position
 * @property string $direction
 * @property array<string, mixed> $case_snapshot
 * @property BenchmarkResultStatus $status
 * @property string|null $failure_stage
 * @property string|null $error_message
 * @property int $attempts
 * @property Carbon|null $claimed_at
 * @property string|null $final_translation
 * @property array<int, array<string, mixed>> $stage_outputs
 * @property array<string, mixed>|null $judge_output
 * @property string|null $auto_verdict
 * @property list<array{category: string, severity: string, span: string, explanation: string, source: string}>|null $auto_errors
 * @property int|null $pipeline_prompt_tokens
 * @property int|null $pipeline_completion_tokens
 * @property string|null $pipeline_cost
 * @property int|null $pipeline_latency_ms
 * @property int|null $judge_prompt_tokens
 * @property int|null $judge_completion_tokens
 * @property string|null $judge_cost
 * @property int|null $judge_latency_ms
 * @property list<BenchmarkHumanReview> $human_reviews
 * @property string|null $human_verdict
 * @property int|null $reviewed_by_user_id
 * @property Carbon|null $reviewed_at
 */
class BenchmarkResult extends Model
{
    public const FAILURE_STAGE_EXECUTION = 'execution';

    public const FAILURE_STAGE_JUDGE = 'judge';

    /**
     * @use HasFactory<BenchmarkResultFactory>
     * @use HasPublicId<BenchmarkResult>
     */
    use HasFactory, HasPublicId;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'benchmark_run_id',
        'benchmark_case_id',
        'position',
        'direction',
        'case_snapshot',
        'status',
        'failure_stage',
        'error_message',
        'attempts',
        'claimed_at',
        'final_translation',
        'stage_outputs',
        'judge_output',
        'auto_verdict',
        'auto_errors',
        'pipeline_prompt_tokens',
        'pipeline_completion_tokens',
        'pipeline_cost',
        'pipeline_latency_ms',
        'judge_prompt_tokens',
        'judge_completion_tokens',
        'judge_cost',
        'judge_latency_ms',
        'human_reviews',
        'human_verdict',
        'reviewed_by_user_id',
        'reviewed_at',
    ];

    protected static function newFactory(): BenchmarkResultFactory
    {
        return BenchmarkResultFactory::new();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => BenchmarkResultStatus::class,
            'position' => 'integer',
            'attempts' => 'integer',
            'case_snapshot' => 'array',
            'stage_outputs' => 'array',
            'judge_output' => 'array',
            'auto_errors' => 'array',
            'human_reviews' => 'array',
            'claimed_at' => 'datetime',
            'reviewed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<BenchmarkRun, $this>
     */
    public function run(): BelongsTo
    {
        return $this->belongsTo(BenchmarkRun::class, 'benchmark_run_id');
    }

    /**
     * @return BelongsTo<BenchmarkCase, $this>
     */
    public function benchmarkCase(): BelongsTo
    {
        return $this->belongsTo(BenchmarkCase::class, 'benchmark_case_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_user_id');
    }

    /**
     * The human decision supersedes the provisional model verdict when present.
     */
    public function effectiveVerdict(): ?string
    {
        return $this->human_verdict ?? ($this->status === BenchmarkResultStatus::Completed ? $this->auto_verdict : null);
    }

    public function isReviewed(): bool
    {
        return $this->human_verdict !== null;
    }
}

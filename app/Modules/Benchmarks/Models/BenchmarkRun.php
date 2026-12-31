<?php

namespace App\Modules\Benchmarks\Models;

use App\Models\Team;
use App\Models\User;
use App\Modules\Benchmarks\Enums\BenchmarkRunStatus;
use App\Traits\HasPublicId;
use Database\Factories\BenchmarkRunFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Runs freeze every input (cases, references, pipeline, judge, rubric) at creation
 * so later dataset or pipeline edits never change historical inputs or scores.
 *
 * @property int $id
 * @property string $public_id
 * @property int $team_id
 * @property int|null $benchmark_dataset_id
 * @property int|null $benchmark_pipeline_id
 * @property int|null $created_by_user_id
 * @property BenchmarkRunStatus $status
 * @property string $split
 * @property string $direction
 * @property int $max_cases
 * @property int $case_count
 * @property int $dataset_version
 * @property string $case_fingerprint
 * @property string $judge_fingerprint
 * @property array{id: string, name: string, version: int, source_url?: string|null, license?: string|null, provenance?: string|null} $dataset_snapshot
 * @property array{id: string, name: string, version: int, stages: list<array<string, mixed>>, system_prompts?: array<string, string>} $pipeline_snapshot
 * @property array{provider: string, model: string, input_price_per_million: float|null, output_price_per_million: float|null, rubric_version: string, rubric_hash: string, system_prompt?: string, schema_name?: string, schema?: array<string, mixed>} $judge_snapshot
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property Carbon $created_at
 */
class BenchmarkRun extends Model
{
    /**
     * @use HasFactory<BenchmarkRunFactory>
     * @use HasPublicId<BenchmarkRun>
     */
    use HasFactory, HasPublicId;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'team_id',
        'benchmark_dataset_id',
        'benchmark_pipeline_id',
        'created_by_user_id',
        'status',
        'split',
        'direction',
        'max_cases',
        'case_count',
        'dataset_version',
        'case_fingerprint',
        'judge_fingerprint',
        'dataset_snapshot',
        'pipeline_snapshot',
        'judge_snapshot',
        'started_at',
        'finished_at',
    ];

    protected static function newFactory(): BenchmarkRunFactory
    {
        return BenchmarkRunFactory::new();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => BenchmarkRunStatus::class,
            'max_cases' => 'integer',
            'case_count' => 'integer',
            'dataset_version' => 'integer',
            'dataset_snapshot' => 'array',
            'pipeline_snapshot' => 'array',
            'judge_snapshot' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Team, $this>
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /**
     * @return BelongsTo<BenchmarkDataset, $this>
     */
    public function dataset(): BelongsTo
    {
        return $this->belongsTo(BenchmarkDataset::class, 'benchmark_dataset_id');
    }

    /**
     * @return BelongsTo<BenchmarkPipeline, $this>
     */
    public function pipeline(): BelongsTo
    {
        return $this->belongsTo(BenchmarkPipeline::class, 'benchmark_pipeline_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /**
     * @return HasMany<BenchmarkResult, $this>
     */
    public function results(): HasMany
    {
        return $this->hasMany(BenchmarkResult::class);
    }
}

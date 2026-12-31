<?php

namespace App\Modules\Benchmarks\Models;

use App\Traits\HasPublicId;
use Database\Factories\BenchmarkCaseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Reference entries keep their own verification status so authored or imported
 * references are never presented as human-verified without an explicit approval.
 *
 * @phpstan-type BenchmarkReference array{
 *     id: string,
 *     text: string,
 *     status: string,
 *     origin: string,
 *     provenance: string|null,
 *     added_in_version: int,
 *     approved_by_user_id: string|null,
 *     approved_by_name: string|null,
 *     approved_at: string|null,
 *     source_result_id: string|null
 * }
 *
 * @property int $id
 * @property string $public_id
 * @property int $benchmark_dataset_id
 * @property string $external_id
 * @property string $source_language
 * @property string $target_language
 * @property string|null $formality
 * @property string $domain
 * @property string $split
 * @property string $source_text
 * @property string|null $instructions
 * @property string|null $context
 * @property string|null $code_context
 * @property list<BenchmarkReference> $references
 * @property array<string, scalar|null>|null $metadata
 * @property int $added_in_version
 */
class BenchmarkCase extends Model
{
    public const REFERENCE_STATUS_UNVERIFIED = 'unverified';

    public const REFERENCE_STATUS_HUMAN_VERIFIED = 'human_verified';

    /**
     * @use HasFactory<BenchmarkCaseFactory>
     * @use HasPublicId<BenchmarkCase>
     */
    use HasFactory, HasPublicId;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'benchmark_dataset_id',
        'external_id',
        'source_language',
        'target_language',
        'formality',
        'domain',
        'split',
        'source_text',
        'instructions',
        'context',
        'code_context',
        'references',
        'metadata',
        'added_in_version',
    ];

    protected static function newFactory(): BenchmarkCaseFactory
    {
        return BenchmarkCaseFactory::new();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'references' => 'array',
            'metadata' => 'array',
            'added_in_version' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<BenchmarkDataset, $this>
     */
    public function dataset(): BelongsTo
    {
        return $this->belongsTo(BenchmarkDataset::class, 'benchmark_dataset_id');
    }

    /**
     * @return HasMany<BenchmarkResult, $this>
     */
    public function results(): HasMany
    {
        return $this->hasMany(BenchmarkResult::class);
    }

    public function direction(): string
    {
        return $this->source_language.'-'.$this->target_language;
    }
}

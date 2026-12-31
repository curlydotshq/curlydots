<?php

namespace App\Modules\Benchmarks\Models;

use App\Models\Team;
use App\Traits\HasPublicId;
use Database\Factories\BenchmarkPipelineFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @phpstan-type BenchmarkStage array{
 *     role: string,
 *     provider: string,
 *     model: string,
 *     instructions: string|null,
 *     input_price_per_million: float|null,
 *     output_price_per_million: float|null
 * }
 *
 * @property int $id
 * @property string $public_id
 * @property int $team_id
 * @property string $name
 * @property string|null $description
 * @property int $version
 * @property list<BenchmarkStage> $stages
 */
class BenchmarkPipeline extends Model
{
    /**
     * @use HasFactory<BenchmarkPipelineFactory>
     * @use HasPublicId<BenchmarkPipeline>
     */
    use HasFactory, HasPublicId;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'team_id',
        'name',
        'description',
        'version',
        'stages',
    ];

    protected static function newFactory(): BenchmarkPipelineFactory
    {
        return BenchmarkPipelineFactory::new();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'stages' => 'array',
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
     * @return HasMany<BenchmarkRun, $this>
     */
    public function runs(): HasMany
    {
        return $this->hasMany(BenchmarkRun::class);
    }
}

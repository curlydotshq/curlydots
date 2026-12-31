<?php

namespace App\Modules\Benchmarks\Models;

use App\Models\Team;
use App\Traits\HasPublicId;
use Database\Factories\BenchmarkDatasetFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $public_id
 * @property int $team_id
 * @property string $name
 * @property string|null $description
 * @property int $version
 * @property string|null $source_url
 * @property string|null $license
 * @property string|null $provenance
 * @property string|null $starter_key
 * @property list<array{version: int, change: string, summary: string, user_id: string|null, user_name: string|null, at: string, details?: array<string, mixed>}> $changelog
 */
class BenchmarkDataset extends Model
{
    /**
     * @use HasFactory<BenchmarkDatasetFactory>
     * @use HasPublicId<BenchmarkDataset>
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
        'source_url',
        'license',
        'provenance',
        'starter_key',
        'changelog',
    ];

    protected static function newFactory(): BenchmarkDatasetFactory
    {
        return BenchmarkDatasetFactory::new();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'changelog' => 'array',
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
     * @return HasMany<BenchmarkCase, $this>
     */
    public function cases(): HasMany
    {
        return $this->hasMany(BenchmarkCase::class);
    }

    /**
     * @return HasMany<BenchmarkRun, $this>
     */
    public function runs(): HasMany
    {
        return $this->hasMany(BenchmarkRun::class);
    }
}

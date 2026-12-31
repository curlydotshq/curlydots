<?php

namespace App\Traits;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * @template TModel of Model
 */
trait HasPublicId
{
    /**
     * Boot the trait.
     */
    public static function bootHasPublicId(): void
    {
        static::creating(function ($model): void {
            $model->public_id ??= (string) Str::uuid();
        });
    }

    /**
     * Get the route key for the model.
     */
    public function getRouteKeyName(): string
    {
        return 'public_id';
    }

    /**
     * Scope a query to find a model by its public ID.
     *
     * @param Builder<TModel> $query
     * @return Builder<TModel>
     */
    public function scopeByPublicId(Builder $query, string $publicId): Builder
    {
        return $query->where('public_id', $publicId);
    }

    /**
     * Find a model by its public ID or fail.
     *
     * @return static
     */
    public static function findByPublicIdOrFail(string $publicId): static
    {
        return static::query()->byPublicId($publicId)->firstOrFail();
    }
}

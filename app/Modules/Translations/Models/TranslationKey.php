<?php

namespace App\Modules\Translations\Models;

use App\Models\Project;
use App\Traits\HasPublicId;
use Database\Factories\TranslationKeyFactory;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

/**
 * @mixin IdeHelperTranslationKey
 */
class TranslationKey extends Model
{
    public const AUTOTRANSLATE_LOCK_TTL_SECONDS = 330;

    /**
     * @use HasFactory<TranslationKeyFactory>
     * @use HasPublicId<TranslationKey>
     */
    use HasFactory, HasPublicId;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'project_id',
        'key',
        'context',
    ];

    /**
     * Get the project that owns the translation key.
     *
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * Get the translation values for the key.
     *
     * @return HasMany<TranslationValue, $this>
     */
    public function translationValues(): HasMany
    {
        return $this->hasMany(TranslationValue::class);
    }

    /**
     * @return HasMany<TranslationQaFinding, $this>
     */
    public function qaFindings(): HasMany
    {
        return $this->hasMany(TranslationQaFinding::class);
    }

    /**
     * The key column for searching and sorting. MySQL stores keys with an exact collation, while
     * people expect lists to ignore case and accents. Never use this to identify a key.
     */
    public static function displayKeyColumn(string $table = 'translation_keys'): Expression|string
    {
        $connection = (new self)->getConnection();

        return in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)
            ? DB::raw("`{$table}`.`key` collate {$connection->getConfig('collation')}")
            : "{$table}.key";
    }

    public function hasContext(): bool
    {
        return $this->context !== null && $this->context !== '';
    }

    public function acquireAutotranslateLock(string $language): bool
    {
        if (config('ai_translation.database_locks')) {
            return Cache::store('database')->add('translate:'.sha1($this->autotranslateLockKey($language)), 1, self::AUTOTRANSLATE_LOCK_TTL_SECONDS);
        }

        $lockKey = $this->autotranslateLockKey($language);

        // SET key value EX seconds NX — sets the key only if it does not already exist (NX),
        // with an expiration of AUTOTRANSLATE_LOCK_TTL_SECONDS seconds (EX). Returns true
        // if the lock was acquired, false if another process already holds it.
        /** @var bool */
        return Redis::command('set', [$lockKey, '1', ['EX' => self::AUTOTRANSLATE_LOCK_TTL_SECONDS, 'NX']]);
    }

    public function releaseAutotranslateLock(string $language): void
    {
        if (config('ai_translation.database_locks')) {
            Cache::store('database')->forget('translate:'.sha1($this->autotranslateLockKey($language)));

            return;
        }

        // DEL key — removes the lock key from Redis, allowing other processes to acquire it.
        Redis::command('del', [$this->autotranslateLockKey($language)]);
    }

    private function autotranslateLockKey(string $language): string
    {
        return "translation-key:{$this->project_id}:{$this->id}:auto-translate:{$language}";
    }
}

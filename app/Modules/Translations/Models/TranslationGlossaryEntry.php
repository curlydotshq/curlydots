<?php

namespace App\Modules\Translations\Models;

use App\Models\Project;
use App\Modules\Translations\Services\UserGlossary;
use Database\Factories\TranslationGlossaryEntryFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What a person decided about a term. It replaces the generated answer for the term in
 * TranslationGlossary, which jobs rewrite and which therefore never holds decisions.
 *
 * @property int $id
 * @property int $project_id
 * @property string $source_language
 * @property string $target_language
 * @property string $term As the person wrote it.
 * @property string $term_hash Finds the entry whatever the case and spacing of its term.
 * @property list<array{translation: string, meaning: string|null}>|null $senses Null means a person removed the generated answer.
 */
class TranslationGlossaryEntry extends Model
{
    /** @use HasFactory<TranslationGlossaryEntryFactory> */
    use HasFactory;

    protected $fillable = ['project_id', 'source_language', 'target_language', 'term', 'senses'];

    protected static function booted(): void
    {
        static::saving(static function (self $entry): void {
            $entry->term_hash = self::termHash($entry->term);
        });
    }

    public static function termHash(string $term): string
    {
        return sha1(UserGlossary::normalize($term));
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    protected static function newFactory(): TranslationGlossaryEntryFactory
    {
        return TranslationGlossaryEntryFactory::new();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['senses' => 'array'];
    }
}

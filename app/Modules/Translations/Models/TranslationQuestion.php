<?php

namespace App\Modules\Translations\Models;

use App\Models\Project;
use App\Models\User;
use App\Modules\Translations\Enums\TranslationQuestionStatus;
use App\Modules\Translations\Services\TranslationQuestionService;
use App\Traits\HasPublicId;
use Database\Factories\TranslationQuestionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A question the translation model asked about an ambiguous source text. One
 * question can cover several keys that share the ambiguity. grouped_at stays null
 * until the question was compared with the project's other open questions; until
 * then nobody sees it. An undone answer keeps its row, without keys, as a record; its
 * keys move to a new open question, so a question ID always stands for one answer.
 *
 * @property int $id
 * @property string $public_id
 * @property int $project_id
 * @property string $term
 * @property string $term_hash Finds the question by its term, see TranslationQuestionService::termHash().
 * @property string $question
 * @property list<string> $suggested_answers
 * @property TranslationQuestionStatus $status
 * @property Carbon|null $grouped_at
 * @property string|null $answer
 * @property string|null $answered_via
 * @property int|null $answered_by_user_id
 * @property Carbon|null $answered_at
 * @property string|null $undone_via
 * @property int|null $undone_by_user_id
 * @property Carbon|null $undone_at
 * @property int|null $keys_count
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class TranslationQuestion extends Model
{
    /**
     * @use HasFactory<TranslationQuestionFactory>
     * @use HasPublicId<TranslationQuestion>
     */
    use HasFactory, HasPublicId;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'project_id',
        'term',
        'question',
        'suggested_answers',
        'status',
        'grouped_at',
        'answer',
        'answered_via',
        'answered_by_user_id',
        'answered_at',
        'undone_via',
        'undone_by_user_id',
        'undone_at',
    ];

    protected static function booted(): void
    {
        static::saving(static function (self $question): void {
            $question->term_hash = TranslationQuestionService::termHash($question->term);
        });
    }

    protected static function newFactory(): TranslationQuestionFactory
    {
        return TranslationQuestionFactory::new();
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * @return HasMany<TranslationQuestionKey, $this>
     */
    public function keys(): HasMany
    {
        return $this->hasMany(TranslationQuestionKey::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function answeredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'answered_by_user_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'suggested_answers' => 'array',
            'status' => TranslationQuestionStatus::class,
            'grouped_at' => 'datetime',
            'answered_at' => 'datetime',
            'undone_at' => 'datetime',
        ];
    }
}

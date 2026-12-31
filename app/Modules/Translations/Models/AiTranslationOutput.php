<?php

namespace App\Modules\Translations\Models;

use Database\Factories\AiTranslationOutputFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A paid standard translation kept from the moment it is recorded and settled until
 * the job has written it, so a retry after a crash in between writes it instead of
 * sending (and paying for) the request again. The job binds the row to what its
 * prompt was built from before sending; recovery writes against that target version
 * (a newer human edit wins) and checks that source and context for changes. Kept
 * outputs no job came back for are pruned after a day, receipts after 30 days. The AI
 * quality checks keep what the first model found and their corrections here in the same way.
 *
 * @property int $id
 * @property string $spend_key The logical request's spend key, shared by its attempts.
 * @property int|null $source_value_id The source value the prompt was built from.
 * @property string|null $source_context_hash The key context the prompt was built from.
 * @property int|null $answered_question_id The answered question the prompt contained.
 * @property int $target_version The target version the translation replaces.
 * @property string|null $response The provider's structured response, set once it is paid. Empty when a key paid as part of a group is written: the row is then its receipt.
 * @property Carbon $created_at
 */
class AiTranslationOutput extends Model
{
    /** @use HasFactory<AiTranslationOutputFactory> */
    use HasFactory;

    use MassPrunable {
        pruneAll as private deletePrunable;
    }

    public const UPDATED_AT = null;

    /** Matches the response of a key that was paid as part of a group. */
    public const GROUP_RESPONSE = '{"group":true,%';

    protected $fillable = ['spend_key', 'source_value_id', 'source_context_hash', 'answered_question_id', 'target_version', 'response'];

    protected static function newFactory(): AiTranslationOutputFactory
    {
        return AiTranslationOutputFactory::new();
    }

    /**
     * Texts are dropped after a day, but the row of a key paid as part of a group stays
     * as its receipt: nothing else proves that this key was paid.
     */
    public function pruneAll(int $chunkSize = 1000): int
    {
        self::query()
            ->where('created_at', '<', now()->subDay())
            ->where('response', 'like', self::GROUP_RESPONSE)
            ->update(['response' => '']);

        return $this->deletePrunable($chunkSize);
    }

    /**
     * @return Builder<self>
     */
    public function prunable(): Builder
    {
        return self::query()
            ->where('created_at', '<', now()->subDay())
            ->where(fn (Builder $query) => $query
                ->whereNull('response')
                ->orWhere('response', '!=', '')
                ->orWhere('created_at', '<', now()->subDays(30)));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['created_at' => 'datetime', 'source_value_id' => 'integer', 'answered_question_id' => 'integer', 'target_version' => 'integer'];
    }
}

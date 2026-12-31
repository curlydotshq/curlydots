<?php

namespace App\Modules\Translations\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The one merge request a project may have open. Its spend key and question IDs are
 * fixed before the request is sent, so whichever worker picks it up after a crash
 * reuses a paid response instead of paying again. The row is deleted once the
 * questions are shown.
 *
 * @property int $id
 * @property int $project_id
 * @property string $spend_key
 * @property list<int> $question_ids In the order the prompt numbers them.
 * @property Carbon|null $requested_at When a worker claimed the request, just before sending it.
 * @property Carbon $created_at
 */
class TranslationQuestionRun extends Model
{
    /** @var list<string> */
    protected $fillable = ['project_id', 'spend_key', 'question_ids', 'requested_at'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['question_ids' => 'array', 'requested_at' => 'datetime'];
    }
}

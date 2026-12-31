<?php

namespace App\Modules\Translations\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * How often a translation was cut off by the output limit, for one state of the text.
 * request_hash changes with everything that could make another attempt succeed.
 *
 * @property int $id
 * @property int $translation_key_id
 * @property string $language_code
 * @property string $request_hash
 * @property int $attempts
 */
class AiTranslationTruncation extends Model
{
    /** @var list<string> */
    protected $fillable = ['translation_key_id', 'language_code', 'request_hash', 'attempts'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['translation_key_id' => 'integer', 'attempts' => 'integer'];
    }
}

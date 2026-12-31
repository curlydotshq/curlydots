<?php

namespace App\Modules\CliAuth\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @mixin IdeHelperCliTokenActivity
 */
class CliTokenActivity extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'cli_token_id',
        'event',
        'context',
        'occurred_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'context' => 'array',
            'occurred_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<CliToken, $this>
     */
    public function token(): BelongsTo
    {
        return $this->belongsTo(CliToken::class, 'cli_token_id');
    }
}

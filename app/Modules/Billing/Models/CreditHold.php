<?php

namespace App\Modules\Billing\Models;

use App\Modules\Billing\Enums\CreditHoldStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Credit held for one AI request on the platform's key, in US dollars, from before it
 * is sent until its usage record is written (settled) or it is not billed
 * (released). Once settled it links the usage record and stores what the request
 * was charged. A hold
 * counts until it is settled or released; expires_at only marks it overdue, because
 * a late batch result may still be charged. Released holds are pruned; settled
 * holds are kept, because they hold the charge.
 *
 * @property int $id
 * @property int $team_id
 * @property string $key
 * @property string|null $provider
 * @property int|null $max_cost_usd_micros
 * @property int $amount_usd_micros
 * @property CreditHoldStatus $status
 * @property Carbon $expires_at
 * @property int|null $ai_usage_record_id
 * @property int|null $charged_usd_micros
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class CreditHold extends Model
{
    use MassPrunable;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'team_id',
        'key',
        'provider',
        'max_cost_usd_micros',
        'amount_usd_micros',
        'status',
        'expires_at',
        'ai_usage_record_id',
        'charged_usd_micros',
    ];

    /**
     * @param  Builder<self>  $query
     */
    public function scopeHeld(Builder $query): void
    {
        $query->where('status', CreditHoldStatus::Held);
    }

    /**
     * @return Builder<self>
     */
    public function prunable(): Builder
    {
        return self::query()
            ->where('updated_at', '<', now()->subDays(7))
            ->where('status', CreditHoldStatus::Released);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount_usd_micros' => 'integer',
            'status' => CreditHoldStatus::class,
            'expires_at' => 'datetime',
            'ai_usage_record_id' => 'integer',
            'charged_usd_micros' => 'integer',
        ];
    }
}

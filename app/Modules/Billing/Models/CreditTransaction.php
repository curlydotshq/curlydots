<?php

namespace App\Modules\Billing\Models;

use App\Models\Team;
use App\Modules\Billing\Enums\CreditTransactionType;
use Database\Factories\CreditTransactionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Credit added to a team's AI balance, in US dollar micros. The balance is the sum of
 * these amounts minus the AI usage charged (see CreditLedger).
 *
 * Purchases keep what the customer paid, in the currency they paid in, so the
 * credit can always be traced back to the payment. Refunds are negative and point
 * at the purchase's payment intent. Free grants may expire.
 *
 * @property int $id
 * @property int $team_id
 * @property CreditTransactionType $type
 * @property int $amount_usd_micros
 * @property int|null $paid_cents
 * @property string|null $paid_currency
 * @property string|null $stripe_checkout_session_id
 * @property string|null $stripe_payment_intent_id
 * @property Carbon|null $expires_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class CreditTransaction extends Model
{
    /**
     * @use HasFactory<CreditTransactionFactory>
     */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'team_id',
        'type',
        'amount_usd_micros',
        'paid_cents',
        'paid_currency',
        'stripe_checkout_session_id',
        'stripe_payment_intent_id',
        'expires_at',
    ];

    protected static function newFactory(): CreditTransactionFactory
    {
        return CreditTransactionFactory::new();
    }

    /**
     * @return BelongsTo<Team, $this>
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => CreditTransactionType::class,
            'amount_usd_micros' => 'integer',
            'paid_cents' => 'integer',
            'expires_at' => 'datetime',
        ];
    }
}

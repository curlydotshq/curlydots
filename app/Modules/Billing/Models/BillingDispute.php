<?php

namespace App\Modules\Billing\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A dispute (chargeback or inquiry) Stripe reported for one payment, kept by its
 * payment intent even when no contract or top-up is known for it yet. While it is
 * open, and after it is lost, the disputed amount backs no credit and no
 * declaration refunds the payment automatically; a won or closed inquiry releases
 * it.
 *
 * @property int $id
 * @property string $stripe_dispute_id
 * @property string $payment_intent
 * @property int $amount_cents
 * @property string|null $currency
 * @property string $status
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class BillingDispute extends Model
{
    /**
     * Statuses after which the money stays with us.
     */
    public const RELEASED = ['won', 'warning_closed', 'prevented'];

    /**
     * @var list<string>
     */
    protected $fillable = ['stripe_dispute_id', 'payment_intent', 'amount_cents', 'currency', 'status'];

    /**
     * Disputes that are open or lost.
     *
     * @param  Builder<self>  $query
     */
    public function scopeHoldingFunds(Builder $query): void
    {
        $query->whereNotIn('status', self::RELEASED);
    }

    public function holdsFunds(): bool
    {
        return ! in_array($this->status, self::RELEASED, true);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['amount_cents' => 'integer'];
    }
}

<?php

namespace App\Modules\Billing\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Which subscription a paid invoice's payment intent belongs to, so a dispute or
 * refund of a plan payment finds its contract. Stored when Stripe reports the paid
 * invoice, possibly before the checkout that concludes the contract.
 *
 * @property string $payment_intent
 * @property string $stripe_subscription_id
 * @property string|null $stripe_invoice_id
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class BillingInvoicePayment extends Model
{
    protected $primaryKey = 'payment_intent';

    protected $keyType = 'string';

    public $incrementing = false;

    /**
     * @var list<string>
     */
    protected $fillable = ['payment_intent', 'stripe_subscription_id', 'stripe_invoice_id'];

    /**
     * Records a plan payment once; the first report wins.
     */
    public static function remember(string $paymentIntent, string $subscriptionId, ?string $invoiceId): void
    {
        self::query()->createOrFirst(['payment_intent' => $paymentIntent], ['stripe_subscription_id' => $subscriptionId, 'stripe_invoice_id' => $invoiceId]);
    }
}

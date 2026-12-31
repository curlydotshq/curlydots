<?php

namespace App\Modules\Billing\Models;

use App\Modules\Billing\Enums\CancellationKind;
use App\Modules\Billing\Enums\ContractDeclarationOutcome;
use App\Modules\Billing\Enums\ContractDeclarationType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A withdrawal or cancellation exactly as the customer submitted it, with what we
 * did about it. created_at is when we received it, which is when it takes legal
 * effect. Nothing at Stripe changes before authorized_at: a public submission is
 * authorized by the confirmation link sent to the contract's email address
 * (verification_token_hash), by the team owner in the app, or by support.
 *
 * refund_due_cents is decided and stored before any money moves, with
 * refunded_elsewhere_cents, what Stripe had confirmed refunded of the payment
 * outside our declarations at that time; stripe_refund_id
 * and refund_status follow the refund at Stripe, and refunded_cents is set only
 * once Stripe reports it succeeded. locale is the language of the form.
 *
 * @property int $id
 * @property ContractDeclarationType $type
 * @property int|null $billing_contract_id
 * @property string|null $contract_number
 * @property string $name
 * @property string $email
 * @property string $locale
 * @property CancellationKind|null $cancellation_kind
 * @property string|null $reason
 * @property Carbon|null $requested_effective_date
 * @property ContractDeclarationOutcome $outcome
 * @property Carbon|null $authorized_at
 * @property string|null $authorized_by
 * @property string|null $verification_token_hash
 * @property Carbon|null $verification_sent_at
 * @property Carbon|null $effective_at
 * @property int|null $refund_due_cents
 * @property int|null $refunded_cents
 * @property int|null $refunded_elsewhere_cents
 * @property string|null $refund_currency
 * @property string|null $refund_payment_intent_id
 * @property string|null $stripe_refund_id
 * @property string|null $refund_status
 * @property Carbon|null $failing_since
 * @property Carbon|null $subscription_settled_at
 * @property Carbon|null $receipt_sent_at
 * @property Carbon|null $support_notified_at
 * @property string|null $ip_address
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read BillingContract|null $contract
 */
class BillingContractDeclaration extends Model
{
    /**
     * @var array<string, mixed>
     */
    protected $attributes = ['locale' => 'en'];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'type',
        'billing_contract_id',
        'contract_number',
        'name',
        'email',
        'locale',
        'cancellation_kind',
        'reason',
        'requested_effective_date',
        'outcome',
        'authorized_at',
        'authorized_by',
        'verification_token_hash',
        'verification_sent_at',
        'effective_at',
        'refund_due_cents',
        'refunded_cents',
        'refunded_elsewhere_cents',
        'refund_currency',
        'refund_payment_intent_id',
        'stripe_refund_id',
        'refund_status',
        'failing_since',
        'subscription_settled_at',
        'receipt_sent_at',
        'support_notified_at',
        'ip_address',
    ];

    /**
     * @return BelongsTo<BillingContract, $this>
     */
    public function contract(): BelongsTo
    {
        return $this->belongsTo(BillingContract::class, 'billing_contract_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => ContractDeclarationType::class,
            'outcome' => ContractDeclarationOutcome::class,
            'cancellation_kind' => CancellationKind::class,
            'requested_effective_date' => 'date',
            'authorized_at' => 'datetime',
            'verification_sent_at' => 'datetime',
            'failing_since' => 'datetime',
            'effective_at' => 'datetime',
            'refund_due_cents' => 'integer',
            'refunded_cents' => 'integer',
            'refunded_elsewhere_cents' => 'integer',
            'subscription_settled_at' => 'datetime',
            'receipt_sent_at' => 'datetime',
            'support_notified_at' => 'datetime',
        ];
    }
}

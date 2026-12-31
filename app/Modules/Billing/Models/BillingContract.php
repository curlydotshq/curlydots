<?php

namespace App\Modules\Billing\Models;

use App\Models\Team;
use App\Models\User;
use App\Modules\Billing\Enums\BillingInterval;
use App\Modules\Billing\Enums\ContractKind;
use Database\Factories\BillingContractFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * One purchase: a Cloud plan subscription or an AI credit top-up. It is created
 * when the buyer confirms the order in our app, with their early-start consent,
 * and concluded once Stripe reports the payment.
 *
 * A buyer who gave a company name or VAT ID bought as a business; everyone else
 * bought as a consumer and has the statutory withdrawal right.
 *
 * @property int $id
 * @property string $number
 * @property int|null $team_id
 * @property int|null $buyer_user_id
 * @property string $buyer_email
 * @property string $locale
 * @property ContractKind $kind
 * @property BillingInterval|null $billing_interval
 * @property int $price_cents
 * @property string $currency
 * @property int|null $credit_usd_cents
 * @property bool $is_business
 * @property string|null $company_name
 * @property string|null $vat_id
 * @property Carbon|null $early_start_consented_at
 * @property string|null $stripe_checkout_session_id
 * @property string|null $stripe_subscription_id
 * @property string|null $stripe_payment_intent_id
 * @property Carbon|null $concluded_at
 * @property Carbon|null $withdrawn_at
 * @property Carbon|null $cancelled_at
 * @property Carbon|null $ends_at
 * @property int|null $processing_declaration_id
 * @property Carbon|null $confirmation_sent_at
 * @property Carbon|null $disputed_at
 * @property string|null $terms_version
 * @property string|null $terms_sha256
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Team|null $team
 */
class BillingContract extends Model
{
    /**
     * The languages of the order review, the forms and the emails; the first is the default.
     */
    public const LOCALES = ['en', 'de'];

    /**
     * @use HasFactory<BillingContractFactory>
     */
    use HasFactory;

    protected static function newFactory(): BillingContractFactory
    {
        return BillingContractFactory::new();
    }

    /**
     * @var array<string, mixed>
     */
    protected $attributes = ['locale' => 'en'];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'number',
        'team_id',
        'buyer_user_id',
        'buyer_email',
        'locale',
        'kind',
        'billing_interval',
        'price_cents',
        'currency',
        'credit_usd_cents',
        'is_business',
        'company_name',
        'vat_id',
        'early_start_consented_at',
        'stripe_checkout_session_id',
        'stripe_subscription_id',
        'stripe_payment_intent_id',
        'concluded_at',
        'withdrawn_at',
        'cancelled_at',
        'ends_at',
        'processing_declaration_id',
        'confirmation_sent_at',
        'disputed_at',
        'terms_version',
        'terms_sha256',
    ];

    protected static function booted(): void
    {
        static::creating(static function (BillingContract $contract): void {
            $contract->number ??= 'CD-'.Str::upper(Str::random(8));
        });
    }

    /**
     * @return BelongsTo<Team, $this>
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function buyer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'buyer_user_id');
    }

    /**
     * The early-start consent the buyer ticks before paying (§ 356 (4), § 357a (2)
     * BGB), worded once in lang/{locale}/billing.php for the order review and the
     * confirmation email.
     */
    public static function earlyStartConsent(string $locale): string
    {
        return (string) __('billing.early_start_consent', [], $locale);
    }

    public function isConsumer(): bool
    {
        return ! $this->is_business;
    }

    public function matchesOrder(self $order): bool
    {
        return $this->buyer_user_id === $order->buyer_user_id
            && $this->buyer_email === $order->buyer_email
            && $this->locale === $order->locale
            && $this->billing_interval === $order->billing_interval
            && $this->price_cents === $order->price_cents
            && $this->currency === $order->currency
            && $this->company_name === $order->company_name
            && $this->vat_id === $order->vat_id
            && ($this->early_start_consented_at !== null) === ($order->early_start_consented_at !== null)
            && $this->terms_version === $order->terms_version
            && $this->terms_sha256 === $order->terms_sha256;
    }

    /**
     * The end of the last day in Germany, not counting the day of the purchase, and of the
     * next Monday when that is a weekend (§§ 187, 188, 193 BGB). Public holidays differ by
     * state, so support decides on a declaration that arrives late because of one.
     */
    public function withdrawalPeriodEndsAt(): ?Carbon
    {
        $lastDay = $this->concluded_at?->copy()->setTimezone('Europe/Berlin')->addDays((int) config('billing.withdrawal_days'))->endOfDay();
        while ($lastDay?->isWeekend()) {
            $lastDay->addDay();
        }

        return $lastDay?->utc();
    }

    /**
     * Whether the contract was withdrawn or had ended by the given time (default now).
     */
    public function hasEnded(?Carbon $at = null): bool
    {
        return $this->withdrawn_at !== null || ($this->ends_at !== null && $this->ends_at->lt($at ?? now()));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => ContractKind::class,
            'billing_interval' => BillingInterval::class,
            'price_cents' => 'integer',
            'credit_usd_cents' => 'integer',
            'is_business' => 'boolean',
            'early_start_consented_at' => 'datetime',
            'concluded_at' => 'datetime',
            'withdrawn_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'ends_at' => 'datetime',
            'confirmation_sent_at' => 'datetime',
            'disputed_at' => 'datetime',
        ];
    }
}

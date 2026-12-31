<?php

namespace App\Console\Commands;

use App\Modules\Billing\Enums\ContractDeclarationOutcome;
use App\Modules\Billing\Models\BillingContractDeclaration;
use App\Modules\Billing\Services\BillingContracts;
use Illuminate\Console\Command;

/**
 * Finishes authorized withdrawals and cancellations that hold their contract and
 * whose Stripe steps failed, were cut off or wait for a refund (failed ones for
 * three days from the first failure, after that support finishes them from its
 * copy), hands unconfirmed
 * public declarations to support once their link expired, and sends receipts
 * whose email failed. Nothing else is touched: no unauthorized declaration and
 * none without its contract runs. Scheduled; safe to repeat, because every Stripe
 * step is marked when done and sent with an idempotency key.
 */
class RetryContractDeclarationsCommand extends Command
{
    protected $signature = 'billing:retry-declarations';

    protected $description = 'Finish authorized contract withdrawals and cancellations, reconcile pending refunds, expire unconfirmed declarations and resend receipts';

    public function handle(BillingContracts $contracts): int
    {
        if (! config('billing.enabled')) {
            return self::SUCCESS;
        }

        $expired = $contracts->expireUnconfirmed();

        BillingContractDeclaration::query()
            ->whereNotNull('authorized_at')
            ->whereHas('contract', fn ($query) => $query->whereColumn('billing_contracts.processing_declaration_id', 'billing_contract_declarations.id'))
            ->where(fn ($query) => $query
                ->where(fn ($query) => $query
                    ->where('outcome', ContractDeclarationOutcome::ProcessingFailed)
                    ->whereRaw('COALESCE(failing_since, authorized_at) > ?', [now()->subDays(3)]))
                ->orWhere(fn ($query) => $query
                    ->whereIn('outcome', [ContractDeclarationOutcome::Pending, ContractDeclarationOutcome::RefundPending])
                    ->where('updated_at', '<', now()->subMinutes(10))))
            ->each(fn (BillingContractDeclaration $declaration) => $contracts->resume($declaration));

        BillingContractDeclaration::query()
            ->whereNull('receipt_sent_at')
            ->whereNotIn('outcome', [ContractDeclarationOutcome::Pending, ContractDeclarationOutcome::RefundPending])
            ->where(fn ($query) => $query
                ->where('outcome', '!=', ContractDeclarationOutcome::AwaitingVerification)
                ->orWhere('verification_sent_at', '<', now()->subMinutes(10)))
            ->each(fn (BillingContractDeclaration $declaration) => $contracts->sendReceipt($declaration));

        BillingContractDeclaration::query()
            ->whereNull('authorized_at')
            ->whereNull('support_notified_at')
            ->whereIn('outcome', ContractDeclarationOutcome::LEFT_TO_SUPPORT)
            ->eachById(fn (BillingContractDeclaration $declaration) => $contracts->notifySupport($declaration));

        if ($expired > 0) {
            $this->info("{$expired} unconfirmed declarations expired.");
        }

        return self::SUCCESS;
    }
}

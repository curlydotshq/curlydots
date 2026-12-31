<?php

namespace App\Console\Commands;

use App\Modules\Billing\Models\BillingContract;
use App\Modules\Billing\Models\BillingContractDeclaration;
use App\Modules\Billing\Services\BillingContracts;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * For support: carries out a withdrawal or cancellation it checked, after
 * verifying who sent it (for example by replying from the contract's email
 * address). It can name the contract a declaration is for when the form matched
 * none, and continues one that stopped for a manual step at Stripe.
 */
class ApproveContractDeclarationCommand extends Command
{
    protected $signature = 'billing:approve-declaration
        {declaration : The declaration ID from the support copy}
        {--by= : Who approved it, stored with the declaration}
        {--contract= : The contract number, when the declaration matched none}';

    protected $description = 'Carry out a withdrawal or cancellation that support verified';

    public function handle(BillingContracts $contracts): int
    {
        if (! config('billing.enabled')) {
            $this->error('Billing is disabled on this installation.');

            return self::FAILURE;
        }

        $declaration = BillingContractDeclaration::query()->find((int) $this->argument('declaration'));
        $by = trim((string) $this->option('by'));
        $number = $this->option('contract');
        $contract = is_string($number) ? BillingContract::query()->where('number', strtoupper($number))->whereNotNull('concluded_at')->first() : null;

        if ($declaration === null || $by === '' || (is_string($number) && $contract === null) || ($declaration->contract === null && $contract === null)) {
            $this->error('Give an existing declaration, --by, and --contract when it matched no concluded contract.');

            return self::FAILURE;
        }

        try {
            $declaration = $contracts->approve($declaration, 'support:'.$by, $contract);
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info("Declaration {$declaration->id}: {$declaration->outcome->value}.");

        return self::SUCCESS;
    }
}

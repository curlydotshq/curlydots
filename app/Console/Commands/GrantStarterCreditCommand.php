<?php

namespace App\Console\Commands;

use App\Models\Team;
use App\Modules\Billing\Enums\CreditTransactionType;
use App\Modules\Billing\Services\CreditLedger;
use App\Modules\Billing\Services\StarterCreditClaims;
use Illuminate\Console\Command;

class GrantStarterCreditCommand extends Command
{
    protected $signature = 'billing:grant-starter-credit';

    protected $description = 'Backfill one starter AI credit per verified owner and email';

    public function handle(CreditLedger $ledger, StarterCreditClaims $claims): int
    {
        if (! config('billing.enabled')) {
            $this->error('Billing is disabled (BILLING_ENABLED=false).');

            return self::FAILURE;
        }

        $claims->importExisting();
        $count = 0;
        Team::query()->whereDoesntHave('creditTransactions', fn ($query) => $query->where('type', CreditTransactionType::StarterGrant))
            ->eachById(function (Team $team) use ($ledger, &$count): void {
                if ($ledger->grantStarterCredit($team)) {
                    $count++;
                }
            });

        $this->info("Granted the starter credit to {$count} teams.");

        return self::SUCCESS;
    }
}

<?php

namespace App\Console\Commands;

use App\Modules\Billing\Services\HostedSpend;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class HostedSpendCommand extends Command
{
    protected $signature = 'billing:hosted-spend {action=status : status, pause or resume}';

    protected $description = 'Inspect hosted translation budgets or stop/resume new platform-key requests across workers';

    public function handle(): int
    {
        $action = $this->argument('action');
        if (! config('billing.enabled') || ! in_array($action, ['status', 'pause', 'resume'], true)) {
            $this->error('Enable billing and choose status, pause or resume.');

            return self::FAILURE;
        }

        if ($action !== 'status') {
            DB::table('hosted_spend_controls')->update(['paused' => $action === 'pause']);
            logger()->notice('Hosted AI spending control changed', ['action' => $action]);
        }

        $this->info(HostedSpend::paused() ? 'Hosted AI paused.' : 'Hosted AI enabled.');
        foreach (config('billing.daily_limit_usd') as $provider => $limit) {
            $this->line(sprintf('%s: $%.2f remaining of $%d today (UTC), including holds.', $provider, HostedSpend::remainingUsdMicros($provider) / 1_000_000, $limit));
        }

        return self::SUCCESS;
    }
}

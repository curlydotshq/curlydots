<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Str;

class CheckBillingSettingsCommand extends Command
{
    protected $signature = 'billing:check-settings {role : web or worker}';

    protected $description = 'Check production billing settings after migration without contacting providers or printing secrets';

    public function handle(): int
    {
        $role = $this->argument('role');
        if (! in_array($role, ['web', 'worker'], true)) {
            $this->error('Choose web or worker.');

            return self::INVALID;
        }

        $checks = [
            'APP_ENV=production' => config('app.env') === 'production',
            'APP_DEBUG=false' => ! config('app.debug'),
            'BILLING_ENABLED=true' => config('billing.enabled'),
            'Stable starter claim key' => strlen((string) config('billing.starter_claim_key')) >= 32,
            'HTTPS application and frontend URLs' => Str::startsWith(config('app.url'), 'https://') && Str::startsWith(config('app.frontend_url'), 'https://'),
            'Persistent queue' => in_array(config('queue.connections.'.config('queue.default').'.driver'), ['database', 'redis', 'sqs', 'beanstalkd'], true),
            'Shared cache driver for checkout locks' => in_array(config('cache.stores.'.config('cache.default').'.driver'), ['database', 'redis', 'memcached', 'dynamodb'], true),
            'Transactional email' => ! in_array(config('mail.mailers.'.config('mail.default').'.transport'), [null, 'array', 'log'], true) && config('mail.from.address') !== 'hello@example.com',
            'Stripe live secret' => Str::startsWith((string) config('cashier.secret'), ['sk_live_', 'rk_live_']),
            'Stripe Managed Payments' => config('billing.stripe.managed_payments'),
            'VAT added for plans and credits' => config('billing.stripe.plan_tax_behavior') === 'exclusive' && config('billing.stripe.credit_tax_behavior') === 'exclusive',
            'Support email and phone' => filled(config('billing.support_email')) && filled(config('billing.support_phone')),
            'Sign-up notification email' => filled(config('billing.signups.notify_email')),
            'EUR base prices and 15% markup' => config('billing.currency') === 'eur' && config('ai_usage.markup_percent') === 15,
        ];

        if ($role === 'web') {
            $checks['Secure session cookies'] = config('session.secure') === true;
            $checks['Stripe webhook signing secret'] = Str::startsWith((string) config('cashier.webhook.secret'), 'whsec_');
        } else {
            foreach (config('billing.daily_limit_usd') as $provider => $limit) {
                $checks["{$provider} hosted key and daily limit"] = $limit > 0 && filled(config("prism.providers.{$provider}.api_key"));
            }
            $checks['OpenAI cost reconciliation'] = filled(config('ai_usage.openai_admin_key')) && filled(config('ai_usage.openai_project_id'));
        }

        $failed = array_keys(array_filter($checks, static fn (bool $ok): bool => ! $ok));
        foreach ($failed as $setting) {
            $this->error("Check: {$setting}");
        }
        if ($failed !== []) {
            return self::FAILURE;
        }

        $this->info('Settings checked. Verify live account eligibility, webhooks, mail delivery, workers and scheduler separately.');

        return self::SUCCESS;
    }
}

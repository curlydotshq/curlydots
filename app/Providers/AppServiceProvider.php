<?php

namespace App\Providers;

use App\Console\Commands\GenerateTypeCommand as AppGenerateTypeCommand;
use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use App\Modules\AiCredentials\Contracts\TeamKeyEntitlement;
use App\Modules\AiCredentials\Services\AiWorkerWake;
use App\Modules\AiUsage\Contracts\AiCredentialResolver;
use App\Modules\AiUsage\Contracts\AiSecretDetector;
use App\Modules\AiUsage\Contracts\AiSpendGate;
use App\Modules\AiUsage\Contracts\AiSpendKeyLookup;
use App\Modules\AiUsage\Contracts\AiSpendStatus;
use App\Modules\AiUsage\Services\ConfiguredKeySecretDetector;
use App\Modules\AiUsage\Services\PlatformAiCredentialResolver;
use App\Modules\AiUsage\Services\UnrestrictedAiSpendGate;
use App\Modules\Auth\Services\SocialLoginService;
use App\Modules\Benchmarks\Services\BenchmarkQueueConfiguration;
use App\Modules\Billing\Services\CreditBalanceSpendGate;
use App\Modules\Billing\Services\HostedSpendStatus;
use App\Modules\Billing\Services\PlanTeamKeyEntitlement;
use App\Modules\Translations\Services\AiProviderResponseCapture;
use App\Modules\Translations\Services\AiSpendReservations;
use App\Policies\ProjectPolicy;
use Illuminate\Auth\Events\Login;
use Illuminate\Bus\Events\BatchDispatched;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Laravel\Cashier\Cashier;
use Laravel\Cashier\Console\WebhookCommand;
use Laravel\Fortify\Events\TwoFactorAuthenticationChallenged;
use MartinPham\TypeGenerator\Commands\GenerateTypeCommand as VendorGenerateTypeCommand;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(VendorGenerateTypeCommand::class, AppGenerateTypeCommand::class);
        $this->app->singleton(AiWorkerWake::class);
        $this->app->bindIf(AiSpendGate::class, fn ($app): AiSpendGate => config('billing.enabled')
            ? $app->make(CreditBalanceSpendGate::class)
            : $app->make(UnrestrictedAiSpendGate::class));
        $this->app->bindIf(AiCredentialResolver::class, PlatformAiCredentialResolver::class);
        $this->app->bindIf(AiSecretDetector::class, ConfiguredKeySecretDetector::class);
        $this->app->bindIf(AiSpendKeyLookup::class, AiSpendReservations::class);
        $this->app->bindIf(AiSpendStatus::class, HostedSpendStatus::class);
        // Replaces the AI credentials module's default, which refuses every team key
        // while billing is enabled.
        $this->app->bind(TeamKeyEntitlement::class, PlanTeamKeyEntitlement::class);

        // The billing module registers its own signed webhook route.
        Cashier::ignoreRoutes();
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureCliAuthRateLimiting();
        RateLimiter::for('contact-messages', fn (Request $request): Limit => Limit::perHour(10)->by($request->ip()));
        $this->configurePolicies();
        Cashier::useCustomerModel(Team::class);
        config()->set('cashier.webhook.events', [
            ...WebhookCommand::DEFAULT_EVENTS,
            'checkout.session.completed',
            'checkout.session.async_payment_succeeded',
            'invoice.paid',
            'charge.refunded',
            'charge.refund.updated',
            'refund.updated',
            'refund.failed',
            'charge.dispute.created',
            'charge.dispute.updated',
            'charge.dispute.closed',
            'charge.dispute.funds_withdrawn',
            'charge.dispute.funds_reinstated',
        ]);
        View::addNamespace('mail', resource_path('views/vendor/mail'));

        Gate::define('accessBenchmarks', fn (User $user): bool => $user->isSuperadmin());
        Gate::define('viewAiUsageReport', fn (User $user): bool => $user->isSuperadmin());

        Event::listen(Login::class, [SocialLoginService::class, 'handleLogin']);
        Event::listen(TwoFactorAuthenticationChallenged::class, [SocialLoginService::class, 'handleTwoFactorChallenge']);

        app(BenchmarkQueueConfiguration::class)->register();
        Event::listen(ResponseReceived::class, [AiProviderResponseCapture::class, 'handle']);

        Event::listen(JobQueued::class, function (JobQueued $event): void {
            app(AiWorkerWake::class)->wakeIfWorkerQueue(
                $event->queue,
                is_int($event->delay) ? $event->delay : null,
            );
        });

        Event::listen(BatchDispatched::class, function (BatchDispatched $event): void {
            $queue = $event->batch->options['queue'] ?? null;
            app(AiWorkerWake::class)->wakeIfWorkerQueue(is_string($queue) ? $queue : null);
        });
    }

    private function configurePolicies(): void
    {
        Gate::policy(Project::class, ProjectPolicy::class);
    }

    private function configureCliAuthRateLimiting(): void
    {
        RateLimiter::for('cli-pairings.store', function (Request $request): array {
            $fingerprint = (string) $request->input('fingerprint_hash');

            return [
                Limit::perMinute(30)->by('fingerprint:'.$fingerprint),
                Limit::perMinute(60)->by('ip:'.$request->ip()),
            ];
        });

        RateLimiter::for('cli-pairings.show', function (Request $request): array {
            $code = (string) $request->route('code');
            $pollToken = $request->header('X-Curlydots-Poll-Token') ?? $request->input('poll_token') ?? '';
            $pollToken = is_string($pollToken) ? $pollToken : '';

            return [
                Limit::perMinute(30)->by('pairing:'.$code.'|'.$pollToken),
                Limit::perMinute(600)->by('ip:'.$request->ip()),
            ];
        });

        RateLimiter::for('cli-pairings.cancel', function (Request $request): array {
            $code = (string) $request->route('code');
            $pollToken = $request->header('X-Curlydots-Poll-Token') ?? $request->input('poll_token') ?? '';
            $pollToken = is_string($pollToken) ? $pollToken : '';

            return [
                Limit::perMinute(5)->by('pairing:'.$code.'|'.$pollToken),
                Limit::perMinute(60)->by('ip:'.$request->ip()),
            ];
        });

        RateLimiter::for('cli-pair.status', function (Request $request): Limit {
            $code = (string) $request->route('code');
            $user = $request->user();
            $identifier = $user === null ? $request->ip() : $user->id;

            return Limit::perMinute(120)->by($code.'|'.$identifier);
        });

    }
}

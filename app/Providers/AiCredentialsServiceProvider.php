<?php

namespace App\Providers;

use App\Modules\AiCredentials\Contracts\TeamKeyEntitlement;
use App\Modules\AiCredentials\Logging\RedactingLogManager;
use App\Modules\AiCredentials\Services\SelfHostedTeamKeyEntitlement;
use App\Modules\AiCredentials\Services\TeamAiCredentialResolver;
use App\Modules\AiCredentials\Support\DatabaseKeyGuard;
use App\Modules\AiCredentials\Support\SecretRedactor;
use App\Modules\AiUsage\Contracts\AiCredentialResolver;
use App\Modules\AiUsage\Contracts\AiSecretDetector;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\ServiceProvider;

class AiCredentialsServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Stack traces must not carry argument values: PHP prints the first
        // characters of every string argument, which would include a key.
        ini_set('zend.exception_ignore_args', '1');

        $this->app->singleton(SecretRedactor::class);
        $this->app->singleton(DatabaseKeyGuard::class);
        $this->app->singleton(AiSecretDetector::class, static fn (Application $app): SecretRedactor => $app->make(SecretRedactor::class));
        $this->app->singleton('log', static fn (Application $app): RedactingLogManager => new RedactingLogManager($app));
        Facade::clearResolvedInstance('log');
        $this->app->bind(AiCredentialResolver::class, TeamAiCredentialResolver::class);
        $this->app->bindIf(TeamKeyEntitlement::class, SelfHostedTeamKeyEntitlement::class);

        $events = $this->app->make(Dispatcher::class);

        $this->redactFailedJobExceptions($events);
        $events->listen(ConnectionEstablished::class, function (ConnectionEstablished $event): void {
            $this->app->make(DatabaseKeyGuard::class)->guard($event->connection);
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $forget = fn () => $this->app->make(SecretRedactor::class)->forget();

        $this->app->terminating($forget);
        $this->app->make(Dispatcher::class)->listen(Looping::class, function () use ($forget): void {
            $forget();
        });
    }

    /**
     * Registered while providers register, so these listeners run before the ones
     * that write a failed job's exception to failed_jobs or to Horizon.
     */
    private function redactFailedJobExceptions(Dispatcher $events): void
    {
        $redact = function (JobExceptionOccurred|JobFailed $event): void {
            $this->app->make(SecretRedactor::class)->redactThrowable($event->exception);
        };

        $events->listen(JobExceptionOccurred::class, $redact);
        $events->listen(JobFailed::class, $redact);
    }
}

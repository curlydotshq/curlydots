<?php

use App\Models\Project;
use App\Modules\AiUsage\Jobs\SyncOpenAiCostsJob;
use App\Modules\Billing\Models\CreditHold;
use App\Modules\Translations\Jobs\CheckProjectTranslationsJob;
use App\Modules\Translations\Jobs\DispatchMissingTranslationsJob;
use App\Modules\Translations\Jobs\DispatchTranslationQuestionGroupingJob;
use App\Modules\Translations\Jobs\RepairTranslationsJob;
use App\Modules\Translations\Jobs\ResumeStalledAiTranslationBatchesJob;
use App\Modules\Translations\Jobs\SendTranslationQaDigestsJob;
use App\Modules\Translations\Models\AiTranslationOutput;
use App\Modules\Translations\Models\GithubWebhookDelivery;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

$checkTranslations = static fn () => Project::query()->pluck('id')->each(static fn (int $projectId) => CheckProjectTranslationsJob::dispatch($projectId));

// Cloud wakes sleeping environments for every distinct scheduled minute.
if (config('app.hourly_maintenance') || config('app.daily_maintenance')) {
    Schedule::dailyAt('05:00')->timezone('UTC')->group(function (): void {
        if (config('billing.enabled')) {
            Schedule::call(fn () => Bus::dispatchSync(new SyncOpenAiCostsJob))->name('Sync OpenAI costs');
        }

        Schedule::command('model:prune', ['--model' => [CreditHold::class, AiTranslationOutput::class, GithubWebhookDelivery::class]]);
    });

    $window = config('app.hourly_maintenance') ? Schedule::hourly() : Schedule::dailyAt('05:00');
    $window->timezone('UTC')->group(function () use ($checkTranslations): void {
        if (config('billing.enabled')) {
            if (config('app.hourly_maintenance')) {
                Schedule::command('billing:check-hosted-usage --current')->skip(fn (): bool => now('UTC')->hour === 5);
            }
        }

        if (config('billing.enabled')) {
            Schedule::command('billing:retry-declarations')->withoutOverlapping();
            Schedule::command('billing:report-overdue-holds');
        }

        Schedule::job(new ResumeStalledAiTranslationBatchesJob)->withoutOverlapping();
        Schedule::job(new DispatchTranslationQuestionGroupingJob)->withoutOverlapping();
        Schedule::job(new DispatchMissingTranslationsJob)->withoutOverlapping();
        Schedule::job(new RepairTranslationsJob)->name('Resume translation corrections');
        Schedule::call($checkTranslations)->name('Check translations');
        Schedule::job(new SendTranslationQaDigestsJob)->withoutOverlapping();
    });

    if (config('billing.enabled')) {
        Schedule::command('billing:check-hosted-usage')->dailyAt('05:00')->timezone('UTC');
    }

    return;
}

Schedule::job(new DispatchMissingTranslationsJob)
    ->everyThirtyMinutes()
    ->withoutOverlapping();

Schedule::job(new ResumeStalledAiTranslationBatchesJob)
    ->everyTenMinutes()
    ->withoutOverlapping();

Schedule::job(new DispatchTranslationQuestionGroupingJob)
    ->everyFiveMinutes()
    ->withoutOverlapping();

Schedule::job(new RepairTranslationsJob)
    ->name('Resume translation corrections')
    ->everyFiveMinutes();

Schedule::call($checkTranslations)
    ->name('Check translations')
    ->hourly();

Schedule::job(new SendTranslationQaDigestsJob)
    ->hourly()
    ->withoutOverlapping();

Schedule::command('model:prune', ['--model' => [CreditHold::class, AiTranslationOutput::class, GithubWebhookDelivery::class]])
    ->daily();

if (config('billing.enabled')) {
    Schedule::command('billing:retry-declarations')->everyTenMinutes()->withoutOverlapping();
    Schedule::command('billing:report-overdue-holds')->hourly();
    Schedule::job(SyncOpenAiCostsJob::class)->dailyAt('04:15')->timezone('UTC');
    Schedule::command('billing:check-hosted-usage --current')->hourlyAt(30);
    Schedule::command('billing:check-hosted-usage')->dailyAt('05:00')->timezone('UTC');
}

<?php

use Illuminate\Console\Scheduling\Schedule as Scheduler;
use Illuminate\Support\Facades\Schedule;

test('daily maintenance needs one wake and keeps the billing checks after both imports', function () {
    config()->set(['app.hourly_maintenance' => false, 'app.daily_maintenance' => true, 'billing.enabled' => true]);
    Schedule::swap(new Scheduler('UTC'));
    require base_path('routes/console.php');

    $events = Schedule::events();
    expect($events)->toHaveCount(11);
    foreach ($events as $event) {
        expect($event->expression)->toBe('0 5 * * *');
    }
    expect($events[0]->description)->toBe('Sync OpenAI costs')
        ->and($events[10]->command)->toContain('billing:check-hosted-usage')
        ->and($events[2]->command)->toContain('billing:retry-declarations');
});

test('hourly maintenance wakes on the hour and keeps costs and pruning daily', function () {
    config()->set(['app.hourly_maintenance' => true, 'app.daily_maintenance' => false, 'billing.enabled' => true]);
    Schedule::swap(new Scheduler('UTC'));
    require base_path('routes/console.php');

    $events = Schedule::events();
    expect($events)->toHaveCount(12);
    foreach ($events as $index => $event) {
        expect($event->expression)->toBe(in_array($index, [0, 1, 11], true) ? '0 5 * * *' : '0 * * * *');
    }
    expect($events[0]->description)->toBe('Sync OpenAI costs')
        ->and($events[1]->command)->toContain('model:prune')
        ->and($events[5]->description)->toContain('ResumeStalledAiTranslationBatchesJob')
        ->and($events[6]->description)->toContain('DispatchTranslationQuestionGroupingJob')
        ->and($events[7]->description)->toContain('DispatchMissingTranslationsJob')
        ->and($events[8]->description)->toBe('Resume translation corrections')
        ->and($events[9]->description)->toBe('Check translations')
        ->and($events[10]->description)->toContain('SendTranslationQaDigestsJob')
        ->and($events[11]->command)->toContain('billing:check-hosted-usage');
});

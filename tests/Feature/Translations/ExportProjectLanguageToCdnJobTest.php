<?php

use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use App\Modules\AiUsage\Data\AiTokenUsage;
use App\Modules\AiUsage\Enums\AiCredentialSource;
use App\Modules\Projects\Data\ProjectSettingsData;
use App\Modules\Projects\Services\ProjectSettingsService;
use App\Modules\Translations\Actions\StoreTranslationKeys;
use App\Modules\Translations\Enums\AiTranslationBatchItemStatus;
use App\Modules\Translations\Enums\AiTranslationBatchStatus;
use App\Modules\Translations\Jobs\ExportProjectLanguageToCdnJob;
use App\Modules\Translations\Models\AiTranslationBatch;
use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Models\TranslationValue;
use App\Modules\Translations\Repositories\TranslationKeyRepository;
use App\Modules\Translations\Services\AiBatch\AiBatchGateway;
use App\Modules\Translations\Services\AiBatch\AiBatchGatewayFactory;
use App\Modules\Translations\Services\AiBatch\AiBatchItemResult;
use App\Modules\Translations\Services\AiBatch\AiBatchState;
use App\Modules\Translations\Services\AiBatch\AiTranslationBatchService;
use App\Modules\Translations\Services\AiTranslationResultWriter;
use App\Modules\Translations\Services\Exports\SandboxExportFunctionService;
use App\Modules\Translations\Services\Exports\TranslationExportService;
use App\Modules\Translations\Services\ProjectTranslationService;
use Illuminate\Bus\UniqueLock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

uses(RefreshDatabase::class);

function configureCdnExportProject(array $translatedLanguages = ['fr'], string $format = 'json', string $transformer = ''): Project
{
    $team = Team::factory()->create();
    $project = Project::factory()->create(['team_id' => $team->id]);

    app(ProjectSettingsService::class)->saveForProject($project, new ProjectSettingsData(
        default_language: language_token('en'),
        translated_languages: array_map('language_token', $translatedLanguages),
        target_language_rules: [],
        translation_rules: 'Follow the glossary.',
        translation_context: 'Product UI.',
        cdn_output_format: $format,
        cdn_output_transformer: $transformer,
    ));

    return $project;
}

test('cdn export job always dispatches to the default queue with debounce delay and never the ai worker queue', function (): void {
    Queue::fake();
    Carbon::setTestNow('2026-12-29 10:00:00');
    config()->set('ai_credentials.worker.queue', 'ai-vault');
    config()->set('ai_translation.cdn_export.debounce_seconds', 12);

    $project = configureCdnExportProject(['fr']);

    ExportProjectLanguageToCdnJob::schedule($project->id, 'fr');

    Queue::assertPushedOn('default', ExportProjectLanguageToCdnJob::class);
    Queue::assertPushed(ExportProjectLanguageToCdnJob::class, function (ExportProjectLanguageToCdnJob $job) use ($project): bool {
        return $job->projectId === $project->id
            && $job->languageCode === language_token('fr')
            && $job->queue === 'default'
            && $job->delay instanceof Carbon
            && $job->delay->equalTo(Carbon::parse('2026-12-29 10:00:12'));
    });
    Queue::assertNotPushed(ExportProjectLanguageToCdnJob::class, fn (ExportProjectLanguageToCdnJob $job): bool => $job->queue === 'ai-vault');
});

test('debouncing deduplicates repeated dispatches per project and language until processing begins', function (): void {
    Queue::fake();

    $projectA = configureCdnExportProject(['fr', 'de']);
    $projectB = configureCdnExportProject(['fr']);

    for ($i = 0; $i < 100; $i++) {
        ExportProjectLanguageToCdnJob::schedule($projectA->id, $i % 2 === 0 ? 'fr' : language_token('fr'));
    }

    ExportProjectLanguageToCdnJob::schedule($projectA->id, 'de');
    ExportProjectLanguageToCdnJob::schedule($projectB->id, 'fr');

    Queue::assertPushed(ExportProjectLanguageToCdnJob::class, 3);
    Queue::assertPushed(
        ExportProjectLanguageToCdnJob::class,
        fn (ExportProjectLanguageToCdnJob $job): bool => $job->projectId === $projectA->id && $job->languageCode === language_token('fr'),
    );

    // ShouldBeUniqueUntilProcessing releases the lock once the worker starts handling the job,
    // allowing a new edit made during export to queue a follow-up export.
    (new UniqueLock(Cache::store()))->release(new ExportProjectLanguageToCdnJob($projectA->id, 'fr'));

    ExportProjectLanguageToCdnJob::schedule($projectA->id, 'fr');

    Queue::assertPushed(ExportProjectLanguageToCdnJob::class, 4);
});

test('ai result writer schedules a debounced cdn export on commit without waiting for finish', function (): void {
    Queue::fake();
    config()->set('ai_credentials.worker.queue', 'ai-vault');

    $project = configureCdnExportProject(['fr']);
    $key = TranslationKey::factory()->for($project)->create(['key' => 'greeting.hello']);
    $source = TranslationValue::factory()->for($key)->forLanguage(language_token('en'))->version(0)->create([
        'translation_value' => 'Hello',
    ]);

    $writer = app(AiTranslationResultWriter::class);

    // Conflicted write rolls back and does not schedule an export.
    expect(fn () => $writer->write($key, language_token('fr'), 'Bonjour', 99, $source->id))
        ->toThrow(ConflictHttpException::class);
    Queue::assertNotPushed(ExportProjectLanguageToCdnJob::class);

    // Successful write commits and schedules export immediately (even before finish()).
    $writer->write($key, language_token('fr'), 'Bonjour', 0, $source->id);

    Queue::assertPushedOn('default', ExportProjectLanguageToCdnJob::class);
    Queue::assertPushed(ExportProjectLanguageToCdnJob::class, 1);
    Queue::assertPushed(
        ExportProjectLanguageToCdnJob::class,
        fn (ExportProjectLanguageToCdnJob $job): bool => $job->projectId === $project->id
            && $job->languageCode === language_token('fr')
            && $job->queue === 'default',
    );
});

test('ai batch completion of many keys triggers only one cdn export job per project and language on default queue', function (): void {
    Queue::fake();
    config()->set('ai_credentials.worker.queue', 'ai-vault');
    config()->set('prism.providers.openai.api_key', 'test-platform-key');

    $project = configureCdnExportProject(['fr']);

    $batch = AiTranslationBatch::query()->create([
        'logical_job_id' => 'batch-cdn-test',
        'team_id' => null,
        'provider' => 'openai',
        'model' => 'gpt-6.1-terra',
        'credential_source' => AiCredentialSource::Platform,
        'credential_version' => null,
        'source_language' => language_token('en'),
        'target_language' => language_token('fr'),
        'provider_batch_id' => 'batch_123',
        'status' => AiTranslationBatchStatus::Submitted,
        'submitted_at' => now()->subMinute(),
    ]);

    $results = [];
    for ($i = 1; $i <= 25; $i++) {
        $key = TranslationKey::factory()->for($project)->create(['key' => "item.{$i}"]);
        $source = TranslationValue::factory()->for($key)->forLanguage(language_token('en'))->version(0)->create([
            'translation_value' => "Item {$i}",
        ]);
        $item = $batch->items()->create([
            'translation_key_id' => $key->id,
            'project_id' => $project->id,
            'team_id' => $project->team_id,
            'source_value_id' => $source->id,
            'source_context_hash' => null,
            'answered_question_id' => null,
            'target_version' => 0,
            'status' => AiTranslationBatchItemStatus::Pending,
        ]);
        $results[$item->customId()] = new AiBatchItemResult(
            translatedValue: "Article {$i}",
            usage: new AiTokenUsage(10, 5),
            providerRequestId: "req_{$i}",
        );
    }

    $gateway = Mockery::mock(AiBatchGateway::class);
    $gateway->shouldReceive('state')->once()->andReturn(AiBatchState::Ended);
    $gateway->shouldReceive('results')->once()->andReturn($results);
    $gateway->shouldReceive('discard')->once();

    $gatewayFactory = Mockery::mock(AiBatchGatewayFactory::class);
    $gatewayFactory->shouldReceive('gateway')->once()->andReturn($gateway);
    app()->instance(AiBatchGatewayFactory::class, $gatewayFactory);

    app(AiTranslationBatchService::class)->poll($batch);

    Queue::assertPushedOn('default', ExportProjectLanguageToCdnJob::class);
    Queue::assertPushed(ExportProjectLanguageToCdnJob::class, 1);
    Queue::assertPushed(
        ExportProjectLanguageToCdnJob::class,
        fn (ExportProjectLanguageToCdnJob $job): bool => $job->projectId === $project->id
            && $job->languageCode === language_token('fr')
            && $job->queue === 'default',
    );
});

test('manual translation updates schedule cdn export for changed source and target languages and skip unchanged or rolled back writes', function (): void {
    Queue::fake();
    config()->set('ai_credentials.worker.queue', 'ai-vault');

    $project = configureCdnExportProject(['fr', 'de']);
    $key = TranslationKey::factory()->for($project)->create(['key' => 'nav.home']);
    TranslationValue::factory()->for($key)->forLanguage(language_token('en'))->version(0)->create([
        'translation_value' => 'Home',
    ]);
    TranslationValue::factory()->for($key)->forLanguage(language_token('fr'))->version(0)->create([
        'translation_value' => 'Accueil',
    ]);

    $service = app(ProjectTranslationService::class);

    // Unchanged value does not queue export.
    $service->updateValues($key, [
        ['language_code' => language_token('en'), 'value' => 'Home', 'expected_version' => 0],
    ]);
    Queue::assertNotPushed(ExportProjectLanguageToCdnJob::class);

    // Version conflict rolls back transaction and does not queue export.
    expect(fn () => $service->updateValues($key, [
        ['language_code' => language_token('fr'), 'value' => 'Maison', 'expected_version' => 99],
    ]))->toThrow(ConflictHttpException::class);
    Queue::assertNotPushed(ExportProjectLanguageToCdnJob::class);

    // Updating both default (en) and target (fr) queues one export per changed language on default queue.
    $service->updateValues($key, [
        ['language_code' => language_token('en'), 'value' => 'Homepage', 'expected_version' => 0],
        ['language_code' => language_token('fr'), 'value' => 'Page d\'accueil', 'expected_version' => 0],
    ]);

    Queue::assertPushed(ExportProjectLanguageToCdnJob::class, 2);
    Queue::assertPushed(
        ExportProjectLanguageToCdnJob::class,
        fn (ExportProjectLanguageToCdnJob $job): bool => $job->projectId === $project->id
            && $job->languageCode === language_token('en')
            && $job->queue === 'default',
    );
    Queue::assertPushed(
        ExportProjectLanguageToCdnJob::class,
        fn (ExportProjectLanguageToCdnJob $job): bool => $job->projectId === $project->id
            && $job->languageCode === language_token('fr')
            && $job->queue === 'default',
    );
});

test('cli source push schedules cdn export for the project default language on the default queue', function (): void {
    Queue::fake();
    config()->set('ai_credentials.worker.queue', 'ai-vault');

    $project = configureCdnExportProject(['fr']);

    app(StoreTranslationKeys::class)->execute($project, [
        'entries' => [
            [
                'translationKey' => 'cta.signup',
                'sourceValue' => 'Sign up',
                'sourceLanguage' => 'en',
            ],
        ],
    ]);

    Queue::assertPushedOn('default', ExportProjectLanguageToCdnJob::class);
    Queue::assertPushed(ExportProjectLanguageToCdnJob::class, 1);
    Queue::assertPushed(
        ExportProjectLanguageToCdnJob::class,
        fn (ExportProjectLanguageToCdnJob $job): bool => $job->projectId === $project->id
            && $job->languageCode === language_token('en')
            && $job->queue === 'default',
    );
});

test('updating project cdn output format or transformer re-exports all configured languages', function (): void {
    Queue::fake();
    config()->set('ai_credentials.worker.queue', 'ai-vault');

    $project = configureCdnExportProject(['fr', 'de'], format: 'json');
    TranslationKey::factory()->for($project)->create(['key' => 'title']);

    $settingsService = app(ProjectSettingsService::class);

    // Changing only translation_rules does not trigger CDN re-export.
    $settingsService->update($project, [
        'default_language' => language_token('en'),
        'translated_languages' => [language_token('fr'), language_token('de')],
        'target_language_rules' => [],
        'translation_rules' => 'Updated rules only.',
        'translation_context' => 'Product UI.',
        'cdn_output_format' => 'json',
        'cdn_output_transformer' => '',
    ]);
    Queue::assertNotPushed(ExportProjectLanguageToCdnJob::class);

    // Changing cdn_output_format queues all configured languages (en, fr, de) on default queue.
    $settingsService->update($project, [
        'default_language' => language_token('en'),
        'translated_languages' => [language_token('fr'), language_token('de')],
        'target_language_rules' => [],
        'translation_rules' => 'Updated rules only.',
        'translation_context' => 'Product UI.',
        'cdn_output_format' => 'yaml',
        'cdn_output_transformer' => '',
    ]);

    Queue::assertPushed(ExportProjectLanguageToCdnJob::class, 3);
    foreach (['en', 'fr', 'de'] as $lang) {
        Queue::assertPushed(
            ExportProjectLanguageToCdnJob::class,
            fn (ExportProjectLanguageToCdnJob $job): bool => $job->projectId === $project->id
                && $job->languageCode === language_token($lang)
                && $job->queue === 'default',
        );
    }

    // Release unique locks, then verify changing cdn_output_transformer also re-exports.
    foreach (['en', 'fr', 'de'] as $lang) {
        (new UniqueLock(Cache::store()))->release(new ExportProjectLanguageToCdnJob($project->id, $lang));
    }

    $this->mock(SandboxExportFunctionService::class);

    $settingsService->update($project, [
        'default_language' => language_token('en'),
        'translated_languages' => [language_token('fr'), language_token('de')],
        'target_language_rules' => [],
        'translation_rules' => 'Updated rules only.',
        'translation_context' => 'Product UI.',
        'cdn_output_format' => 'yaml',
        'cdn_output_transformer' => 'function getOutputFiles() { return []; }',
    ]);

    Queue::assertPushed(ExportProjectLanguageToCdnJob::class, 6);
});

test('cdn export job writes exported file to storage and ignores missing project or unconfigured language', function (): void {
    Storage::fake();

    $project = configureCdnExportProject(['fr'], format: 'json');
    $key = TranslationKey::factory()->for($project)->create(['key' => 'greeting.hello']);
    TranslationValue::factory()->for($key)->forLanguage(language_token('fr'))->version(0)->create([
        'translation_value' => 'Bonjour',
    ]);

    (new ExportProjectLanguageToCdnJob($project->id, 'fr'))->handle(app(TranslationExportService::class));

    $path = sprintf('projects/%s/fr.json', $project->public_id);
    Storage::assertExists($path);
    expect(Storage::get($path))->toBe(json_encode(['greeting.hello' => 'Bonjour'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

    // Unconfigured language no-ops without throwing.
    (new ExportProjectLanguageToCdnJob($project->id, 'es'))->handle(app(TranslationExportService::class));
    Storage::assertMissing(sprintf('projects/%s/es.json', $project->public_id));

    // Deleted project no-ops without throwing.
    (new ExportProjectLanguageToCdnJob(999999, 'fr'))->handle(app(TranslationExportService::class));
});

test('api translation value update dispatches cdn export on default queue', function (): void {
    Queue::fake();
    config()->set('ai_credentials.worker.queue', 'ai-vault');

    $project = configureCdnExportProject(['fr']);
    $user = User::factory()->create();
    $project->team->users()->attach($user->id, ['role' => 'member']);

    $key = TranslationKey::factory()->for($project)->create(['key' => 'button.save']);
    TranslationValue::factory()->for($key)->forLanguage(language_token('en'))->version(0)->create([
        'translation_value' => 'Save',
    ]);

    $this->actingAs($user, 'sanctum')
        ->postJson("/api/teams/{$project->team->slug}/projects/{$project->slug}/translations/{$key->public_id}/values", [
            'translations' => [
                [
                    'language_code' => language_token('fr'),
                    'value' => 'Enregistrer',
                    'expected_version' => 0,
                ],
            ],
        ])
        ->assertOk();

    Queue::assertPushedOn('default', ExportProjectLanguageToCdnJob::class);
    Queue::assertPushed(ExportProjectLanguageToCdnJob::class, 1);
    Queue::assertPushed(
        ExportProjectLanguageToCdnJob::class,
        fn (ExportProjectLanguageToCdnJob $job): bool => $job->projectId === $project->id
            && $job->languageCode === language_token('fr')
            && $job->queue === 'default',
    );
});

test('mcp upsert schedules cdn export for the default language when source values change', function (): void {
    Queue::fake();
    config()->set('ai_credentials.worker.queue', 'ai-vault');

    $project = configureCdnExportProject(['fr']);

    app(ProjectTranslationService::class)->upsert($project, [
        ['key' => 'footer.copy', 'value' => 'All rights reserved'],
    ], translate: false);

    Queue::assertPushedOn('default', ExportProjectLanguageToCdnJob::class);
    Queue::assertPushed(ExportProjectLanguageToCdnJob::class, 1);
    Queue::assertPushed(
        ExportProjectLanguageToCdnJob::class,
        fn (ExportProjectLanguageToCdnJob $job): bool => $job->projectId === $project->id
            && $job->languageCode === language_token('en')
            && $job->queue === 'default',
    );
});

test('schedule defers unique lock acquisition until after commit so rollbacks never drop exports', function (): void {
    Queue::fake();

    $project = configureCdnExportProject(['fr']);
    $uniqueLock = new UniqueLock(Cache::store());

    try {
        DB::transaction(function () use ($project, $uniqueLock): void {
            ExportProjectLanguageToCdnJob::schedule($project->id, 'fr');

            // Lock must NOT be acquired while the transaction is still uncommitted.
            expect($uniqueLock->acquire(new ExportProjectLanguageToCdnJob($project->id, 'fr')))->toBeTrue();
            $uniqueLock->release(new ExportProjectLanguageToCdnJob($project->id, 'fr'));

            throw new RuntimeException('Simulated rollback');
        });
    } catch (RuntimeException) {
        // Expected rollback.
    }

    Queue::assertNotPushed(ExportProjectLanguageToCdnJob::class);

    // Subsequent committed schedule succeeds cleanly.
    DB::transaction(function () use ($project): void {
        ExportProjectLanguageToCdnJob::schedule($project->id, 'fr');
    });

    Queue::assertPushed(ExportProjectLanguageToCdnJob::class, 1);
});

test('without overlapping middleware prevents concurrent exports for the same project and language', function (): void {
    $project = configureCdnExportProject(['fr']);
    $job = new ExportProjectLanguageToCdnJob($project->id, 'fr');

    $middleware = $job->middleware();
    expect($middleware)->toHaveCount(1)
        ->and($middleware[0])->toBeInstanceOf(WithoutOverlapping::class);

    /** @var WithoutOverlapping $overlap */
    $overlap = $middleware[0];
    $lock = Cache::store()->lock($overlap->getLockKey($job), 60);
    expect($lock->get())->toBeTrue();

    $ran = false;
    try {
        $overlap->handle($job, function () use (&$ran): void {
            $ran = true;
        });
    } finally {
        $lock->release();
    }

    expect($ran)->toBeFalse();
});

test('re-adding a language with existing translations schedules cdn export for it', function (): void {
    Queue::fake();

    $project = configureCdnExportProject(['fr']);
    $key = TranslationKey::factory()->for($project)->create(['key' => 'greeting.hello']);
    TranslationValue::factory()->for($key)->forLanguage(language_token('de'))->version(0)->create([
        'translation_value' => 'Hallo',
    ]);

    app(ProjectSettingsService::class)->update($project, [
        'default_language' => language_token('en'),
        'translated_languages' => [language_token('fr'), language_token('de'), language_token('es')],
        'target_language_rules' => [],
        'translation_rules' => 'Follow the glossary.',
        'translation_context' => 'Product UI.',
        'cdn_output_format' => 'json',
        'cdn_output_transformer' => '',
    ]);

    // Only `de` had existing translations; `es` has none yet so it will export once AI finishes.
    Queue::assertPushed(ExportProjectLanguageToCdnJob::class, 1);
    Queue::assertPushed(
        ExportProjectLanguageToCdnJob::class,
        fn (ExportProjectLanguageToCdnJob $job): bool => $job->projectId === $project->id
            && $job->languageCode === language_token('de')
            && $job->queue === 'default',
    );
});

test('deleting a translation key schedules cdn export for affected languages', function (): void {
    Queue::fake();

    $project = configureCdnExportProject(['fr']);
    $key = TranslationKey::factory()->for($project)->create(['key' => 'obsolete.key']);
    TranslationValue::factory()->for($key)->forLanguage(language_token('en'))->version(0)->create([
        'translation_value' => 'Old',
    ]);
    TranslationValue::factory()->for($key)->forLanguage(language_token('fr'))->version(0)->create([
        'translation_value' => 'Ancien',
    ]);

    app(TranslationKeyRepository::class)->delete($key);

    Queue::assertPushed(ExportProjectLanguageToCdnJob::class, 2);
});

test('zero debounce dispatches immediately and storage failures propagate for retry', function (): void {
    Queue::fake();
    config()->set('ai_translation.cdn_export.debounce_seconds', 0);

    $project = configureCdnExportProject(['fr']);

    ExportProjectLanguageToCdnJob::schedule($project->id, 'fr');

    Queue::assertPushed(
        ExportProjectLanguageToCdnJob::class,
        fn (ExportProjectLanguageToCdnJob $job): bool => $job->projectId === $project->id && $job->delay === null,
    );

    $exportService = Mockery::mock(TranslationExportService::class);
    $exportService->shouldReceive('export')->once()->andThrow(new RuntimeException('R2 unavailable'));

    expect(fn () => (new ExportProjectLanguageToCdnJob($project->id, 'fr'))->handle($exportService))
        ->toThrow(RuntimeException::class, 'R2 unavailable');
});

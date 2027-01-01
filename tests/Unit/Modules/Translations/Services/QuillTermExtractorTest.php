<?php

use App\Models\Project;
use App\Modules\Translations\Exceptions\QuillBusyException;
use App\Modules\Translations\Jobs\CheckTranslationQualityJob;
use App\Modules\Translations\Jobs\RunInitialImportAnalysisJob;
use App\Modules\Translations\Jobs\WarmQuillTermsJob;
use App\Modules\Translations\Models\TranslationGlossary;
use App\Modules\Translations\Models\TranslationGlossaryEntry;
use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Models\TranslationValue;
use App\Modules\Translations\Services\QuillRunner;
use App\Modules\Translations\Services\QuillTermExtractor;
use App\Modules\Translations\Services\TermExtractionService;
use App\Modules\Translations\Services\TranslationContextService;
use App\Modules\Translations\Services\UserGlossary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

uses(RefreshDatabase::class);

test('partial imports preserve cached terms and their aliases across targets', function () {
    $project = Project::factory()->create();
    $service = app(TermExtractionService::class);
    $service->extractMeaningful($project, ['The due dates'], 'en');
    $service->extractMeaningful($project, ['Projects'], 'en');
    $aliases = [];
    $rows = $service->cachedGlossaryTerms($project, ['The due dates', 'Projects'], 'en', $aliases);
    expect($rows[0])->toContain('due date')
        ->and($rows[1])->toContain('project')
        ->and($aliases)->toHaveKey('due dates', 'due date');
});

test('quill groups noun phrases for the glossary and preserves context extraction', function () {
    $project = Project::factory()->create();
    $service = app(TermExtractionService::class);
    $texts = ['one' => 'The due dates', 'two' => 'The due dates', 'hidden' => '{{customer}}', 'split' => 'Project {{count}} managers'];
    $context = $service->extractForProject($project, ['Delete projects'], 'en');
    $terms = $service->extractMeaningful($project, $texts, 'en-US');
    expect($terms['one'])->toContain('due date')
        ->and($terms['two'])->toBe($terms['one'])
        ->and($terms['hidden'])->toBe([])
        ->and($terms['split'])->not->toContain('project manager', 'count')
        ->and($service->extractMeaningful($project, array_reverse($texts, true), 'en-US'))->toBe(array_reverse($terms, true))
        ->and($context[0])->toContain('delete', 'project');
    TranslationGlossary::factory()->create([
        'project_id' => $project->id,
        'terms' => ['due date' => ['translation' => 'Fälligkeitsdatum', 'meaning' => null]],
    ]);
    $key = TranslationKey::factory()->create(['project_id' => $project->id]);
    $prompt = app(TranslationContextService::class)->buildExamples($key, 'en', 'de', $texts['one']);
    expect(array_column($prompt['suggestions'], 'term'))->toBe(['due date']);
});

test('quill keeps agreement inside phrases', function (string $language, string $text) {
    $rows = app(QuillTermExtractor::class)->extract(new Project, [$text], $language);
    expect($rows[0])->toContain(mb_strtolower($text));
})->with([
    ['de', 'Neue Aufgabe'],
    ['fr', 'Nouvelle tâche'],
    ['es', 'Tarea relacionada'],
]);

test('incomplete analysis cannot buy terms and resumes at the first missing text', function () {
    $project = Project::factory()->create();
    $runner = $this->mock(QuillRunner::class);
    $runner->shouldReceive('run')->once()->with('en', ['Projects', 'Users'])->andReturn([[['project', 'projects']]]);
    $runner->shouldReceive('run')->once()->with('en', ['Users'])->andReturn([[['user', 'users']]]);
    $texts = ['Projects', 'Users'];
    $service = app(TermExtractionService::class);
    $more = false;
    $aliases = [];
    expect($service->extractMeaningful($project, $texts, 'en', $aliases, $more))->toBeNull()
        ->and($more)->toBeTrue()
        ->and($service->extractMeaningful($project, $texts, 'en', $aliases, $more))->toBe([['project'], ['user']])
        ->and($more)->toBeFalse();
});

test('a user decision covers its inflected phrase without suppressing individual words', function () {
    $entry = new TranslationGlossaryEntry;
    $entry->term = 'Due dates';
    $terms = app(UserGlossary::class)
        ->settledTerms(collect([$entry]), [['date', 'due date']], ['due dates' => 'due date']);
    expect($terms)->toBe(['due dates' => true, 'due date' => true]);
});

test('a failed inference is retried and a valid empty result is cached', function () {
    $project = Project::factory()->create();
    $runner = $this->mock(QuillRunner::class);
    $runner->shouldReceive('run')->once()->with('en', ['Cancel', 'Projects'])->andReturn([[], null]);
    $runner->shouldReceive('run')->once()->with('en', ['Projects'])->andReturn([[['project', 'projects']]]);
    $service = app(TermExtractionService::class);
    expect($service->extractMeaningful($project, ['Cancel', 'Projects'], 'en'))->toBeNull()
        ->and($service->extractMeaningful($project, ['Cancel', 'Projects'], 'en'))->toBe([[], ['project']]);
});

test('long source messages retain terms beyond the first eight KiB', function () {
    $text = str_repeat('This is a sentence. ', 440).'The workspace.';
    $rows = app(QuillTermExtractor::class)->extract(new Project, [$text], 'en');
    expect($rows[0])->toContain('workspace');
});

/**
 * Gives the test a lock file of its own, so a Quill run of a local worker cannot disturb it.
 *
 * @return resource the lock, held like another run would
 */
function quillRunOfAnotherProcess(): mixed
{
    $storage = sys_get_temp_dir().'/quill-lock-'.Str::random(8);
    File::ensureDirectoryExists($storage.'/framework');
    app()->useStoragePath($storage);
    $file = fopen($storage.'/framework/quill.lock', 'c');
    flock($file, LOCK_EX);

    return $file;
}

test('a run does not start while another process runs Quill, and waits only as long as it is told', function (int $waitSeconds) {
    Sleep::fake();
    $otherRun = quillRunOfAnotherProcess();
    $this->mock(QuillRunner::class)->shouldNotReceive('run');

    expect(fn () => app(TermExtractionService::class)->extractMeaningful(Project::factory()->create(), ['Projects'], 'en', waitSeconds: $waitSeconds))
        ->toThrow(QuillBusyException::class);
    Sleep::assertSleptTimes($waitSeconds);
    fclose($otherRun);
})->with([0, 10]);

test('the run of a killed worker keeps others out until it ends too', function () {
    fclose(quillRunOfAnotherProcess());
    $worker = new Process([PHP_BINARY, '-r', <<<'PHP'
        $lock = fopen($argv[1], 'c');
        flock($lock, LOCK_EX);
        $run = proc_open(['sleep', '30'], [], $pipes);
        echo proc_get_status($run)['pid'].PHP_EOL;
        sleep(30);
        PHP, storage_path('framework/quill.lock')]);
    $worker->start();
    $worker->waitUntil(fn (string $type, string $output): bool => str_contains($output, PHP_EOL));
    $runId = (int) $worker->getOutput();
    $this->mock(QuillRunner::class)->shouldReceive('run')->once()->andReturn([[['project', 'projects']]]);
    $project = Project::factory()->create();
    $service = app(TermExtractionService::class);

    $worker->signal(SIGKILL);
    while ($worker->isRunning()) {
        usleep(10_000);
    }
    expect(fn () => $service->extractMeaningful($project, ['Projects'], 'en'))->toThrow(QuillBusyException::class);

    posix_kill($runId, SIGKILL);
    // The wait covers the moment the system needs to end the process.
    expect($service->extractMeaningful($project, ['Projects'], 'en', waitSeconds: 5))->toBe([['project']]);
});

test('a run that waited uses the terms the other run found', function () {
    Sleep::fake();
    $otherRun = quillRunOfAnotherProcess();
    $project = Project::factory()->create();
    $this->mock(QuillRunner::class)->shouldReceive('run')->once()->andReturn([[['project', 'projects']]]);
    $service = app(TermExtractionService::class);
    $isFirstSleep = true;
    Sleep::whenFakingSleep(function () use (&$isFirstSleep, $otherRun, $project, $service): void {
        if ($isFirstSleep) {
            $isFirstSleep = false;
            flock($otherRun, LOCK_UN);
            $service->extractMeaningful($project, ['Projects'], 'en');
        }
    });

    expect($service->extractMeaningful($project, ['Projects'], 'en', waitSeconds: 10))->toBe([['project']]);
    Sleep::assertSleptTimes(1);
    fclose($otherRun);
});

test('the lock is free again after a run fails', function () {
    fclose(quillRunOfAnotherProcess());
    $project = Project::factory()->create();
    $runner = $this->mock(QuillRunner::class);
    $runner->shouldReceive('run')->once()->andThrow(new RuntimeException('Broken.'));
    $runner->shouldReceive('run')->once()->andReturn([[['project', 'projects']]]);
    $service = app(TermExtractionService::class);

    expect(fn () => $service->extractMeaningful($project, ['Projects'], 'en'))->toThrow(RuntimeException::class, 'Broken.')
        ->and($service->extractMeaningful($project, ['Projects'], 'en'))->toBe([['project']]);
});

/**
 * @param  class-string  $jobClass
 */
function glossaryJob(string $jobClass): WarmQuillTermsJob|RunInitialImportAnalysisJob
{
    $project = Project::factory()->create();
    foreach (['Projects', 'Open projects', 'Delete projects'] as $text) {
        $key = TranslationKey::factory()->create(['project_id' => $project->id]);
        foreach (['en', 'de'] as $language) {
            TranslationValue::factory()->create([
                'translation_key_id' => $key->id,
                'language_code' => language_token($language),
                'translation_value' => $text,
            ]);
        }
    }
    $job = $jobClass === WarmQuillTermsJob::class
        ? new WarmQuillTermsJob($project->id, language_token('en'))
        : new RunInitialImportAnalysisJob($project->id, language_token('en'), language_token('de'));

    return $job->withFakeQueueInteractions();
}

test('a glossary job that finds Quill busy leaves its worker at once and comes back while the server is awake', function (string $jobClass, int $attempt, int $delay) {
    Queue::fake();
    Sleep::fake();
    $job = glossaryJob($jobClass);
    $job->job->attempts = $attempt;
    $otherRun = quillRunOfAnotherProcess();
    $this->mock(QuillRunner::class)->shouldNotReceive('run');

    app()->call([$job, 'handle']);

    $job->assertReleased($delay);
    Sleep::assertNeverSlept();
    Queue::assertNothingPushed();
    fclose($otherRun);
})->with([WarmQuillTermsJob::class, RunInitialImportAnalysisJob::class])->with([[1, 15], [20, 60], [149, 60]]);

test('a glossary job that made progress goes on after a second', function (string $jobClass) {
    Queue::fake();
    fclose(quillRunOfAnotherProcess());
    $job = glossaryJob($jobClass);
    $this->mock(QuillRunner::class)->shouldReceive('run')->once()->andReturn([[['project', 'projects']]]);

    app()->call([$job, 'handle']);

    $job->assertReleased(1);
})->with([WarmQuillTermsJob::class, RunInitialImportAnalysisJob::class]);

test('imported translations are checked without a glossary when the import job cannot try again', function (int $attempt, ?string $connection) {
    Queue::fake();
    $job = glossaryJob(RunInitialImportAnalysisJob::class);
    $job->job->attempts = $attempt;
    (fn () => $this->connectionName = $connection)->call($job->job);
    $otherRun = quillRunOfAnotherProcess();

    app()->call([$job, 'handle']);

    $job->assertNotReleased();
    Queue::assertPushed(CheckTranslationQualityJob::class);
    fclose($otherRun);
})->with(['last try' => [150, 'database'], 'sync connection' => [1, 'sync']]);

test('a glossary job does not release itself on the sync connection, which would keep its unique lock', function () {
    $job = glossaryJob(WarmQuillTermsJob::class);
    (fn () => $this->connectionName = 'sync')->call($job->job);
    $otherRun = quillRunOfAnotherProcess();

    app()->call([$job, 'handle']);

    $job->assertNotReleased();
    fclose($otherRun);
});

test('an import job comes back while the server is awake and cannot exceed what the jobs table counts', function () {
    $this->freezeTime();
    $job = glossaryJob(RunInitialImportAnalysisJob::class);
    $triesOfKilledWorkers = (int) ceil(now()->diffInSeconds($job->retryUntil()) / config('queue.connections.database.retry_after'));

    expect(max($job->backoff))->toBeLessThanOrEqual(60)
        ->and($job->tries + $triesOfKilledWorkers)->toBeLessThan(255);
});

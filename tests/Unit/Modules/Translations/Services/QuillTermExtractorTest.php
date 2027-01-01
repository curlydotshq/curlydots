<?php

use App\Models\Project;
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
use Illuminate\Support\Sleep;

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

test('only one Quill run starts at a time, and a run that waits too long is left for later', function () {
    Sleep::fake();
    $project = Project::factory()->create();
    $this->mock(QuillRunner::class)->shouldNotReceive('run');
    $otherRun = fopen(storage_path('framework/quill.lock'), 'c');
    flock($otherRun, LOCK_EX);
    $more = false;
    $aliases = [];

    try {
        expect(app(TermExtractionService::class)->extractMeaningful($project, ['Projects'], 'en', $aliases, $more))->toBeNull()
            ->and($more)->toBeTrue();
        Sleep::assertSleptTimes(30);
    } finally {
        fclose($otherRun);
    }
});

test('a run that waited uses the terms the other run found', function () {
    Sleep::fake();
    $project = Project::factory()->create();
    $service = app(TermExtractionService::class);
    $this->mock(QuillRunner::class)->shouldReceive('run')->once()->andReturn([[['project', 'projects']]]);
    $otherRun = fopen(storage_path('framework/quill.lock'), 'c');
    flock($otherRun, LOCK_EX);
    $isFirstSleep = true;
    Sleep::whenFakingSleep(function () use (&$isFirstSleep, $otherRun, $project): void {
        if ($isFirstSleep) {
            $isFirstSleep = false;
            flock($otherRun, LOCK_UN);
            app(TermExtractionService::class)->extractMeaningful($project, ['Projects'], 'en');
        }
    });

    expect($service->extractMeaningful($project, ['Projects'], 'en'))->toBe([['project']]);
    Sleep::assertSleptTimes(1);
    fclose($otherRun);
});

test('the lock is free again after a run fails', function () {
    Sleep::fake();
    $project = Project::factory()->create();
    $runner = $this->mock(QuillRunner::class);
    $runner->shouldReceive('run')->once()->andThrow(new RuntimeException('Broken.'));
    $runner->shouldReceive('run')->once()->andReturn([[['project', 'projects']]]);
    $service = app(TermExtractionService::class);

    expect(fn () => $service->extractMeaningful($project, ['Projects'], 'en'))->toThrow(RuntimeException::class, 'Broken.')
        ->and($service->extractMeaningful($project, ['Projects'], 'en'))->toBe([['project']]);
    Sleep::assertNeverSlept();
});

test('glossary jobs come back after 30 seconds while another run keeps the lock', function (string $jobClass) {
    Sleep::fake();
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
    $this->mock(QuillRunner::class)->shouldNotReceive('run');
    $job = $jobClass === WarmQuillTermsJob::class
        ? new WarmQuillTermsJob($project->id, language_token('en'))
        : new RunInitialImportAnalysisJob($project->id, language_token('en'), language_token('de'));
    $job->withFakeQueueInteractions();
    $otherRun = fopen(storage_path('framework/quill.lock'), 'c');
    flock($otherRun, LOCK_EX);

    try {
        app()->call([$job, 'handle']);
    } finally {
        fclose($otherRun);
    }

    $job->assertReleased(30);
})->with([WarmQuillTermsJob::class, RunInitialImportAnalysisJob::class]);

<?php

use App\Models\Project;
use App\Modules\Translations\Models\TranslationGlossary;
use App\Modules\Translations\Models\TranslationGlossaryEntry;
use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Services\QuillRunner;
use App\Modules\Translations\Services\QuillTermExtractor;
use App\Modules\Translations\Services\TermExtractionService;
use App\Modules\Translations\Services\TranslationContextService;
use App\Modules\Translations\Services\UserGlossary;
use Illuminate\Foundation\Testing\RefreshDatabase;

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

<?php

use App\Modules\Benchmarks\Enums\BenchmarkResultStatus;
use App\Modules\Benchmarks\Exceptions\InvalidBenchmarkJudgmentException;
use App\Modules\Benchmarks\Models\BenchmarkCase;
use App\Modules\Benchmarks\Models\BenchmarkDataset;
use App\Modules\Benchmarks\Models\BenchmarkPipeline;
use App\Modules\Benchmarks\Models\BenchmarkResult;
use App\Modules\Benchmarks\Models\BenchmarkRun;
use App\Modules\Benchmarks\Services\BenchmarkJudgmentValidator;
use App\Modules\Benchmarks\Services\BenchmarkRunSummarizer;
use App\Modules\Benchmarks\Services\PlaceholderIntegrityChecker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Benchmarks\BenchmarkFixtures;
use Tests\Feature\Benchmarks\FakeBenchmarkModelClient;

uses(RefreshDatabase::class);

beforeEach(function () {
    BenchmarkFixtures::configureProviders();
});

/**
 * @param  list<\App\Modules\Benchmarks\Services\BenchmarkModelResponse>  $responses
 */
function judgeSingleCase(string $source, string $reference, string $candidate, array $responses): BenchmarkResult
{
    [$user, $team] = BenchmarkFixtures::memberWithTeam();
    $dataset = BenchmarkDataset::factory()->forTeam($team)->create();
    BenchmarkCase::factory()->forDataset($dataset)->withText($source, [$reference])->create();
    $pipeline = BenchmarkPipeline::factory()->forTeam($team)->create();
    $run = BenchmarkFixtures::createRun($team, $user, $dataset, $pipeline);

    BenchmarkFixtures::fakeClient()->push(FakeBenchmarkModelClient::translation($candidate), ...$responses);
    BenchmarkFixtures::runJobs($run);

    return $run->results()->firstOrFail();
}

test('a valid paraphrase judged acceptable stays acceptable despite differing from the reference', function () {
    $result = judgeSingleCase(
        'Your changes have been saved.',
        'Deine Änderungen wurden gespeichert.',
        'Die Änderungen sind gespeichert.',
        [FakeBenchmarkModelClient::judgment('acceptable')],
    );

    expect($result->status)->toBe(BenchmarkResultStatus::Completed);
    expect($result->auto_verdict)->toBe('acceptable');
    expect($result->auto_errors)->toBe([]);
});

test('a flipped negation judged major is reported as a major error', function () {
    $result = judgeSingleCase(
        'You do not have permission to edit this document.',
        'Sie haben keine Berechtigung, dieses Dokument zu bearbeiten.',
        'Sie haben die Berechtigung, dieses Dokument zu bearbeiten.',
        [FakeBenchmarkModelClient::judgment('major', [[
            'category' => 'negation',
            'severity' => 'major',
            'span' => 'haben die Berechtigung',
            'explanation' => 'The negation was dropped, reversing the meaning.',
        ]])],
    );

    expect($result->auto_verdict)->toBe('major');
    expect($result->auto_errors[0])->toMatchArray(['category' => 'negation', 'severity' => 'major', 'source' => 'judge']);

    $summary = app(BenchmarkRunSummarizer::class)->summarize($result->run->results()->get());
    expect($summary['effective']['major_or_critical_rate'])->toEqual(1);
});

test('malformed or inconsistent judgments fail instead of passing', function (?array $structured) {
    $result = judgeSingleCase('Hello', 'Hallo', 'Hallo', [FakeBenchmarkModelClient::raw($structured)]);

    expect($result->status)->toBe(BenchmarkResultStatus::Failed);
    expect($result->failure_stage)->toBe('judge');
    expect($result->auto_verdict)->toBeNull();
    expect($result->effectiveVerdict())->toBeNull();
    expect($result->judge_output['raw'])->toBe($structured);
    expect($result->judge_prompt_tokens)->toBe(300);
})->with([
    'no structured output' => [null],
    'missing verdict' => [['rationale' => 'x', 'errors' => []]],
    'unknown verdict' => [['verdict' => 'pass', 'rationale' => 'x', 'errors' => []]],
    'errors not a list' => [['verdict' => 'acceptable', 'rationale' => 'x', 'errors' => 'none']],
    'unknown category' => [['verdict' => 'minor', 'rationale' => 'x', 'errors' => [['category' => 'vibes', 'severity' => 'minor', 'span' => '', 'explanation' => 'x']]]],
    'unknown severity' => [['verdict' => 'minor', 'rationale' => 'x', 'errors' => [['category' => 'grammar', 'severity' => 'tiny', 'span' => '', 'explanation' => 'x']]]],
    'empty explanation' => [['verdict' => 'minor', 'rationale' => 'x', 'errors' => [['category' => 'grammar', 'severity' => 'minor', 'span' => '', 'explanation' => ' ']]]],
    'acceptable with major error' => [['verdict' => 'acceptable', 'rationale' => 'x', 'errors' => [['category' => 'negation', 'severity' => 'major', 'span' => 'x', 'explanation' => 'flipped']]]],
    'minor verdict hiding critical error' => [['verdict' => 'minor', 'rationale' => 'x', 'errors' => [['category' => 'number_or_unit', 'severity' => 'critical', 'span' => '10', 'explanation' => 'wrong amount']]]],
    'major verdict without errors' => [['verdict' => 'major', 'rationale' => 'x', 'errors' => []]],
    'needs context with critical error' => [['verdict' => 'needs_context', 'rationale' => 'x', 'errors' => [['category' => 'mistranslation', 'severity' => 'critical', 'span' => 'x', 'explanation' => 'x']]]],
]);

test('judgment validator accepts consistent needs_context and minor judgments', function () {
    $validator = new BenchmarkJudgmentValidator;

    expect($validator->validate(['verdict' => 'needs_context', 'rationale' => 'Ambiguous label.', 'errors' => []])['verdict'])->toBe('needs_context');
    expect($validator->validate(['verdict' => 'minor', 'rationale' => 'ok', 'errors' => [
        ['category' => 'fluency', 'severity' => 'minor', 'span' => 'x', 'explanation' => 'Slightly awkward.'],
    ]])['errors'])->toHaveCount(1);

    expect(fn () => $validator->validate(['verdict' => 'acceptable', 'rationale' => 'x', 'errors' => [
        ['category' => 'fluency', 'severity' => 'minor', 'span' => 'x', 'explanation' => 'y'],
    ]]))->toThrow(InvalidBenchmarkJudgmentException::class);
});

test('deterministic placeholder check escalates broken placeholders but ignores locale number formatting', function () {
    $checker = new PlaceholderIntegrityChecker;

    expect($checker->check('{count} items selected', '{count} Elemente ausgewählt'))->toBe([]);
    expect($checker->check('The Pro plan costs $1,200.50 per year.', 'Der Pro-Tarif kostet 1.200,50 $ pro Jahr.'))->toBe([]);
    expect($checker->check('Click <strong>Publish</strong>', 'Klicke auf <strong class="x">Veröffentlichen</strong>'))->toBe([]);
    expect($checker->check('Hello :name, you have %d messages', 'Hallo :name, du hast %d Nachrichten'))->toBe([]);
    expect($checker->check('{count} of {total}', '{total} von {count}'))->toBe([]);
    expect($checker->check('Note: this is plain text', 'Hinweis: das ist reiner Text'))->toBe([]);

    $introduced = $checker->check('Save your changes', 'Speichere {count} Änderungen <br>');
    expect($introduced)->toHaveCount(1);
    expect($introduced[0]['severity'])->toBe('major');
    expect($introduced[0]['explanation'])->toContain('unexpected')->toContain('{count}')->toContain('<br>');

    expect($checker->check('Total: 1,200.50 €', 'Summe: 1.200,50 €'))->toBe([]);

    $missing = $checker->check('{count} items selected', '{anzahl} Elemente ausgewählt');
    expect($missing)->toHaveCount(1);
    expect($missing[0]['severity'])->toBe('major');
    expect($missing[0]['explanation'])->toContain('{count}');

    expect($checker->check('{{name}} and {{name}}', '{{name}}'))->toHaveCount(1);

    $result = judgeSingleCase('{count} items selected', '{count} Elemente ausgewählt', 'Elemente ausgewählt', [FakeBenchmarkModelClient::judgment('acceptable')]);

    expect($result->auto_verdict)->toBe('major');
    expect(collect($result->auto_errors)->pluck('source')->all())->toBe(['deterministic']);
});

test('rates keep failed, pending and unjudged cases in the denominator', function () {
    $run = BenchmarkRun::factory()->create();
    $results = BenchmarkResult::factory()->state(['benchmark_run_id' => $run->id]);

    $results->judged('acceptable')->create();
    $results->judged('acceptable')->create(['direction' => 'de-en']);
    $results->judged('critical')->create();
    $results->judged('minor')->create(['direction' => 'de-en']);
    $results->failedAt('execution')->create();
    $results->failedAt('judge')->create(['final_translation' => 'x']);
    $results->create(['status' => BenchmarkResultStatus::Pending]);
    $results->create(['status' => BenchmarkResultStatus::Processing]);

    $summary = app(BenchmarkRunSummarizer::class)->summarize($run->results()->get());

    expect($summary['total'])->toBe(8);
    expect($summary['effective']['acceptable_rate'])->toEqual(0.25);
    expect($summary['effective']['major_or_critical_rate'])->toEqual(0.125);
    expect($summary['effective']['counts'])->toMatchArray(['acceptable' => 2, 'minor' => 1, 'critical' => 1, 'unjudged' => 4]);
    expect($summary['execution_failures'])->toBe(1);
    expect($summary['judge_failures'])->toBe(1);
    expect($summary['finished'])->toBe(6);
    expect($summary['by_direction']['de-en']['total'])->toBe(2);
    expect($summary['by_direction']['de-en']['effective']['acceptable_rate'])->toEqual(0.5);
    expect($summary['by_direction']['en-de']['effective']['acceptable_rate'])->toEqual(round(1 / 6, 4));
    expect($summary['usage']['pipeline_cost'])->toBeNull();
});

test('human review supersedes the auto verdict while both remain stored', function () {
    [$user, $team] = BenchmarkFixtures::memberWithTeam();
    $run = BenchmarkRun::factory()->forTeam($team)->create();
    $result = BenchmarkResult::factory()->judged('acceptable')->create(['benchmark_run_id' => $run->id]);
    $url = "/api/teams/{$team->slug}/benchmarks/runs/{$run->public_id}/results/{$result->public_id}/reviews";

    $this->actingAs($user, 'sanctum')->postJson($url, ['decision' => 'major', 'notes' => 'Wrong object.'])
        ->assertCreated()
        ->assertJsonPath('data.human_verdict', 'major')
        ->assertJsonPath('data.judge.verdict', 'acceptable')
        ->assertJsonPath('data.effective_verdict', 'major');

    $this->actingAs($user, 'sanctum')->postJson($url, ['decision' => 'acceptable', 'preference_only' => true, 'notes' => 'I would phrase it differently.'])
        ->assertCreated()
        ->assertJsonPath('data.effective_verdict', 'acceptable');

    $result->refresh();
    expect($result->auto_verdict)->toBe('acceptable');
    expect($result->human_reviews)->toHaveCount(2);
    expect(array_column($result->human_reviews, 'decision'))->toBe(['major', 'acceptable']);
    expect($result->human_reviews[1]['preference_only'])->toBeTrue();
    expect($result->human_reviews[0]['reviewer_id'])->toBe($user->public_id);

    $this->actingAs($user, 'sanctum')->postJson($url, ['decision' => 'minor', 'preference_only' => true])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['preference_only']);
});

test('alternatives are approved only with an explicit acceptable review and never alter run snapshots', function () {
    [$user, $team] = BenchmarkFixtures::memberWithTeam();
    $dataset = BenchmarkDataset::factory()->forTeam($team)->create();
    $case = BenchmarkCase::factory()->forDataset($dataset)->withText('Save', ['Speichern'])->create();
    $pipeline = BenchmarkPipeline::factory()->forTeam($team)->create();
    $run = BenchmarkFixtures::createRun($team, $user, $dataset, $pipeline);

    BenchmarkFixtures::fakeClient()->push(
        FakeBenchmarkModelClient::translation('Sichern'),
        FakeBenchmarkModelClient::judgment('minor', [['category' => 'terminology', 'severity' => 'minor', 'span' => 'Sichern', 'explanation' => 'Unusual term.']]),
    );
    BenchmarkFixtures::runJobs($run);

    $result = $run->results()->firstOrFail();
    $url = "/api/teams/{$team->slug}/benchmarks/runs/{$run->public_id}/results/{$result->public_id}/reviews";
    $this->actingAs($user, 'sanctum');

    $this->postJson($url, ['decision' => 'minor', 'approve_reference' => true])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['approve_reference']);

    expect($case->fresh()->references)->toHaveCount(1);
    expect($dataset->fresh()->version)->toBe(1);
    expect($result->fresh()->human_reviews)->toBe([]);

    $this->postJson($url, ['decision' => 'acceptable'])->assertCreated();
    expect($case->fresh()->references)->toHaveCount(1);
    expect($dataset->fresh()->version)->toBe(1);

    $approved = $this->postJson($url, ['decision' => 'acceptable', 'approve_reference' => true, 'reference_text' => 'Sichern ']);
    $approved->assertCreated()->assertJsonPath('data.human_reviews.1.approved_reference.dataset_version', 2);

    $references = $case->fresh()->references;
    expect($references)->toHaveCount(2);
    expect($references[1])->toMatchArray([
        'text' => 'Sichern',
        'status' => 'human_verified',
        'origin' => 'review_approved',
        'approved_by_user_id' => $user->public_id,
        'source_result_id' => $result->public_id,
    ]);
    expect($dataset->fresh()->version)->toBe(2);

    $result->refresh();
    expect($result->case_snapshot['references'])->toHaveCount(1);
    expect($result->auto_verdict)->toBe('minor');
    expect($run->fresh()->dataset_version)->toBe(1);

    $summary = $this->getJson("/api/teams/{$team->slug}/benchmarks/runs/{$run->public_id}")->json('data.run.summary');
    expect($summary['auto']['counts']['minor'])->toBe(1);
    expect($summary['effective']['counts']['acceptable'])->toBe(1);
    expect($summary['reviewed'])->toBe(1);
});

test('results without a candidate cannot be reviewed', function () {
    [$user, $team] = BenchmarkFixtures::memberWithTeam();
    $run = BenchmarkRun::factory()->forTeam($team)->create();
    $result = BenchmarkResult::factory()->failedAt('execution')->create(['benchmark_run_id' => $run->id]);

    $this->actingAs($user, 'sanctum')
        ->postJson("/api/teams/{$team->slug}/benchmarks/runs/{$run->public_id}/results/{$result->public_id}/reviews", ['decision' => 'critical'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['decision']);
});

test('run results can be filtered by effective verdict, direction and review state', function () {
    [$user, $team] = BenchmarkFixtures::memberWithTeam();
    $run = BenchmarkRun::factory()->forTeam($team)->completed()->create();
    BenchmarkResult::factory()->judged('acceptable')->create(['benchmark_run_id' => $run->id, 'position' => 1]);
    BenchmarkResult::factory()->judged('major')->create(['benchmark_run_id' => $run->id, 'position' => 2, 'direction' => 'de-en']);
    BenchmarkResult::factory()->judged('acceptable')->create(['benchmark_run_id' => $run->id, 'position' => 3, 'human_verdict' => 'critical']);
    BenchmarkResult::factory()->failedAt('judge')->create(['benchmark_run_id' => $run->id, 'position' => 4, 'final_translation' => 'x']);

    $url = "/api/teams/{$team->slug}/benchmarks/runs/{$run->public_id}";
    $this->actingAs($user, 'sanctum');

    $positions = fn (string $query): array => collect($this->getJson("{$url}?{$query}")->assertOk()->json('data.results'))->pluck('position')->all();

    expect($positions('verdict=acceptable'))->toBe([1]);
    expect($positions('verdict=critical'))->toBe([3]);
    expect($positions('verdict=failed'))->toBe([4]);
    expect($positions('direction=de-en'))->toBe([2]);
    expect($positions('unreviewed=1'))->toBe([1, 2, 4]);
    expect($positions(''))->toBe([1, 2, 3, 4]);

    $this->getJson("{$url}?verdict=great")->assertUnprocessable();
    $this->getJson("{$url}/export")->assertOk()->assertJsonCount(4, 'data.results')->assertJsonPath('data.run.summary.total', 4);
});

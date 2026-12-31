<?php

use App\Modules\Benchmarks\Models\BenchmarkCase;
use App\Modules\Benchmarks\Models\BenchmarkDataset;
use App\Modules\Benchmarks\Models\BenchmarkResult;
use App\Modules\Benchmarks\Models\BenchmarkRun;
use App\Modules\Benchmarks\Services\BenchmarkDatasetService;
use Database\Factories\BenchmarkCaseFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Benchmarks\BenchmarkFixtures;

uses(RefreshDatabase::class);

beforeEach(function () {
    BenchmarkFixtures::configureProviders();
    Queue::fake();
    $this->fakeClient = BenchmarkFixtures::fakeClient();
});

/**
 * A judged result whose live case has the given references. No model is called.
 *
 * @param  list<array<string, mixed>>  $references
 * @return array{user: \App\Models\User, dataset: BenchmarkDataset, case: BenchmarkCase, result: BenchmarkResult, url: string}
 */
function reviewableResult(string $candidate, array $references): array
{
    [$user, $team] = BenchmarkFixtures::memberWithTeam();
    $dataset = BenchmarkDataset::factory()->forTeam($team)->create();
    $case = BenchmarkCase::factory()->forDataset($dataset)->create(['references' => $references]);
    $run = BenchmarkRun::factory()->forTeam($team)->completed()->create([
        'benchmark_dataset_id' => $dataset->id,
    ]);
    $result = BenchmarkResult::factory()->judged('acceptable', $candidate)->create([
        'benchmark_run_id' => $run->id,
        'benchmark_case_id' => $case->id,
    ]);

    return [
        'user' => $user,
        'dataset' => $dataset,
        'case' => $case,
        'result' => $result,
        'url' => "/api/teams/{$team->slug}/benchmarks/runs/{$run->public_id}/results/{$result->public_id}/reviews",
    ];
}

/**
 * @return list<array<string, mixed>>
 */
function fullReferenceList(): array
{
    return array_map(
        static fn (int $number): array => BenchmarkCaseFactory::reference("Referenz {$number}"),
        range(1, BenchmarkDatasetService::MAX_REFERENCES),
    );
}

/**
 * @param  array{user: \App\Models\User, dataset: BenchmarkDataset, case: BenchmarkCase, result: BenchmarkResult, url: string}  $fixture
 * @param  list<array<string, mixed>>  $referencesBefore
 */
function expectReviewRolledBack(array $fixture, array $referencesBefore): void
{
    expect($fixture['case']->fresh()->references)->toBe($referencesBefore);
    expect($fixture['dataset']->fresh()->version)->toBe(1);

    $result = $fixture['result']->fresh();
    expect($result->human_reviews)->toBe([]);
    expect($result->human_verdict)->toBeNull();
    expect($result->reviewed_at)->toBeNull();
}

test('approving an oversized candidate without reference text is rejected and rolls the review back', function () {
    $fixture = reviewableResult(str_repeat('a', 10001), [BenchmarkCaseFactory::reference('Speichern')]);
    $before = $fixture['case']->references;

    $this->actingAs($fixture['user'], 'sanctum')
        ->postJson($fixture['url'], ['decision' => 'acceptable', 'notes' => 'Long but fine.', 'approve_reference' => true])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['reference_text' => 'may not be longer than 10000 characters']);

    expectReviewRolledBack($fixture, $before);
    expect($this->fakeClient->calls)->toBe([]);
});

test('a candidate of exactly 10000 characters can still be approved', function () {
    $candidate = str_repeat('b', 10000);
    $fixture = reviewableResult($candidate, [BenchmarkCaseFactory::reference('Speichern')]);

    $this->actingAs($fixture['user'], 'sanctum')
        ->postJson($fixture['url'], ['decision' => 'acceptable', 'approve_reference' => true])
        ->assertCreated()
        ->assertJsonPath('data.human_reviews.0.approved_reference.dataset_version', 2);

    $references = $fixture['case']->fresh()->references;
    expect($references)->toHaveCount(2);
    expect($references[1]['text'])->toBe($candidate);
    expect($references[1]['status'])->toBe(BenchmarkCase::REFERENCE_STATUS_HUMAN_VERIFIED);
    expect($fixture['dataset']->fresh()->version)->toBe(2);
});

test('a case with ten references rejects a new approved alternative and keeps everything unchanged', function () {
    $fixture = reviewableResult('Ganz neue Übersetzung', fullReferenceList());
    $before = $fixture['case']->references;

    $this->actingAs($fixture['user'], 'sanctum')
        ->postJson($fixture['url'], ['decision' => 'acceptable', 'approve_reference' => true])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['reference_text' => 'already has 10 references']);

    $this->postJson($fixture['url'], ['decision' => 'acceptable', 'approve_reference' => true, 'reference_text' => 'Noch eine Variante'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['reference_text' => 'already has 10 references']);

    expectReviewRolledBack($fixture, $before);
});

test('a matching existing reference can still be approved when the case is full', function () {
    $fixture = reviewableResult('Referenz 3 ', fullReferenceList());
    $before = $fixture['case']->references;

    $this->actingAs($fixture['user'], 'sanctum')
        ->postJson($fixture['url'], ['decision' => 'acceptable', 'approve_reference' => true])
        ->assertCreated()
        ->assertJsonPath('data.human_reviews.0.approved_reference.reference_id', $before[2]['id']);

    $references = $fixture['case']->fresh()->references;
    expect($references)->toHaveCount(10);
    expect($references[2]['status'])->toBe(BenchmarkCase::REFERENCE_STATUS_HUMAN_VERIFIED);
    expect($references[2]['text'])->toBe('Referenz 3');
    expect($fixture['dataset']->fresh()->version)->toBe(2);

    $this->postJson($fixture['url'], ['decision' => 'acceptable', 'approve_reference' => true, 'reference_text' => 'Referenz 3'])
        ->assertCreated()
        ->assertJsonPath('data.human_reviews.1.approved_reference.reference_id', $before[2]['id']);

    expect($fixture['case']->fresh()->references)->toHaveCount(10);
    expect($fixture['dataset']->fresh()->version)->toBe(2, 'approving an already verified reference is idempotent');
});

test('a normal review without approval is allowed for any candidate size', function () {
    $fixture = reviewableResult(str_repeat('c', 12000), fullReferenceList());
    $before = $fixture['case']->references;

    $this->actingAs($fixture['user'], 'sanctum')
        ->postJson($fixture['url'], ['decision' => 'acceptable', 'notes' => 'Reviewed only.'])
        ->assertCreated()
        ->assertJsonPath('data.human_verdict', 'acceptable');

    expect($fixture['case']->fresh()->references)->toBe($before);
    expect($fixture['dataset']->fresh()->version)->toBe(1);
    expect($fixture['result']->fresh()->human_reviews)->toHaveCount(1);
});

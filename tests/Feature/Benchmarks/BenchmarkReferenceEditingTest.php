<?php

use App\Models\User;
use App\Modules\Benchmarks\Models\BenchmarkCase;
use App\Modules\Benchmarks\Models\BenchmarkDataset;
use App\Modules\Benchmarks\Models\BenchmarkPipeline;
use App\Modules\Benchmarks\Models\BenchmarkResult;
use Database\Factories\BenchmarkCaseFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Benchmarks\BenchmarkFixtures;

uses(RefreshDatabase::class);

beforeEach(function () {
    BenchmarkFixtures::configureProviders();
});

/**
 * A dataset with one case holding a human-verified wrong reference and an unverified good one.
 *
 * @return array{0: User, 1: App\Models\Team, 2: BenchmarkDataset, 3: BenchmarkCase, 4: string}
 */
function datasetWithEditableReferences(): array
{
    [$user, $team] = BenchmarkFixtures::memberWithTeam();
    $dataset = BenchmarkDataset::factory()->forTeam($team)->create();
    $case = BenchmarkCase::factory()->forDataset($dataset)->create([
        'source_text' => 'Delete project',
        'references' => [
            [
                ...BenchmarkCaseFactory::reference('Projekt loeschen falsch', BenchmarkCase::REFERENCE_STATUS_HUMAN_VERIFIED, 'review_approved'),
                'approved_by_user_id' => 'reviewer-public-id',
                'approved_by_name' => 'Reviewer',
                'approved_at' => '2026-11-01T10:00:00+00:00',
                'source_result_id' => 'result-public-id',
            ],
            BenchmarkCaseFactory::reference('Projekt entfernen'),
        ],
    ]);

    $base = "/api/teams/{$team->slug}/benchmarks/datasets/{$dataset->public_id}/cases/{$case->public_id}/references";

    return [$user, $team, $dataset, $case, $base];
}

test('editing a reference replaces only its text, resets verification and keeps the old record in the changelog', function () {
    [$user, , $dataset, $case, $base] = datasetWithEditableReferences();
    $original = $case->references[0];

    $response = $this->actingAs($user, 'sanctum')->putJson("{$base}/{$original['id']}", [
        'text' => '  Projekt löschen  ',
        'expected_text' => 'Projekt loeschen falsch',
    ]);

    $response->assertOk()
        ->assertJsonPath('data.references.0.id', $original['id'])
        ->assertJsonPath('data.references.0.text', 'Projekt löschen')
        ->assertJsonPath('data.references.0.status', 'unverified')
        ->assertJsonPath('data.references.0.origin', 'manual_edit')
        ->assertJsonPath('data.references.0.approved_by_user_id', null)
        ->assertJsonPath('data.references.0.source_result_id', null)
        ->assertJsonPath('data.references.1.text', 'Projekt entfernen');
    expect($response->json('data.references.0.provenance'))->toContain('Manually edited by '.$user->name);

    $case->refresh();
    expect($case->source_text)->toBe('Delete project');
    expect(array_keys($case->references))->toBe([0, 1]);

    $dataset->refresh();
    expect($dataset->version)->toBe(2);
    $entry = $dataset->changelog[1];
    expect($entry)->toMatchArray(['version' => 2, 'change' => 'reference_edited', 'user_id' => $user->public_id]);
    expect($entry['details']['before'])->toBe($original);
    expect($entry['details']['after']['text'])->toBe('Projekt löschen');
    expect($entry['details']['reference_id'])->toBe($original['id']);
    expect($entry['details']['external_id'])->toBe($case->external_id);
});

test('saving the unchanged text is a no-op that keeps verification and version', function () {
    [$user, , $dataset, $case, $base] = datasetWithEditableReferences();
    $original = $case->references[0];

    $this->actingAs($user, 'sanctum')->putJson("{$base}/{$original['id']}", [
        'text' => ' Projekt loeschen falsch ',
        'expected_text' => 'Projekt loeschen falsch',
    ])->assertOk()->assertJsonPath('message', 'Reference unchanged.');

    expect($dataset->fresh()->version)->toBe(1);
    expect($case->fresh()->references[0])->toBe($original);
});

test('reference edits are validated against blanks, oversize text, duplicates, stale views and missing references', function () {
    [$user, , $dataset, $case, $base] = datasetWithEditableReferences();
    $first = $case->references[0];
    $this->actingAs($user, 'sanctum');

    $this->putJson("{$base}/{$first['id']}", ['text' => '   ', 'expected_text' => $first['text']])
        ->assertUnprocessable()->assertJsonValidationErrors(['text']);
    $this->putJson("{$base}/{$first['id']}", ['text' => str_repeat('a', 10001), 'expected_text' => $first['text']])
        ->assertUnprocessable()->assertJsonValidationErrors(['text']);
    $this->putJson("{$base}/{$first['id']}", ['text' => ' Projekt entfernen ', 'expected_text' => $first['text']])
        ->assertUnprocessable()->assertJsonValidationErrors(['text' => 'already has this text']);
    $this->putJson("{$base}/{$first['id']}", ['text' => 'Projekt löschen', 'expected_text' => 'An older text'])
        ->assertUnprocessable()->assertJsonValidationErrors(['expected_text' => 'changed by someone else']);
    $this->putJson("{$base}/{$first['id']}", ['text' => 'Projekt löschen'])
        ->assertUnprocessable()->assertJsonValidationErrors(['expected_text']);
    $this->putJson("{$base}/missing-reference-id", ['text' => 'Projekt löschen', 'expected_text' => $first['text']])
        ->assertNotFound();

    expect($dataset->fresh()->version)->toBe(1);
    expect($case->fresh()->references)->toBe($case->references);
});

test('removing a reference keeps the removed record in the changelog but never removes the last reference', function () {
    [$user, , $dataset, $case, $base] = datasetWithEditableReferences();
    [$wrong, $good] = $case->references;
    $this->actingAs($user, 'sanctum');

    $this->deleteJson("{$base}/{$wrong['id']}", ['expected_text' => 'Something else'])
        ->assertUnprocessable()->assertJsonValidationErrors(['expected_text']);

    $this->deleteJson("{$base}/{$wrong['id']}", ['expected_text' => $wrong['text']])
        ->assertOk()
        ->assertJsonCount(1, 'data.references')
        ->assertJsonPath('data.references.0.id', $good['id']);

    $dataset->refresh();
    expect($dataset->version)->toBe(2);
    expect($dataset->changelog[1]['change'])->toBe('reference_removed');
    expect($dataset->changelog[1]['details']['before'])->toBe($wrong);
    expect($dataset->changelog[1]['details']['after'])->toBeNull();
    expect(array_keys($case->fresh()->references))->toBe([0]);

    $this->deleteJson("{$base}/{$good['id']}", ['expected_text' => $good['text']])
        ->assertUnprocessable()->assertJsonValidationErrors(['reference' => 'at least one reference']);
    $this->deleteJson("{$base}/{$wrong['id']}", ['expected_text' => $wrong['text']])->assertNotFound();

    expect($dataset->fresh()->version)->toBe(2);
    expect($case->fresh()->references)->toHaveCount(1);
});

test('reference edits never change existing run snapshots while new runs use the corrected references', function () {
    [$user, $team, $dataset, $case, $base] = datasetWithEditableReferences();
    $pipeline = BenchmarkPipeline::factory()->forTeam($team)->create();
    $oldRun = BenchmarkFixtures::createRun($team, $user, $dataset, $pipeline);
    $wrong = $case->references[0];

    $this->actingAs($user, 'sanctum')->putJson("{$base}/{$wrong['id']}", [
        'text' => 'Projekt löschen',
        'expected_text' => $wrong['text'],
    ])->assertOk();

    $oldSnapshot = BenchmarkResult::query()->where('benchmark_run_id', $oldRun->id)->firstOrFail()->case_snapshot;
    expect(array_column($oldSnapshot['references'], 'text'))->toBe(['Projekt loeschen falsch', 'Projekt entfernen']);
    expect($oldRun->fresh()->dataset_version)->toBe(1);
    expect($oldRun->fresh()->dataset_snapshot['version'])->toBe(1);

    $newRun = BenchmarkFixtures::createRun($team, $user, $dataset->fresh(), $pipeline);
    $newSnapshot = BenchmarkResult::query()->where('benchmark_run_id', $newRun->id)->firstOrFail()->case_snapshot;

    expect(array_column($newSnapshot['references'], 'text'))->toBe(['Projekt löschen', 'Projekt entfernen']);
    expect($newRun->dataset_version)->toBe(2);
    expect($newRun->case_fingerprint)->not->toBe($oldRun->case_fingerprint);
});

test('adding an alternative appends an unverified reference and keeps the others untouched', function () {
    [$user, , $dataset, $case, $base] = datasetWithEditableReferences();
    $existing = $case->references;

    $response = $this->actingAs($user, 'sanctum')->postJson($base, [
        'text' => '  Projekt löschen  ',
        'status' => 'human_verified',
        'approved_by_user_id' => 'someone-else',
    ]);

    $response->assertCreated()
        ->assertJsonCount(3, 'data.references')
        ->assertJsonPath('data.references.2.text', 'Projekt löschen')
        ->assertJsonPath('data.references.2.status', 'unverified')
        ->assertJsonPath('data.references.2.origin', 'manual')
        ->assertJsonPath('data.references.2.added_in_version', 2)
        ->assertJsonPath('data.references.2.approved_by_user_id', null)
        ->assertJsonPath('data.references.2.approved_by_name', null)
        ->assertJsonPath('data.references.2.approved_at', null)
        ->assertJsonPath('data.references.2.source_result_id', null);
    expect($response->json('data.references.2.provenance'))->toBe("Entered manually by {$user->name}.");
    expect(Str::isUuid($response->json('data.references.2.id')))->toBeTrue();

    $case->refresh();
    expect(array_slice($case->references, 0, 2))->toBe($existing);
    expect(array_keys($case->references))->toBe([0, 1, 2]);
    expect($case->source_text)->toBe('Delete project');

    $dataset->refresh();
    expect($dataset->version)->toBe(2);
    expect($dataset->changelog[1])->toMatchArray(['version' => 2, 'change' => 'reference_added', 'user_id' => $user->public_id]);
    expect($dataset->changelog[1]['details']['reference_id'])->toBe($case->references[2]['id']);
    expect($dataset->changelog[1]['details']['before'])->toBeNull();
    expect($dataset->changelog[1]['details']['after'])->toBe($case->references[2]);
});

test('adding an alternative rejects blanks, oversize text, duplicates and an eleventh reference', function () {
    [$user, , $dataset, $case, $base] = datasetWithEditableReferences();
    $this->actingAs($user, 'sanctum');

    $this->postJson($base, ['text' => '   '])->assertUnprocessable()->assertJsonValidationErrors(['text']);
    $this->postJson($base, [])->assertUnprocessable()->assertJsonValidationErrors(['text']);
    $this->postJson($base, ['text' => str_repeat('a', 10001)])->assertUnprocessable()->assertJsonValidationErrors(['text']);
    $this->postJson($base, ['text' => ' Projekt entfernen '])
        ->assertUnprocessable()->assertJsonValidationErrors(['text' => 'already has this text']);
    $this->postJson($base, ['text' => 'Projekt loeschen falsch'])
        ->assertUnprocessable()->assertJsonValidationErrors(['text' => 'already has this text']);

    expect($dataset->fresh()->version)->toBe(1);
    expect($case->fresh()->references)->toHaveCount(2);

    foreach (range(3, 10) as $number) {
        $this->postJson($base, ['text' => "Alternative {$number}"])->assertCreated();
    }

    expect($case->fresh()->references)->toHaveCount(10);
    expect($dataset->fresh()->version)->toBe(9);

    $this->postJson($base, ['text' => 'Alternative 11'])
        ->assertUnprocessable()->assertJsonValidationErrors(['text' => 'at most 10 references']);

    expect($case->fresh()->references)->toHaveCount(10);
    expect($dataset->fresh()->version)->toBe(9);
});

test('adding an alternative never changes existing run snapshots while new runs include it', function () {
    [$user, $team, $dataset, $case, $base] = datasetWithEditableReferences();
    $pipeline = BenchmarkPipeline::factory()->forTeam($team)->create();
    $oldRun = BenchmarkFixtures::createRun($team, $user, $dataset, $pipeline);

    $this->actingAs($user, 'sanctum')->postJson($base, ['text' => 'Projekt löschen'])->assertCreated();

    $oldSnapshot = BenchmarkResult::query()->where('benchmark_run_id', $oldRun->id)->firstOrFail()->case_snapshot;
    expect(array_column($oldSnapshot['references'], 'text'))->toBe(['Projekt loeschen falsch', 'Projekt entfernen']);

    $newRun = BenchmarkFixtures::createRun($team, $user, $dataset->fresh(), $pipeline);
    $newSnapshot = BenchmarkResult::query()->where('benchmark_run_id', $newRun->id)->firstOrFail()->case_snapshot;

    expect(array_column($newSnapshot['references'], 'text'))->toBe(['Projekt loeschen falsch', 'Projekt entfernen', 'Projekt löschen']);
    expect($newRun->dataset_version)->toBe(2);
    expect($case->fresh()->references)->toHaveCount(3);
});

test('adding an alternative requires authentication, membership and a case of the same team', function () {
    [$user, $team, $dataset, $case, $base] = datasetWithEditableReferences();
    [$otherUser, $otherTeam] = BenchmarkFixtures::memberWithTeam();
    $payload = ['text' => 'Projekt löschen'];

    $this->postJson($base, $payload)->assertUnauthorized();
    $this->actingAs($otherUser, 'sanctum')->postJson($base, $payload)->assertForbidden();
    $this->actingAs($otherUser, 'sanctum')
        ->postJson("/api/teams/{$otherTeam->slug}/benchmarks/datasets/{$dataset->public_id}/cases/{$case->public_id}/references", $payload)
        ->assertNotFound();

    $otherDataset = BenchmarkDataset::factory()->forTeam($team)->create();
    $this->actingAs($user, 'sanctum')
        ->postJson("/api/teams/{$team->slug}/benchmarks/datasets/{$otherDataset->public_id}/cases/{$case->public_id}/references", $payload)
        ->assertNotFound();

    expect($dataset->fresh()->version)->toBe(1);
    expect($case->fresh()->references)->toHaveCount(2);
});

test('verification only applies to the reference text the reviewer saw', function () {
    [$user, , $dataset, $case, $base] = datasetWithEditableReferences();
    $otherEditor = User::factory()->superadmin()->create();
    $dataset->team->users()->attach($otherEditor->id, ['role' => 'member']);
    $good = $case->references[1];

    $this->actingAs($otherEditor, 'sanctum')->putJson("{$base}/{$good['id']}", [
        'text' => 'Projekt endgültig entfernen',
        'expected_text' => $good['text'],
    ])->assertOk();
    expect($dataset->fresh()->version)->toBe(2);

    $this->actingAs($user, 'sanctum')
        ->postJson("{$base}/{$good['id']}/verify", ['expected_text' => $good['text']])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['expected_text' => 'changed by someone else']);

    $this->postJson("{$base}/{$good['id']}/verify")
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['expected_text']);

    $stale = $case->fresh()->references[1];
    expect($stale['status'])->toBe(BenchmarkCase::REFERENCE_STATUS_UNVERIFIED);
    expect($stale['approved_by_user_id'])->toBeNull();
    expect($dataset->fresh()->version)->toBe(2);

    $this->postJson("{$base}/{$good['id']}/verify", ['expected_text' => 'Projekt endgültig entfernen'])
        ->assertOk()
        ->assertJsonPath('data.references.1.status', 'human_verified')
        ->assertJsonPath('data.references.1.approved_by_user_id', $user->public_id);
    expect($dataset->fresh()->version)->toBe(3);

    $verifiedWrong = $case->references[0];
    $this->postJson("{$base}/{$verifiedWrong['id']}/verify", ['expected_text' => $verifiedWrong['text']])->assertOk();
    expect($dataset->fresh()->version)->toBe(3);
    expect($case->fresh()->references[0])->toBe($verifiedWrong);
});

test('reference editing requires authentication, membership and a case of the same team', function () {
    [$user, $team, $dataset, $case, $base] = datasetWithEditableReferences();
    [$otherUser, $otherTeam] = BenchmarkFixtures::memberWithTeam();
    $reference = $case->references[0];
    $payload = ['text' => 'Projekt löschen', 'expected_text' => $reference['text']];

    $this->putJson("{$base}/{$reference['id']}", $payload)->assertUnauthorized();
    $this->deleteJson("{$base}/{$reference['id']}", ['expected_text' => $reference['text']])->assertUnauthorized();

    $this->actingAs($otherUser, 'sanctum')->putJson("{$base}/{$reference['id']}", $payload)->assertForbidden();
    $this->actingAs($otherUser, 'sanctum')->deleteJson("{$base}/{$reference['id']}", ['expected_text' => $reference['text']])->assertForbidden();

    $otherTeamBase = "/api/teams/{$otherTeam->slug}/benchmarks/datasets/{$dataset->public_id}/cases/{$case->public_id}/references";
    $this->actingAs($otherUser, 'sanctum')->putJson("{$otherTeamBase}/{$reference['id']}", $payload)->assertNotFound();
    $this->actingAs($otherUser, 'sanctum')->deleteJson("{$otherTeamBase}/{$reference['id']}", ['expected_text' => $reference['text']])->assertNotFound();

    $otherDataset = BenchmarkDataset::factory()->forTeam($team)->create();
    $foreignCaseBase = "/api/teams/{$team->slug}/benchmarks/datasets/{$otherDataset->public_id}/cases/{$case->public_id}/references";
    $this->actingAs($user, 'sanctum')->putJson("{$foreignCaseBase}/{$reference['id']}", $payload)->assertNotFound();

    expect($dataset->fresh()->version)->toBe(1);
    expect($case->fresh()->references[0]['text'])->toBe('Projekt loeschen falsch');
});

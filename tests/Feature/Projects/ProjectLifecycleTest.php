<?php

use App\Enums\CliTokenActivityEvent;
use App\Models\Project;
use App\Models\ProjectSetting;
use App\Models\Team;
use App\Models\User;
use App\Modules\AiUsage\Data\AiTokenUsage;
use App\Modules\AiUsage\Data\AiUsageContext;
use App\Modules\AiUsage\Enums\AiCredentialSource;
use App\Modules\AiUsage\Enums\AiProcessingMode;
use App\Modules\AiUsage\Enums\AiUsageFeature;
use App\Modules\AiUsage\Enums\AiUsageStatus;
use App\Modules\AiUsage\Models\AiUsageRecord;
use App\Modules\AiUsage\Services\AiUsageRecorder;
use App\Modules\Billing\Services\TeamBilling;
use App\Modules\CliAuth\Models\CliPairingSession;
use App\Modules\CliAuth\Models\CliToken;
use App\Modules\CliAuth\Models\CliTokenActivity;
use App\Modules\Projects\Data\ProjectSettingsData;
use App\Modules\Projects\Enums\AutomaticPrCreationMode;
use App\Modules\Projects\Enums\ProjectMode;
use App\Modules\Projects\Jobs\DeleteProjectCdnArtifactsJob;
use App\Modules\Projects\Services\ProjectLifecycleLock;
use App\Modules\Projects\Services\ProjectSettingsService;
use App\Modules\Translations\Enums\AiTranslationBatchItemStatus;
use App\Modules\Translations\Enums\AiTranslationBatchStatus;
use App\Modules\Translations\Enums\TranslationSyncRunSource;
use App\Modules\Translations\Enums\TranslationSyncRunStatus;
use App\Modules\Translations\Jobs\RunProjectTranslationSyncCliJob;
use App\Modules\Translations\Models\AiTranslationBatch;
use App\Modules\Translations\Models\AiTranslationBatchItem;
use App\Modules\Translations\Models\AiTranslationOutput;
use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Models\TranslationSyncRun;
use App\Modules\Translations\Models\TranslationValue;
use App\Modules\Translations\Services\Exports\JsonOutput;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function makeTeamWithUser(string $role = 'owner'): array
{
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => $role]);

    return [$user, $team];
}

function deletePayloadFor(Project $project, ?string $confirmName = null, ?string $expectedProjectId = null): array
{
    return [
        'expected_project_id' => $expectedProjectId ?? $project->public_id,
        'confirm_name' => $confirmName ?? $project->name,
    ];
}

test('team owner and admin can rename a project while keeping slug, team_id, and public_id immutable', function (string $role): void {
    [$user, $team] = makeTeamWithUser($role);
    $otherTeam = Team::factory()->create();

    $project = Project::factory()->create([
        'team_id' => $team->id,
        'name' => 'Original Name',
        'slug' => 'original-name',
    ]);
    $originalPublicId = $project->public_id;

    $response = $this->actingAs($user, 'web')->patchJson("/api/teams/{$team->slug}/projects/{$project->slug}", [
        'name' => 'Renamed Project',
        'expected_project_id' => $originalPublicId,
        'slug' => 'hijacked-slug',
        'team_id' => $otherTeam->id,
        'public_id' => (string) Str::uuid(),
    ]);

    $response->assertOk()
        ->assertJsonPath('data.id', $originalPublicId)
        ->assertJsonPath('data.name', 'Renamed Project')
        ->assertJsonPath('data.slug', 'original-name')
        ->assertJsonPath('message', 'Project renamed successfully.');

    $project->refresh();
    expect($project->name)->toBe('Renamed Project')
        ->and($project->slug)->toBe('original-name')
        ->and($project->team_id)->toBe($team->id)
        ->and($project->public_id)->toBe($originalPublicId);
})->with(['owner', 'admin']);

test('regular team member cannot rename a project', function (): void {
    [$member, $team] = makeTeamWithUser('member');
    $project = Project::factory()->create([
        'team_id' => $team->id,
        'name' => 'Original Name',
    ]);

    $response = $this->actingAs($member, 'web')->patchJson("/api/teams/{$team->slug}/projects/{$project->slug}", [
        'name' => 'Unauthorized Rename',
    ]);

    $response->assertForbidden();
    expect($project->fresh()->name)->toBe('Original Name');
});

test('non member and unauthenticated user cannot rename a project', function (): void {
    [, $team] = makeTeamWithUser('owner');
    $outsider = User::factory()->create();
    $project = Project::factory()->create([
        'team_id' => $team->id,
        'name' => 'Original Name',
    ]);

    $this->patchJson("/api/teams/{$team->slug}/projects/{$project->slug}", ['name' => 'New'])
        ->assertUnauthorized();

    $this->actingAs($outsider, 'web')
        ->patchJson("/api/teams/{$team->slug}/projects/{$project->slug}", ['name' => 'New'])
        ->assertForbidden();
});

test('rename enforces token abilities and team roles for sanctum tokens', function (): void {
    [$owner, $team] = makeTeamWithUser('owner');
    $admin = User::factory()->create();
    $member = User::factory()->create();
    $team->users()->attach($admin->id, ['role' => 'admin']);
    $team->users()->attach($member->id, ['role' => 'member']);

    $project = Project::factory()->create([
        'team_id' => $team->id,
        'name' => 'Original Name',
    ]);

    Sanctum::actingAs($owner, ['mcp:write']);
    $this->patchJson("/api/teams/{$team->slug}/projects/{$project->slug}", ['name' => 'Blocked'])
        ->assertForbidden();

    Sanctum::actingAs($member, ['*']);
    $this->patchJson("/api/teams/{$team->slug}/projects/{$project->slug}", ['name' => 'Member Blocked'])
        ->assertForbidden();

    Sanctum::actingAs($admin, ['*']);
    $this->patchJson("/api/teams/{$team->slug}/projects/{$project->slug}", ['name' => 'Admin Allowed'])
        ->assertOk()
        ->assertJsonPath('data.name', 'Admin Allowed');
});

test('rename validates required, length, uniqueness, and expected_project_id precondition', function (): void {
    [$owner, $team] = makeTeamWithUser('owner');
    $otherTeam = Team::factory()->create();
    $otherTeam->users()->attach($owner->id, ['role' => 'owner']);

    $projectA = Project::factory()->create(['team_id' => $team->id, 'name' => 'Alpha']);
    Project::factory()->create(['team_id' => $team->id, 'name' => 'Beta']);
    Project::factory()->create(['team_id' => $otherTeam->id, 'name' => 'Gamma']);

    $this->actingAs($owner, 'web')
        ->patchJson("/api/teams/{$team->slug}/projects/{$projectA->slug}", ['name' => '   '])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['name']);

    $this->actingAs($owner, 'web')
        ->patchJson("/api/teams/{$team->slug}/projects/{$projectA->slug}", ['name' => str_repeat('a', 256)])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['name']);

    $this->actingAs($owner, 'web')
        ->patchJson("/api/teams/{$team->slug}/projects/{$projectA->slug}", ['name' => 'Beta'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['name']);

    $this->actingAs($owner, 'web')
        ->patchJson("/api/teams/{$team->slug}/projects/{$projectA->slug}", [
            'name' => 'Stale Rename',
            'expected_project_id' => (string) Str::uuid(),
        ])
        ->assertConflict();

    $this->actingAs($owner, 'web')
        ->patchJson("/api/teams/{$team->slug}/projects/{$projectA->slug}", ['name' => 'Alpha'])
        ->assertOk()
        ->assertJsonPath('data.name', 'Alpha');

    $this->actingAs($owner, 'web')
        ->patchJson("/api/teams/{$team->slug}/projects/{$projectA->slug}", ['name' => 'Gamma'])
        ->assertOk()
        ->assertJsonPath('data.name', 'Gamma');
});

test('cross-team idor and unknown slugs return 404 for rename and delete', function (): void {
    [$owner, $teamA] = makeTeamWithUser('owner');
    $teamB = Team::factory()->create();
    $teamB->users()->attach($owner->id, ['role' => 'owner']);
    $projectInB = Project::factory()->create(['team_id' => $teamB->id, 'name' => 'Team B Project']);

    $this->actingAs($owner, 'web')
        ->patchJson("/api/teams/{$teamA->slug}/projects/does-not-exist", ['name' => 'New Name'])
        ->assertNotFound();

    $this->actingAs($owner, 'web')
        ->patchJson("/api/teams/{$teamA->slug}/projects/{$projectInB->slug}", ['name' => 'Cross Team'])
        ->assertNotFound();

    $this->actingAs($owner, 'web')
        ->deleteJson("/api/teams/{$teamA->slug}/projects/{$projectInB->slug}", deletePayloadFor($projectInB))
        ->assertNotFound();

    $this->assertDatabaseHas('projects', ['id' => $projectInB->id, 'name' => 'Team B Project']);
});

test('cli bearer token is rejected on both rename and delete endpoints', function (): void {
    [$owner, $team] = makeTeamWithUser('owner');
    $project = Project::factory()->create(['team_id' => $team->id, 'name' => 'CLI Protected']);

    $plainCliToken = 'sk-'.Str::random(40);
    CliToken::factory()->create([
        'user_id' => $owner->id,
        'team_id' => $team->id,
        'project_id' => $project->id,
        'token_hash' => hash('sha256', $plainCliToken),
        'scopes' => ['*'],
    ]);

    $this->withHeader('Authorization', 'Bearer '.$plainCliToken)
        ->patchJson("/api/teams/{$team->slug}/projects/{$project->slug}", ['name' => 'Blocked'])
        ->assertUnauthorized();

    $this->withHeader('Authorization', 'Bearer '.$plainCliToken)
        ->deleteJson("/api/teams/{$team->slug}/projects/{$project->slug}", deletePayloadFor($project))
        ->assertUnauthorized();
});

test('team owner and admin can hard-delete a project via browser session', function (string $role): void {
    Queue::fake();

    [$user, $team] = makeTeamWithUser($role);
    $project = Project::factory()->create(['team_id' => $team->id, 'name' => 'Café']);

    // Also verifies NFC/NFD normalization matching
    $response = $this->actingAs($user, 'web')
        ->deleteJson("/api/teams/{$team->slug}/projects/{$project->slug}", deletePayloadFor($project, "Cafe\u{0301}"));

    $response->assertOk()
        ->assertJsonPath('message', 'Project deleted successfully.');

    $this->assertDatabaseMissing('projects', ['id' => $project->id]);

    Queue::assertPushedOn('default', DeleteProjectCdnArtifactsJob::class);
    Queue::assertPushed(
        DeleteProjectCdnArtifactsJob::class,
        static fn (DeleteProjectCdnArtifactsJob $job): bool => $job->projectPublicId === $project->public_id,
    );
})->with(['owner', 'admin']);

test('delete rejects stale expected_project_id and mismatched confirm_name with 409 conflict', function (): void {
    Queue::fake();

    [$owner, $team] = makeTeamWithUser('owner');
    $project = Project::factory()->create(['team_id' => $team->id, 'name' => 'Replacement Project', 'slug' => 'shared-slug']);

    $this->actingAs($owner, 'web')
        ->deleteJson("/api/teams/{$team->slug}/projects/{$project->slug}", deletePayloadFor($project, 'Replacement Project', (string) Str::uuid()))
        ->assertConflict();

    $this->actingAs($owner, 'web')
        ->deleteJson("/api/teams/{$team->slug}/projects/{$project->slug}", deletePayloadFor($project, 'Old Project Name'))
        ->assertConflict();

    $this->assertDatabaseHas('projects', ['id' => $project->id]);
    Queue::assertNotPushed(DeleteProjectCdnArtifactsJob::class);
});

test('regular member, non-member, and unauthenticated user cannot delete a project', function (): void {
    Queue::fake();

    [, $team] = makeTeamWithUser('owner');
    $member = User::factory()->create();
    $team->users()->attach($member->id, ['role' => 'member']);
    $outsider = User::factory()->create();

    $project = Project::factory()->create(['team_id' => $team->id]);

    $this->deleteJson("/api/teams/{$team->slug}/projects/{$project->slug}", deletePayloadFor($project))
        ->assertUnauthorized();

    $this->actingAs($outsider, 'web')
        ->deleteJson("/api/teams/{$team->slug}/projects/{$project->slug}", deletePayloadFor($project))
        ->assertForbidden();

    $this->actingAs($member, 'web')
        ->deleteJson("/api/teams/{$team->slug}/projects/{$project->slug}", deletePayloadFor($project))
        ->assertForbidden();

    $this->assertDatabaseHas('projects', ['id' => $project->id]);
    Queue::assertNotPushed(DeleteProjectCdnArtifactsJob::class);
});

test('personal access token cannot delete a project even for team owner with wildcard ability', function (): void {
    Queue::fake();

    [$owner, $team] = makeTeamWithUser('owner');
    $project = Project::factory()->create(['team_id' => $team->id]);
    $plainTextToken = $owner->createToken('full-access', ['*'])->plainTextToken;

    $this->withHeader('Authorization', 'Bearer '.$plainTextToken)
        ->deleteJson("/api/teams/{$team->slug}/projects/{$project->slug}", deletePayloadFor($project))
        ->assertForbidden()
        ->assertJsonPath('message', 'Sign in to CurlyDots in a browser to do this. API tokens cannot do this.');

    $this->assertDatabaseHas('projects', ['id' => $project->id]);
    Queue::assertNotPushed(DeleteProjectCdnArtifactsJob::class);
});

test('deleting a project cascades all owned data, deletes project-scoped cli auth, scrubs temporary ai outputs, preserves usage records, and stops webhooks', function (): void {
    Queue::fake();

    [$owner, $team] = makeTeamWithUser('owner');
    $project = Project::factory()->create([
        'team_id' => $team->id,
        'name' => 'To Delete',
    ]);
    $otherProject = Project::factory()->create([
        'team_id' => $team->id,
        'name' => 'Keep Me',
    ]);

    app(ProjectSettingsService::class)->saveForProject($project, new ProjectSettingsData(
        default_language: language_token('en'),
        translated_languages: [language_token('de')],
        target_language_rules: [],
        translation_rules: 'Keep concise.',
        translation_context: 'Web app.',
        cdn_output_format: 'json',
        cdn_output_transformer: '',
        mode: ProjectMode::PullRequest->value,
        github_repository: 'acme/translations',
        github_base_branch: 'main',
        automatic_pr_creation: AutomaticPrCreationMode::MergeMainBranch->value,
        github_access_token: 'ghp_secret_token_123456',
        github_webhook_secret: 'whsec_project_delete_test',
        cli_translations_dir: 'locales',
    ));

    $key = TranslationKey::create([
        'project_id' => $project->id,
        'key' => 'home.title',
        'context' => 'Page heading',
    ]);
    $otherKey = TranslationKey::create([
        'project_id' => $otherProject->id,
        'key' => 'keep.title',
        'context' => null,
    ]);

    $sourceValue = TranslationValue::forceCreate([
        'translation_key_id' => $key->id,
        'language_code' => language_token('en'),
        'translation_value' => 'Welcome',
        'version' => 1,
    ]);
    $targetValue = TranslationValue::forceCreate([
        'translation_key_id' => $key->id,
        'language_code' => language_token('de'),
        'translation_value' => 'Willkommen',
        'version' => 1,
        'source_value_id' => $sourceValue->id,
    ]);

    $syncRun = TranslationSyncRun::create([
        'project_id' => $project->id,
        'source' => TranslationSyncRunSource::Cli->value,
        'status' => TranslationSyncRunStatus::Completed->value,
    ]);

    $questionId = DB::table('translation_questions')->insertGetId([
        'public_id' => (string) Str::uuid(),
        'project_id' => $project->id,
        'term' => 'home',
        'term_hash' => sha1('home'),
        'question' => 'Does home mean homepage?',
        'suggested_answers' => json_encode(['Homepage']),
        'status' => 'open',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    DB::table('translation_question_keys')->insert([
        'translation_question_id' => $questionId,
        'translation_key_id' => $key->id,
        'source_value_id' => $sourceValue->id,
        'language_codes' => json_encode([language_token('de')]),
        'top_likelihood' => 80,
        'is_excluded' => false,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $questionSpendKey = 'q-run-'.$project->id;
    DB::table('translation_question_runs')->insert([
        'project_id' => $project->id,
        'spend_key' => $questionSpendKey,
        'question_ids' => json_encode([$questionId]),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $glossaryId = DB::table('translation_glossaries')->insertGetId([
        'project_id' => $project->id,
        'source_language' => language_token('en'),
        'target_language' => language_token('de'),
        'terms' => json_encode([]),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    DB::table('translation_glossary_entries')->insert([
        'project_id' => $project->id,
        'source_language' => language_token('en'),
        'target_language' => language_token('de'),
        'term' => 'CurlyDots',
        'term_hash' => sha1('CurlyDots'),
        'senses' => json_encode([]),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $findingId = DB::table('translation_qa_findings')->insertGetId([
        'public_id' => (string) Str::uuid(),
        'project_id' => $project->id,
        'translation_key_id' => $key->id,
        'language_code' => language_token('de'),
        'source_value_id' => $sourceValue->id,
        'target_value_id' => $targetValue->id,
        'fingerprint' => sha1('qa-test'),
        'check_type' => 'placeholders',
        'severity' => 'major',
        'confidence' => 'high',
        'repairable' => true,
        'is_notifiable' => false,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    DB::table('translation_qa_notices')->insert([
        'user_id' => $owner->id,
        'translation_qa_finding_id' => $findingId,
    ]);

    $repairSpendKey = 'repair-'.$project->id;
    DB::table('translation_repairs')->insert([
        'project_id' => $project->id,
        'translation_key_id' => $key->id,
        'language_code' => language_token('de'),
        'source_language' => language_token('en'),
        'source_value_id' => $sourceValue->id,
        'target_version' => 1,
        'candidate' => 'Willkommen!',
        'processing_mode' => 'sync',
        'spend_key' => $repairSpendKey,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $questionOutput = AiTranslationOutput::factory()->create([
        'spend_key' => $questionSpendKey,
        'response' => '{"groups":["secret text"]}',
    ]);
    $glossaryOutput = AiTranslationOutput::factory()->create([
        'spend_key' => "glossary:{$glossaryId}:1",
        'source_value_id' => null,
        'response' => '{"terms":[{"term":"CurlyDots","translation":"CurlyDots"}]}',
    ]);
    $standardOutput = AiTranslationOutput::factory()->create([
        'spend_key' => 'std-'.$project->id,
        'source_value_id' => $sourceValue->id,
        'response' => '{"translation":"Willkommen"}',
    ]);
    $groupOutput = AiTranslationOutput::factory()->create([
        'spend_key' => 'grp-'.$project->id,
        'source_value_id' => $sourceValue->id,
        'response' => '{"group":true,"translation":"Willkommen"}',
    ]);

    $pairingSession = CliPairingSession::factory()->create([
        'user_id' => $owner->id,
        'team_id' => $team->id,
        'project_id' => $project->id,
    ]);

    $projectScopedToken = CliToken::factory()->create([
        'user_id' => $owner->id,
        'team_id' => $team->id,
        'project_id' => $project->id,
        'issued_via_pairing_id' => $pairingSession->id,
    ]);

    $teamScopedToken = CliToken::factory()->create([
        'user_id' => $owner->id,
        'team_id' => $team->id,
        'project_id' => null,
    ]);

    $ephemeralSyncToken = $owner->createToken(
        sprintf('translation-sync:%s', $project->slug),
        ['translation-sync:run', sprintf('translation-sync:project:%d', $project->id)],
    );

    $usageRecord = AiUsageRecord::create([
        'team_id' => $team->id,
        'project_id' => $project->id,
        'translation_key_id' => $key->id,
        'language_code' => language_token('de'),
        'feature' => AiUsageFeature::Translation->value,
        'provider' => 'openai',
        'model' => 'gpt-4o-mini',
        'processing_mode' => AiProcessingMode::Standard->value,
        'credential_source' => AiCredentialSource::Platform->value,
        'status' => AiUsageStatus::Succeeded->value,
        'input_tokens' => 100,
        'output_tokens' => 50,
        'billed_usd_micros' => 500,
    ]);

    $batch = AiTranslationBatch::create([
        'team_id' => $team->id,
        'provider' => 'openai',
        'model' => 'gpt-4o-mini',
        'credential_source' => AiCredentialSource::Platform->value,
        'source_language' => language_token('en'),
        'target_language' => language_token('de'),
        'status' => AiTranslationBatchStatus::Submitted->value,
    ]);

    $batchItem = AiTranslationBatchItem::create([
        'ai_translation_batch_id' => $batch->id,
        'translation_key_id' => $key->id,
        'project_id' => $project->id,
        'team_id' => $team->id,
        'source_value_id' => $sourceValue->id,
        'target_version' => 1,
        'status' => AiTranslationBatchItemStatus::Pending->value,
    ]);

    $billing = app(TeamBilling::class);
    expect($billing->sourceKeyCount($team))->toBe(2);

    $this->actingAs($owner, 'web')
        ->deleteJson("/api/teams/{$team->slug}/projects/{$project->slug}", deletePayloadFor($project))
        ->assertOk();

    // Owned project tables are deleted
    $this->assertDatabaseMissing('projects', ['id' => $project->id]);
    expect(ProjectSetting::query()->where('project_id', $project->id)->exists())->toBeFalse();
    $this->assertDatabaseMissing('translation_keys', ['id' => $key->id]);
    $this->assertDatabaseMissing('translation_values', ['id' => $sourceValue->id]);
    $this->assertDatabaseMissing('translation_values', ['id' => $targetValue->id]);
    $this->assertDatabaseMissing('translation_sync_runs', ['id' => $syncRun->id]);
    $this->assertDatabaseMissing('translation_questions', ['id' => $questionId]);
    $this->assertDatabaseMissing('translation_question_keys', ['translation_question_id' => $questionId]);
    $this->assertDatabaseMissing('translation_question_runs', ['project_id' => $project->id]);
    $this->assertDatabaseMissing('translation_glossaries', ['project_id' => $project->id]);
    $this->assertDatabaseMissing('translation_glossary_entries', ['project_id' => $project->id]);
    $this->assertDatabaseMissing('translation_qa_findings', ['id' => $findingId]);
    $this->assertDatabaseMissing('translation_qa_notices', ['translation_qa_finding_id' => $findingId]);
    $this->assertDatabaseMissing('translation_repairs', ['project_id' => $project->id]);

    // Temporary AI output payloads are scrubbed while group receipt stays empty
    $this->assertDatabaseMissing('ai_translation_outputs', ['id' => $questionOutput->id]);
    $this->assertDatabaseMissing('ai_translation_outputs', ['id' => $glossaryOutput->id]);
    $this->assertDatabaseMissing('ai_translation_outputs', ['id' => $standardOutput->id]);
    expect($groupOutput->fresh()->response)->toBe('');

    // Project-scoped CLI token, pairing session, and ephemeral sync token are deleted; team token kept
    $this->assertDatabaseMissing('cli_tokens', ['id' => $projectScopedToken->id]);
    $this->assertDatabaseMissing('cli_pairing_sessions', ['id' => $pairingSession->id]);
    $this->assertDatabaseMissing('personal_access_tokens', ['id' => $ephemeralSyncToken->accessToken->id]);
    $this->assertDatabaseHas('cli_tokens', ['id' => $teamScopedToken->id, 'project_id' => null]);
    expect(CliTokenActivity::query()
        ->where('event', CliTokenActivityEvent::Deleted->value)
        ->whereNull('cli_token_id')
        ->exists())->toBeTrue();

    // Billing & AI usage records are preserved with project_id = null
    $usageRecord->refresh();
    $batchItem->refresh();
    expect($usageRecord->project_id)->toBeNull()
        ->and($usageRecord->translation_key_id)->toBeNull()
        ->and($usageRecord->team_id)->toBe($team->id)
        ->and($batchItem->project_id)->toBeNull()
        ->and($batchItem->translation_key_id)->toBeNull();

    // Other project and team key count updated cleanly
    $this->assertDatabaseHas('projects', ['id' => $otherProject->id]);
    $this->assertDatabaseHas('translation_keys', ['id' => $otherKey->id]);
    expect($billing->sourceKeyCount($team))->toBe(1);

    // GitHub webhook for the deleted project is now ignored
    $payload = json_encode([
        'ref' => 'refs/heads/main',
        'repository' => ['full_name' => 'acme/translations'],
    ], JSON_THROW_ON_ERROR);
    $signature = 'sha256='.hash_hmac('sha256', $payload, 'whsec_project_delete_test');

    $this->call(
        'POST',
        '/api/github/webhooks',
        [],
        [],
        [],
        [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_GITHUB_EVENT' => 'push',
            'HTTP_X_HUB_SIGNATURE_256' => $signature,
            'HTTP_X_GITHUB_DELIVERY' => 'delivery-after-delete',
        ],
        $payload,
    )->assertStatus(202)->assertJsonPath('message', 'Webhook ignored.');

    Queue::assertNotPushed(RunProjectTranslationSyncCliJob::class);
});

test('database foreign keys directly cascade cli credentials on raw project delete and migration rollback preserves issued_via_pairing_id set-null', function (): void {
    [$owner, $team] = makeTeamWithUser('owner');
    $project = Project::factory()->create(['team_id' => $team->id]);

    $pairing = CliPairingSession::factory()->create([
        'user_id' => $owner->id,
        'team_id' => $team->id,
        'project_id' => $project->id,
    ]);

    $token = CliToken::factory()->create([
        'user_id' => $owner->id,
        'team_id' => $team->id,
        'project_id' => $project->id,
        'issued_via_pairing_id' => $pairing->id,
    ]);

    $project->delete();

    $this->assertDatabaseMissing('cli_tokens', ['id' => $token->id]);
    $this->assertDatabaseMissing('cli_pairing_sessions', ['id' => $pairing->id]);

    // Rollback only reverts project_id FKs and leaves issued_via_pairing_id ON DELETE SET NULL intact
    $migration = require database_path('migrations/2026_12_31_090000_update_cli_auth_project_foreign_keys.php');
    $migration->down();

    $teamPairing = CliPairingSession::factory()->create([
        'user_id' => $owner->id,
        'team_id' => $team->id,
        'project_id' => null,
    ]);
    $teamToken = CliToken::factory()->create([
        'user_id' => $owner->id,
        'team_id' => $team->id,
        'project_id' => null,
        'issued_via_pairing_id' => $teamPairing->id,
    ]);

    $teamPairing->delete();
    expect($teamToken->fresh()->issued_via_pairing_id)->toBeNull();

    $migration->up();
});

test('cdn artifact cleanup job removes only the deleted project directory on the default queue', function (): void {
    Storage::fake();

    [$owner, $team] = makeTeamWithUser('owner');
    $deletedProject = Project::factory()->create(['team_id' => $team->id]);
    $keptProject = Project::factory()->create(['team_id' => $team->id]);

    $deletedRoot = sprintf('projects/%s', $deletedProject->public_id);
    $keptRoot = sprintf('projects/%s', $keptProject->public_id);

    Storage::put("{$deletedRoot}/en.json", '{"hello":"world"}');
    Storage::put("{$deletedRoot}/nested/de.json", '{"hello":"welt"}');
    Storage::put("{$keptRoot}/en.json", '{"keep":"yes"}');

    $this->actingAs($owner, 'web')
        ->deleteJson("/api/teams/{$team->slug}/projects/{$deletedProject->slug}", deletePayloadFor($deletedProject))
        ->assertOk();

    expect(Storage::allFiles($deletedRoot))->toBe([])
        ->and(Storage::exists("{$keptRoot}/en.json"))->toBeTrue();
});

test('cdn artifact cleanup job does nothing if the project still exists and throws when storage deletion returns false', function (): void {
    Storage::fake();

    [, $team] = makeTeamWithUser('owner');
    $project = Project::factory()->create(['team_id' => $team->id]);
    $path = sprintf('projects/%s/en.json', $project->public_id);
    Storage::put($path, '{"hello":"world"}');

    (new DeleteProjectCdnArtifactsJob($project->public_id))->handle(app(ProjectLifecycleLock::class));

    expect(Storage::exists($path))->toBeTrue();

    $missingPublicId = (string) Str::uuid();
    Storage::shouldReceive('deleteDirectory')
        ->once()
        ->with(sprintf('projects/%s', $missingPublicId))
        ->andReturn(false);

    expect(fn () => (new DeleteProjectCdnArtifactsJob($missingPublicId))->handle(app(ProjectLifecycleLock::class)))
        ->toThrow(RuntimeException::class);
});

test('in-flight cdn export does not recreate files after the project is deleted', function (): void {
    Storage::fake();

    [, $team] = makeTeamWithUser('owner');
    $project = Project::factory()->create(['team_id' => $team->id]);
    $key = TranslationKey::create(['project_id' => $project->id, 'key' => 'hello']);
    TranslationValue::forceCreate([
        'translation_key_id' => $key->id,
        'language_code' => language_token('en'),
        'translation_value' => 'Hello',
        'version' => 1,
    ]);

    // Project instance already loaded in memory before deletion
    $staleProject = Project::query()->findOrFail($project->id);
    $project->delete();

    resolve(JsonOutput::class)->export($staleProject, language_token('en'));

    expect(Storage::allFiles(sprintf('projects/%s', $staleProject->public_id)))->toBe([]);
});

test('in-flight ai usage recording after project deletion records against the team with null project and key references', function (): void {
    [, $team] = makeTeamWithUser('owner');
    $project = Project::factory()->create(['team_id' => $team->id]);
    $key = TranslationKey::create(['project_id' => $project->id, 'key' => 'hello']);

    $context = new AiUsageContext(
        feature: AiUsageFeature::Translation,
        teamId: $team->id,
        projectId: $project->id,
        translationKeyId: $key->id,
        languageCode: language_token('de'),
    );

    // Project disappears while provider request is in flight
    $project->delete();

    $record = app(AiUsageRecorder::class)->record(
        context: $context,
        provider: 'openai',
        model: 'gpt-4o-mini',
        processingMode: AiProcessingMode::Standard,
        credentialSource: AiCredentialSource::Platform,
        status: AiUsageStatus::Succeeded,
        usage: new AiTokenUsage(inputTokens: 120, outputTokens: 40),
    );

    expect($record->team_id)->toBe($team->id)
        ->and($record->project_id)->toBeNull()
        ->and($record->translation_key_id)->toBeNull();
});

test('delete returns 409 conflict when project lifecycle lock times out', function (): void {
    [$owner, $team] = makeTeamWithUser('owner');
    $project = Project::factory()->create(['team_id' => $team->id]);

    $this->mock(ProjectLifecycleLock::class, function ($mock): void {
        $mock->shouldReceive('withLock')
            ->once()
            ->andThrow(new \Illuminate\Contracts\Cache\LockTimeoutException);
    });

    $this->actingAs($owner, 'web')
        ->deleteJson("/api/teams/{$team->slug}/projects/{$project->slug}", deletePayloadFor($project))
        ->assertConflict()
        ->assertJsonPath('message', 'This project has an active export in progress. Please try deleting again in a moment.');

    $this->assertDatabaseHas('projects', ['id' => $project->id]);
});

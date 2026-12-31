<?php

use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use App\Modules\AiUsage\Contracts\AiSpendGate;
use App\Modules\AiUsage\Enums\AiProcessingMode;
use App\Modules\AiUsage\Models\AiUsageRecord;
use App\Modules\Billing\Enums\CreditHoldStatus;
use App\Modules\Billing\Models\CreditHold;
use App\Modules\Billing\Services\CreditBalanceSpendGate;
use App\Modules\Billing\Services\TeamBilling;
use App\Modules\CliAuth\Models\CliToken;
use App\Modules\Projects\Data\ProjectSettingsData;
use App\Modules\Projects\Enums\ProjectMode;
use App\Modules\Projects\Services\ProjectSettingsService;
use App\Modules\Translations\Enums\AiTranslationBatchItemStatus;
use App\Modules\Translations\Enums\AiTranslationBatchStatus;
use App\Modules\Translations\Enums\TranslationQaCheck;
use App\Modules\Translations\Enums\TranslationQaConfidence;
use App\Modules\Translations\Enums\TranslationQaSeverity;
use App\Modules\Translations\Enums\TranslationQuestionStatus;
use App\Modules\Translations\Jobs\BatchTranslateTranslationKeysJob;
use App\Modules\Translations\Jobs\ExportProjectLanguageToCdnJob;
use App\Modules\Translations\Models\AiTranslationBatch;
use App\Modules\Translations\Models\AiTranslationBatchItem;
use App\Modules\Translations\Models\AiTranslationTruncation;
use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Models\TranslationQaFinding;
use App\Modules\Translations\Models\TranslationQuestion;
use App\Modules\Translations\Models\TranslationQuestionKey;
use App\Modules\Translations\Models\TranslationRepair;
use App\Modules\Translations\Models\TranslationValue;
use App\Modules\Translations\Repositories\TranslationValueRepository;
use App\Modules\Translations\Services\AiBatch\AiTranslationBatchService;
use App\Modules\Translations\Services\AiSpendReservations;
use App\Modules\Translations\Services\AiTranslationBlockNotice;
use App\Modules\Translations\Services\AiTranslationService;
use App\Modules\Translations\Services\TranslationDispatchLockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    Queue::fake();
    config(['ai_translation.database_locks' => true]);
    $this->user = User::factory()->create();
    $this->team = Team::factory()->create();
    $this->team->users()->attach($this->user->id, ['role' => 'member']);
    $this->project = Project::factory()->create(['team_id' => $this->team->id]);

    app(ProjectSettingsService::class)->saveForProject($this->project, new ProjectSettingsData(
        default_language: language_token('en'),
        translated_languages: [language_token('de'), language_token('fr')],
        target_language_rules: [],
        translation_rules: 'Be clear.',
        translation_context: 'Web app.',
        mode: ProjectMode::Cdn->value,
    ));
});

test('manual translate queues batch jobs for missing translations only by default and never overwrites existing ones', function () {
    Bus::fake([BatchTranslateTranslationKeysJob::class]);

    $key1 = TranslationKey::factory()->create(['project_id' => $this->project->id, 'key' => 'nav.home']);
    $key2 = TranslationKey::factory()->create(['project_id' => $this->project->id, 'key' => 'nav.about']);

    TranslationValue::factory()->create([
        'translation_key_id' => $key1->id,
        'language_code' => language_token('en'),
        'translation_value' => 'Home',
        'version' => 0,
    ]);
    TranslationValue::factory()->create([
        'translation_key_id' => $key1->id,
        'language_code' => language_token('de'),
        'translation_value' => 'Startseite',
        'is_ai_translation' => true,
        'version' => 0,
    ]);
    TranslationValue::factory()->create([
        'translation_key_id' => $key2->id,
        'language_code' => language_token('en'),
        'translation_value' => 'About',
        'version' => 0,
    ]);

    $response = $this->actingAs($this->user, 'sanctum')
        ->postJson("/api/teams/{$this->team->slug}/projects/{$this->project->slug}/translations/translate", [
            'key_ids' => [$key1->public_id, $key2->public_id],
        ]);

    $response->assertOk()->assertJsonPath('data', [
        'queued_translations' => 3,
        'queued_keys' => 2,
        'languages' => [language_token('de'), language_token('fr')],
        'skipped_already_in_progress' => 0,
        'skipped_existing' => 1,
        'skipped_missing_source' => 0,
    ]);

    Bus::assertDispatched(BatchTranslateTranslationKeysJob::class, function (BatchTranslateTranslationKeysJob $job) use ($key2): bool {
        return $job->targetLanguage === language_token('de')
            && $job->defaultLanguage === language_token('en')
            && $job->processingMode === AiProcessingMode::Batch
            && $job->translationKeyIds === [$key2->id];
    });

    Bus::assertDispatched(BatchTranslateTranslationKeysJob::class, function (BatchTranslateTranslationKeysJob $job) use ($key1, $key2): bool {
        return $job->targetLanguage === language_token('fr')
            && $job->processingMode === AiProcessingMode::Batch
            && collect($job->translationKeyIds)->sort()->values()->all() === [$key1->id, $key2->id];
    });
});

test('overwrite_ai mode retranslates existing AI translations in batch mode while protecting human edits', function () {
    Bus::fake([BatchTranslateTranslationKeysJob::class]);

    $aiKey = TranslationKey::factory()->create(['project_id' => $this->project->id, 'key' => 'cta.save']);
    $humanKey = TranslationKey::factory()->create(['project_id' => $this->project->id, 'key' => 'cta.cancel']);

    foreach ([$aiKey, $humanKey] as $key) {
        TranslationValue::factory()->create([
            'translation_key_id' => $key->id,
            'language_code' => language_token('en'),
            'translation_value' => $key->key,
            'version' => 0,
        ]);
    }

    TranslationValue::factory()->create([
        'translation_key_id' => $aiKey->id,
        'language_code' => language_token('de'),
        'translation_value' => 'Speichern',
        'is_ai_translation' => true,
        'version' => 1,
    ]);

    TranslationValue::factory()->create([
        'translation_key_id' => $humanKey->id,
        'language_code' => language_token('de'),
        'translation_value' => 'Abbrechen (manuell)',
        'is_ai_translation' => false,
        'version' => 1,
    ]);

    // Truncation record should be cleared on manual trigger.
    AiTranslationTruncation::query()->create([
        'translation_key_id' => $aiKey->id,
        'language_code' => language_token('de'),
        'request_hash' => sha1('old'),
        'attempts' => 2,
    ]);

    $response = $this->actingAs($this->user, 'sanctum')
        ->postJson("/api/teams/{$this->team->slug}/projects/{$this->project->slug}/translations/translate", [
            'key_ids' => [$aiKey->public_id, $humanKey->public_id],
            'languages' => ['de'],
            'mode' => 'overwrite_ai',
        ]);

    $response->assertOk()->assertJsonPath('data', [
        'queued_translations' => 1,
        'queued_keys' => 1,
        'languages' => [language_token('de')],
        'skipped_already_in_progress' => 0,
        'skipped_existing' => 1,
        'skipped_missing_source' => 0,
    ]);

    expect(AiTranslationTruncation::query()->where('translation_key_id', $aiKey->id)->exists())->toBeFalse();

    Bus::assertDispatchedTimes(BatchTranslateTranslationKeysJob::class, 1);
    Bus::assertDispatched(BatchTranslateTranslationKeysJob::class, function (BatchTranslateTranslationKeysJob $job) use ($aiKey): bool {
        return $job->targetLanguage === language_token('de')
            && $job->processingMode === AiProcessingMode::Batch
            && $job->translationKeyIds === [$aiKey->id];
    });
});

test('manual translate rejects unconfigured or default languages and skips in-progress or sourceless keys', function () {
    Bus::fake([BatchTranslateTranslationKeysJob::class]);

    $keyWithLock = TranslationKey::factory()->create(['project_id' => $this->project->id, 'key' => 'k.locked']);
    $keyWithRepair = TranslationKey::factory()->create(['project_id' => $this->project->id, 'key' => 'k.repair']);
    $keyInBatch = TranslationKey::factory()->create(['project_id' => $this->project->id, 'key' => 'k.batch']);
    $keyWithoutSource = TranslationKey::factory()->create(['project_id' => $this->project->id, 'key' => 'k.nosource']);

    foreach ([$keyWithLock, $keyWithRepair, $keyInBatch] as $key) {
        TranslationValue::factory()->create([
            'translation_key_id' => $key->id,
            'language_code' => language_token('en'),
            'translation_value' => 'Source',
            'version' => 0,
        ]);
    }

    // Reject default language as target.
    $this->actingAs($this->user, 'sanctum')
        ->postJson("/api/teams/{$this->team->slug}/projects/{$this->project->slug}/translations/translate", [
            'key_ids' => [$keyWithLock->public_id],
            'languages' => ['en'],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['languages.0']);

    // Reserve lock, repair, and in-flight batch.
    app(TranslationDispatchLockService::class)->reserve($keyWithLock->id, language_token('de'));

    TranslationRepair::query()->create([
        'project_id' => $this->project->id,
        'translation_key_id' => $keyWithRepair->id,
        'language_code' => language_token('de'),
        'source_language' => language_token('en'),
        'source_value_id' => $keyWithRepair->translationValues()->firstOrFail()->id,
        'target_version' => 0,
        'candidate' => 'Broken',
        'processing_mode' => AiProcessingMode::Batch,
        'spend_key' => 'repair:'.Str::uuid(),
    ]);

    $batch = AiTranslationBatch::query()->create([
        'public_id' => (string) Str::uuid(),
        'logical_job_id' => (string) Str::uuid(),
        'provider' => 'openai',
        'model' => 'gpt-5-mini',
        'credential_source' => 'platform',
        'source_language' => language_token('en'),
        'target_language' => language_token('de'),
        'status' => AiTranslationBatchStatus::Submitted,
    ]);
    AiTranslationBatchItem::query()->create([
        'ai_translation_batch_id' => $batch->id,
        'translation_key_id' => $keyInBatch->id,
        'custom_id' => 'item-1',
        'status' => AiTranslationBatchItemStatus::Pending,
        'target_version' => 0,
    ]);

    $response = $this->actingAs($this->user, 'sanctum')
        ->postJson("/api/teams/{$this->team->slug}/projects/{$this->project->slug}/translations/translate", [
            'key_ids' => [$keyWithLock->public_id, $keyWithRepair->public_id, $keyInBatch->public_id, $keyWithoutSource->public_id],
            'languages' => ['de'],
        ]);

    $response->assertOk()->assertJsonPath('data', [
        'queued_translations' => 0,
        'queued_keys' => 0,
        'languages' => [],
        'skipped_already_in_progress' => 3,
        'skipped_existing' => 0,
        'skipped_missing_source' => 1,
    ]);

    Bus::assertNotDispatched(BatchTranslateTranslationKeysJob::class);
});

test('manual translate returns 409 when AI translation is paused for the team and index exposes ai_paused_reason', function () {
    Bus::fake([BatchTranslateTranslationKeysJob::class]);

    $key = TranslationKey::factory()->create(['project_id' => $this->project->id, 'key' => 'k.paused']);
    TranslationValue::factory()->create([
        'translation_key_id' => $key->id,
        'language_code' => language_token('en'),
        'translation_value' => 'Paused test',
        'version' => 0,
    ]);

    $mockReservations = Mockery::mock(AiSpendReservations::class);
    $mockReservations->shouldReceive('pausedReason')
        ->with($this->team->id)
        ->andReturn(AiTranslationBlockNotice::INSUFFICIENT_CREDIT);
    app()->instance(AiSpendReservations::class, $mockReservations);

    $this->actingAs($this->user, 'sanctum')
        ->getJson("/api/teams/{$this->team->slug}/projects/{$this->project->slug}/translations")
        ->assertOk()
        ->assertJsonPath('ai_paused_reason', AiTranslationBlockNotice::INSUFFICIENT_CREDIT);

    $this->actingAs($this->user, 'sanctum')
        ->postJson("/api/teams/{$this->team->slug}/projects/{$this->project->slug}/translations/translate", [
            'key_ids' => [$key->public_id],
        ])
        ->assertStatus(409)
        ->assertJsonPath('reason', AiTranslationBlockNotice::INSUFFICIENT_CREDIT);

    Bus::assertNotDispatched(BatchTranslateTranslationKeysJob::class);
});

test('deleting a translation key cascades related records, prunes empty open questions, keeps usage records, and schedules CDN exports', function () {
    $key = TranslationKey::factory()->create(['project_id' => $this->project->id, 'key' => 'obsolete.key']);
    $otherKey = TranslationKey::factory()->create(['project_id' => $this->project->id, 'key' => 'keep.key']);

    $enVal = TranslationValue::factory()->create([
        'translation_key_id' => $key->id,
        'language_code' => language_token('en'),
        'translation_value' => 'Obsolete',
        'version' => 0,
    ]);
    $deVal = TranslationValue::factory()->create([
        'translation_key_id' => $key->id,
        'language_code' => language_token('de'),
        'translation_value' => 'Veraltet',
        'version' => 0,
    ]);
    $otherEnVal = TranslationValue::factory()->create([
        'translation_key_id' => $otherKey->id,
        'language_code' => language_token('en'),
        'translation_value' => 'Keep',
        'version' => 0,
    ]);

    TranslationQaFinding::query()->create([
        'public_id' => (string) Str::uuid(),
        'project_id' => $this->project->id,
        'translation_key_id' => $key->id,
        'language_code' => language_token('de'),
        'source_value_id' => $enVal->id,
        'target_value_id' => $deVal->id,
        'fingerprint' => sha1('fp'),
        'check_type' => TranslationQaCheck::MissingVariable,
        'severity' => TranslationQaSeverity::Error,
        'confidence' => TranslationQaConfidence::High,
        'repairable' => true,
        'is_notifiable' => false,
    ]);

    // Open question referencing only the deleted key -> should be pruned.
    $soleOpenQuestion = TranslationQuestion::query()->create([
        'project_id' => $this->project->id,
        'term' => 'obsolete',
        'question' => 'What does obsolete mean?',
        'suggested_answers' => ['Old'],
        'status' => TranslationQuestionStatus::Open,
    ]);
    TranslationQuestionKey::query()->create([
        'translation_question_id' => $soleOpenQuestion->id,
        'translation_key_id' => $key->id,
        'source_value_id' => $enVal->id,
        'language_codes' => [language_token('de')],
        'top_likelihood' => 50,
    ]);

    $enValV1 = TranslationValue::factory()->create([
        'translation_key_id' => $key->id,
        'language_code' => language_token('en'),
        'translation_value' => 'Obsolete v2',
        'version' => 1,
    ]);

    // Open question shared with another key -> must stay.
    $sharedOpenQuestion = TranslationQuestion::query()->create([
        'project_id' => $this->project->id,
        'term' => 'shared',
        'question' => 'What does shared mean?',
        'suggested_answers' => ['Common'],
        'status' => TranslationQuestionStatus::Open,
    ]);
    TranslationQuestionKey::query()->create([
        'translation_question_id' => $sharedOpenQuestion->id,
        'translation_key_id' => $key->id,
        'source_value_id' => $enValV1->id,
        'language_codes' => [language_token('de')],
        'top_likelihood' => 50,
    ]);
    TranslationQuestionKey::query()->create([
        'translation_question_id' => $sharedOpenQuestion->id,
        'translation_key_id' => $otherKey->id,
        'source_value_id' => $otherEnVal->id,
        'language_codes' => [language_token('de')],
        'top_likelihood' => 50,
    ]);

    // Usage record should survive with translation_key_id = null.
    $usage = AiUsageRecord::factory()->create([
        'team_id' => $this->team->id,
        'project_id' => $this->project->id,
        'translation_key_id' => $key->id,
    ]);

    expect(app(TeamBilling::class)->sourceKeyCount($this->team))->toBe(2);

    $this->actingAs($this->user, 'sanctum')
        ->deleteJson("/api/teams/{$this->team->slug}/projects/{$this->project->slug}/translations/{$key->public_id}")
        ->assertNoContent();

    expect(TranslationKey::query()->find($key->id))->toBeNull();
    expect(TranslationValue::query()->where('translation_key_id', $key->id)->count())->toBe(0);
    expect(TranslationQaFinding::query()->where('translation_key_id', $key->id)->count())->toBe(0);
    expect(TranslationQuestion::query()->find($soleOpenQuestion->id))->toBeNull();
    expect(TranslationQuestion::query()->find($sharedOpenQuestion->id))->not->toBeNull();
    expect($usage->fresh()?->translation_key_id)->toBeNull();
    expect(app(TeamBilling::class)->sourceKeyCount($this->team))->toBe(1);

    Queue::assertPushed(ExportProjectLanguageToCdnJob::class, fn (ExportProjectLanguageToCdnJob $job) => $job->projectId === $this->project->id && $job->languageCode === language_token('en'));
    Queue::assertPushed(ExportProjectLanguageToCdnJob::class, fn (ExportProjectLanguageToCdnJob $job) => $job->projectId === $this->project->id && $job->languageCode === language_token('de'));
    Queue::assertNotPushed(ExportProjectLanguageToCdnJob::class, fn (ExportProjectLanguageToCdnJob $job) => $job->languageCode === language_token('fr'));
});

test('CLI project-scoped translate and remove endpoints work with CLI tokens and isolate projects', function () {
    Bus::fake([BatchTranslateTranslationKeysJob::class]);

    $key = TranslationKey::factory()->create(['project_id' => $this->project->id, 'key' => 'pages/home.title']);
    TranslationValue::factory()->create([
        'translation_key_id' => $key->id,
        'language_code' => language_token('en'),
        'translation_value' => 'Welcome',
        'version' => 0,
    ]);

    $foreignProject = Project::factory()->create();
    $foreignKey = TranslationKey::factory()->create(['project_id' => $foreignProject->id, 'key' => 'secret.key']);

    $plainToken = 'cli_'.Str::random(40);
    CliToken::factory()->create([
        'type' => CliToken::TYPE_API_TOKEN,
        'user_id' => $this->user->id,
        'team_id' => $this->team->id,
        'project_id' => $this->project->id,
        'name' => 'Test CLI token',
        'token_hash' => hash('sha256', $plainToken),
        'secret_suffix' => (string) Str::upper(Str::substr($plainToken, -6)),
        'scopes' => ['translations:write'],
        'expires_at' => null,
    ]);

    // Translate by key name via CLI token
    $this->withToken($plainToken)
        ->postJson("/api/projects/{$this->project->public_id}/translation-keys/translate", [
            'keys' => ['pages/home.title'],
            'languages' => ['de'],
        ])
        ->assertOk()
        ->assertJsonPath('data.queued_translations', 1)
        ->assertJsonPath('data.queued_keys', 1);

    Bus::assertDispatched(BatchTranslateTranslationKeysJob::class, fn (BatchTranslateTranslationKeysJob $job) => $job->processingMode === AiProcessingMode::Batch
        && $job->targetLanguage === language_token('de')
        && $job->translationKeyIds === [$key->id]);

    // Cross-project forbidden for CLI token
    $this->withToken($plainToken)
        ->deleteJson("/api/projects/{$foreignProject->public_id}/translation-keys?key=".urlencode($foreignKey->key))
        ->assertForbidden();

    // Remove by key name (with slash in key name!) via query param
    $this->withToken($plainToken)
        ->deleteJson("/api/projects/{$this->project->public_id}/translation-keys?key=".urlencode('pages/home.title'))
        ->assertOk()
        ->assertJsonPath('data', [
            'id' => $key->public_id,
            'key' => 'pages/home.title',
            'deleted' => true,
        ]);

    expect(TranslationKey::query()->find($key->id))->toBeNull();
});

test('cannot delete or translate keys belonging to another project', function () {
    $otherProject = Project::factory()->create(['team_id' => $this->team->id]);
    $otherKey = TranslationKey::factory()->create(['project_id' => $otherProject->id, 'key' => 'other.key']);

    $this->actingAs($this->user, 'sanctum')
        ->deleteJson("/api/teams/{$this->team->slug}/projects/{$this->project->slug}/translations/{$otherKey->public_id}")
        ->assertNotFound();

    $this->actingAs($this->user, 'sanctum')
        ->postJson("/api/teams/{$this->team->slug}/projects/{$this->project->slug}/translations/translate", [
            'key_ids' => [$otherKey->public_id],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['key_ids']);
});

test('read-only token cannot translate or delete translation keys', function () {
    $readOnlyToken = $this->user->createToken('read-only', ['mcp:read'])->plainTextToken;
    $ownKey = TranslationKey::factory()->create(['project_id' => $this->project->id, 'key' => 'own.key']);

    $this->withToken($readOnlyToken)
        ->postJson("/api/teams/{$this->team->slug}/projects/{$this->project->slug}/translations/translate", [
            'key_ids' => [$ownKey->public_id],
        ])
        ->assertForbidden();

    $this->withToken($readOnlyToken)
        ->deleteJson("/api/teams/{$this->team->slug}/projects/{$this->project->slug}/translations/{$ownKey->public_id}")
        ->assertForbidden();

    $this->withToken($readOnlyToken)
        ->postJson("/api/projects/{$this->project->public_id}/translation-keys/translate", [
            'keys' => [$ownKey->key],
        ])
        ->assertForbidden();

    $this->withToken($readOnlyToken)
        ->deleteJson("/api/projects/{$this->project->public_id}/translation-keys?key=".urlencode($ownKey->key))
        ->assertForbidden();
});

test('empty languages array is rejected instead of silently selecting all target languages', function () {
    $key = TranslationKey::factory()->create(['project_id' => $this->project->id, 'key' => 'nav.home']);
    TranslationValue::factory()->create([
        'translation_key_id' => $key->id,
        'language_code' => language_token('en'),
        'translation_value' => 'Home',
        'version' => 0,
    ]);

    $this->actingAs($this->user, 'sanctum')
        ->postJson("/api/teams/{$this->team->slug}/projects/{$this->project->slug}/translations/translate", [
            'key_ids' => [$key->public_id],
            'languages' => [],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['languages']);
});

test('key lookup preserves leading/trailing whitespace and requires exact spelling on delete and translate', function () {
    $spacedKey = TranslationKey::factory()->create(['project_id' => $this->project->id, 'key' => ' spaced.key ']);
    TranslationValue::factory()->create([
        'translation_key_id' => $spacedKey->id,
        'language_code' => language_token('en'),
        'translation_value' => 'Spaced',
        'version' => 0,
    ]);

    // Trimmed spelling must not match the whitespace-padded key.
    $this->actingAs($this->user, 'sanctum')
        ->deleteJson("/api/projects/{$this->project->public_id}/translation-keys?key=".rawurlencode('spaced.key'))
        ->assertNotFound();

    // Case mismatch must not match.
    $this->actingAs($this->user, 'sanctum')
        ->deleteJson("/api/projects/{$this->project->public_id}/translation-keys?key=".rawurlencode(' SPACED.KEY '))
        ->assertNotFound();

    expect(TranslationKey::query()->find($spacedKey->id))->not->toBeNull();

    // Exact whitespace-preserved spelling succeeds for translate and delete.
    Bus::fake([BatchTranslateTranslationKeysJob::class]);
    $this->actingAs($this->user, 'sanctum')
        ->postJson("/api/projects/{$this->project->public_id}/translation-keys/translate", [
            'keys' => [' spaced.key '],
            'languages' => ['de'],
        ])
        ->assertOk()
        ->assertJsonPath('data.queued_translations', 1);

    $this->actingAs($this->user, 'sanctum')
        ->deleteJson("/api/projects/{$this->project->public_id}/translation-keys?key=".rawurlencode(' spaced.key '))
        ->assertOk()
        ->assertJsonPath('data.key', ' spaced.key ');

    expect(TranslationKey::query()->find($spacedKey->id))->toBeNull();
});

test('sync run endpoint still trims default_value so trailing whitespace does not trigger retranslation', function () {
    $key = TranslationKey::factory()->create(['project_id' => $this->project->id, 'key' => 'sync.hello']);
    TranslationValue::factory()->create([
        'translation_key_id' => $key->id,
        'language_code' => language_token('en'),
        'translation_value' => 'Hello',
        'version' => 0,
    ]);

    $this->actingAs($this->user, 'sanctum')
        ->postJson("/api/teams/{$this->team->slug}/projects/{$this->project->slug}/translation-sync-runs", [
            'source_language' => 'en',
            'keys' => [
                ['key' => 'sync.hello', 'default_value' => 'Hello '],
            ],
        ])
        ->assertAccepted();

    expect($key->translationValues()->where('language_code', language_token('en'))->count())->toBe(1);
});

test('deleting a key with a pending repair releases its open spend hold', function () {
    $key = TranslationKey::factory()->create(['project_id' => $this->project->id, 'key' => 'repair.key']);
    $enVal = TranslationValue::factory()->create([
        'translation_key_id' => $key->id,
        'language_code' => language_token('en'),
        'translation_value' => 'Hello :name',
        'version' => 0,
    ]);

    $spendKey = 'repair:'.Str::uuid();
    TranslationRepair::query()->create([
        'project_id' => $this->project->id,
        'translation_key_id' => $key->id,
        'language_code' => language_token('de'),
        'source_language' => language_token('en'),
        'source_value_id' => $enVal->id,
        'target_version' => 0,
        'candidate' => 'Hallo',
        'processing_mode' => AiProcessingMode::Batch,
        'spend_key' => $spendKey,
    ]);

    $hold = CreditHold::query()->create([
        'team_id' => $this->team->id,
        'key' => $spendKey,
        'amount_usd_micros' => 1000,
        'status' => CreditHoldStatus::Held,
        'expires_at' => now()->addHour(),
    ]);

    config(['external_services.mode' => 'live', 'billing.enabled' => true]);
    app()->instance(AiSpendGate::class, app(CreditBalanceSpendGate::class));

    $this->actingAs($this->user, 'sanctum')
        ->deleteJson("/api/teams/{$this->team->slug}/projects/{$this->project->slug}/translations/{$key->public_id}")
        ->assertNoContent();

    expect(TranslationRepair::query()->where('translation_key_id', $key->id)->exists())->toBeFalse()
        ->and($hold->fresh()?->status)->toBe(CreditHoldStatus::Released);
});

test('overwrite_ai retranslates AI targets including reverted source text while respecting intervening human edits', function () {
    $aiKey = TranslationKey::factory()->create(['project_id' => $this->project->id, 'key' => 'ai.reverted']);
    $humanEditKey = TranslationKey::factory()->create(['project_id' => $this->project->id, 'key' => 'ai.edited']);

    $srcV0 = TranslationValue::factory()->create([
        'translation_key_id' => $aiKey->id,
        'language_code' => language_token('en'),
        'translation_value' => 'Save',
        'version' => 1,
    ]);
    // Source was edited and then reverted to identical text ("Save").
    TranslationValue::factory()->create([
        'translation_key_id' => $aiKey->id,
        'language_code' => language_token('en'),
        'translation_value' => 'Save',
        'version' => 2,
    ]);
    TranslationValue::factory()->create([
        'translation_key_id' => $aiKey->id,
        'language_code' => language_token('de'),
        'translation_value' => 'Alte Speicherung',
        'is_ai_translation' => true,
        'source_value_id' => $srcV0->id,
        'version' => 1,
    ]);

    $humanSrc = TranslationValue::factory()->create([
        'translation_key_id' => $humanEditKey->id,
        'language_code' => language_token('en'),
        'translation_value' => 'Cancel',
        'version' => 1,
    ]);
    TranslationValue::factory()->create([
        'translation_key_id' => $humanEditKey->id,
        'language_code' => language_token('de'),
        'translation_value' => 'AI Abbrechen',
        'is_ai_translation' => true,
        'source_value_id' => $humanSrc->id,
        'version' => 1,
    ]);

    $job = (new BatchTranslateTranslationKeysJob(
        translationKeyIds: [$aiKey->id, $humanEditKey->id],
        targetLanguage: language_token('de'),
        defaultLanguage: language_token('en'),
        processingMode: AiProcessingMode::Standard,
        forceRetranslate: true,
    ))->captureTargetVersions();

    // A human edits $humanEditKey AFTER dispatch but BEFORE the job runs -> must win!
    TranslationValue::factory()->create([
        'translation_key_id' => $humanEditKey->id,
        'language_code' => language_token('de'),
        'translation_value' => 'Manuell Abbrechen',
        'is_ai_translation' => false,
        'source_value_id' => $humanSrc->id,
        'version' => 2,
    ]);

    $aiService = Mockery::mock(AiTranslationService::class);
    $aiService->shouldReceive('keptOutput')->andReturnNull();
    $aiService->shouldReceive('wasPaid')->andReturnFalse();
    $aiService->shouldReceive('bindOutput');
    $aiService->shouldReceive('forgetOutput');
    $aiService->shouldReceive('translateFromLanguage')
        ->once()
        ->withArgs(fn (TranslationKey $key): bool => $key->id === $aiKey->id)
        ->andReturn(['translated_value' => 'Speichern', 'question' => null]);

    $job->handle($aiService, new TranslationValueRepository, app(TranslationDispatchLockService::class));

    $valuesRepo = new TranslationValueRepository;
    expect($valuesRepo->getLatestValuesForKey($aiKey)->get(language_token('de'))?->translation_value)->toBe('Speichern')
        ->and($valuesRepo->getLatestValuesForKey($humanEditKey)->get(language_token('de'))?->translation_value)->toBe('Manuell Abbrechen');
});

test('batch fallback preserves forceRetranslate flag from batch items', function () {
    Bus::fake([BatchTranslateTranslationKeysJob::class]);

    $key = TranslationKey::factory()->create(['project_id' => $this->project->id, 'key' => 'batch.forced']);
    $batch = AiTranslationBatch::query()->create([
        'public_id' => (string) Str::uuid(),
        'logical_job_id' => (string) Str::uuid(),
        'provider' => 'openai',
        'model' => 'gpt-5-mini',
        'credential_source' => 'platform',
        'source_language' => language_token('en'),
        'target_language' => language_token('de'),
        'status' => AiTranslationBatchStatus::Finished,
        'fallback_pending' => true,
    ]);
    AiTranslationBatchItem::query()->create([
        'ai_translation_batch_id' => $batch->id,
        'translation_key_id' => $key->id,
        'project_id' => $this->project->id,
        'team_id' => $this->team->id,
        'status' => AiTranslationBatchItemStatus::Fallback,
        'target_version' => 1,
        'force_retranslate' => true,
    ]);

    app(AiTranslationBatchService::class)->poll($batch);

    Bus::assertDispatched(BatchTranslateTranslationKeysJob::class, function (BatchTranslateTranslationKeysJob $job) use ($key): bool {
        $reflection = new ReflectionProperty($job, 'forceRetranslate');

        return $job->processingMode === AiProcessingMode::Standard
            && $job->translationKeyIds === [$key->id]
            && $reflection->getValue($job) === true;
    });
});

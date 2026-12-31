<?php

use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use App\Modules\CliAuth\Models\CliToken;
use App\Modules\Projects\Data\ProjectSettingsData;
use App\Modules\Projects\Enums\ProjectSettingKey;
use App\Modules\Projects\Services\ProjectSettingsService;
use App\Modules\Projects\Services\LanguageTokenService;
use App\Modules\Translations\Exceptions\SkippedTranslationJobDispatchException;
use App\Modules\Translations\Jobs\BatchTranslateTranslationKeysJob;
use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Models\TranslationValue;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

uses(\Illuminate\Foundation\Testing\RefreshDatabase::class);

function createCliTokenForUpload(User $user, Project $project, array $scopes = ['*'], array $overrides = []): array
{
    $plainToken = Str::random(40);
    $token = CliToken::factory()->create(array_merge([
        'type' => CliToken::TYPE_API_TOKEN,
        'name' => 'Test CLI Token',
        'scopes' => $scopes,
        'token_hash' => hash('sha256', $plainToken),
        'secret_suffix' => (string) Str::upper(Str::substr($plainToken, -6)),
        'user_id' => $user->id,
        'project_id' => $project->id,
        'expires_at' => null,
    ], $overrides));

    return [$plainToken, $token];
}

// --- T010: Feature test for existing keys endpoint ---

test('existing keys endpoint returns all keys for a project', function () {
    $team = Team::factory()->create();
    $user = User::factory()->asTeamOwner($team)->create();
    $project = Project::factory()->create(['team_id' => $team->id]);

    TranslationKey::factory()->create(['project_id' => $project->id, 'key' => 'home.title']);
    TranslationKey::factory()->create(['project_id' => $project->id, 'key' => 'home.subtitle']);
    TranslationKey::factory()->create(['project_id' => $project->id, 'key' => 'nav.back']);

    [$plainToken] = createCliTokenForUpload($user, $project);

    $response = $this
        ->withHeader('Authorization', 'Bearer ' . $plainToken)
        ->getJson("/api/projects/{$project->public_id}/translation-keys");

    $response->assertOk();
    $response->assertJsonStructure(['data' => ['keys']]);
    expect($response->json('data.keys'))->toHaveCount(3);
    expect($response->json('data.keys'))->toContain('home.title', 'home.subtitle', 'nav.back');
});

test('source key discovery only requires the default language setting', function () {
    $team = Team::factory()->create();
    $user = User::factory()->asTeamOwner($team)->create();
    $project = Project::factory()->for($team)->create();
    $project->settings()->create([
        'setting_key' => ProjectSettingKey::DefaultLanguage->value,
        'setting_value' => 'en',
    ]);

    $sourceKey = TranslationKey::factory()->for($project)->create(['key' => 'home.title']);
    TranslationValue::factory()->for($sourceKey)->forLanguage('en')->create();
    $targetOnlyKey = TranslationKey::factory()->for($project)->create(['key' => 'home.subtitle']);
    TranslationValue::factory()->for($targetOnlyKey)->forLanguage('de')->create();

    [$plainToken] = createCliTokenForUpload($user, $project);
    $response = $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->getJson("/api/projects/{$project->public_id}/translation-keys?includeSourceKeys=1");

    $response->assertOk()->assertJsonPath('data.sourceKeys', ['home.title']);
    expect($response->json('data.keys'))->toEqualCanonicalizing(['home.title', 'home.subtitle']);
});

test('source key discovery tells users how to set the missing default language', function (?string $language) {
    $team = Team::factory()->create();
    $user = User::factory()->asTeamOwner($team)->create();
    $project = Project::factory()->for($team)->create();
    if ($language !== null) {
        $project->settings()->create([
            'setting_key' => ProjectSettingKey::DefaultLanguage->value,
            'setting_value' => $language,
        ]);
    }
    [$plainToken] = createCliTokenForUpload($user, $project);

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->getJson("/api/projects/{$project->public_id}/translation-keys?includeSourceKeys=1")
        ->assertUnprocessable()
        ->assertJsonPath(
            'message',
            'Open Project Settings, set Default Language to the language of your source files, click Save, and rerun your push command.'
        );
})->with(['missing' => null, 'blank' => '   ']);

test('upload preserves whitespace in keys and source text without changing a different key', function () {
    $team = Team::factory()->create();
    $user = User::factory()->asTeamOwner($team)->create();
    $project = Project::factory()->for($team)->create();
    [$token] = createCliTokenForUpload($user, $project, ['translations:write']);
    $other = TranslationKey::factory()->for($project)->create(['key' => 'Hello:']);
    TranslationValue::factory()->for($other)->forLanguage('en')->create(['translation_value' => 'Welcome']);
    $key = TranslationKey::factory()->for($project)->create(['key' => ' Hello: ']);
    TranslationValue::factory()->for($key)->forLanguage('de')->create(['translation_value' => 'Hallo: ']);

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->postJson("/api/projects/{$project->public_id}/translation-keys", ['entries' => [[
            'translationKey' => ' Hello: ',
            'sourceValue' => ' Hello: ',
            'sourceLanguage' => 'en',
            'codeContext' => ' home.vue ',
        ]]])
        ->assertOk();

    expect($other->translationValues()->sole()->translation_value)->toBe('Welcome');
    expect($key->fresh()->context)->toBe('home.vue');
    expect($key->translationValues()->pluck('translation_value', 'language_code')->all())
        ->toMatchArray([language_token('en') => ' Hello: ', language_token('de') => 'Hallo: ']);
});

test('an upload never writes a different key when the database ignores trailing spaces', function (bool $cli) {
    Bus::fake();
    $team = Team::factory()->create();
    $user = User::factory()->asTeamOwner($team)->create();
    $project = Project::factory()->for($team)->create();
    app(ProjectSettingsService::class)->saveForProject($project, new ProjectSettingsData(
        default_language: 'en',
        translated_languages: ['de'],
        target_language_rules: [],
        translation_rules: '',
        translation_context: '',
        cdn_output_format: 'json',
    ));
    $original = TranslationKey::factory()->for($project)->create(['key' => 'title', 'context' => 'original']);
    TranslationValue::factory()->for($original)->forLanguage('en')->create(['translation_value' => 'Title']);
    $collides = $project->translationKeys()->where('key', 'title ')->exists();

    if ($cli) {
        [$token] = createCliTokenForUpload($user, $project, ['translations:write']);
        $this->withHeader('Authorization', 'Bearer '.$token);
    } else {
        $this->actingAs($user);
    }

    $response = $this->postJson("/api/projects/{$project->public_id}/translation-keys", ['entries' => [
        ['translationKey' => 'other', 'sourceValue' => 'Other', 'sourceLanguage' => 'en'],
        ['translationKey' => 'title ', 'sourceValue' => 'Different', 'sourceLanguage' => 'en', 'codeContext' => ['new.vue']],
    ]]);

    if ($collides) {
        $response->assertUnprocessable()->assertJsonValidationErrors(['entries.1.translationKey']);
        expect($project->translationKeys()->count())->toBe(1);
        Bus::assertNothingDispatched();
    } else {
        $response->assertOk();
        $distinct = $project->translationKeys()->where('key', 'title ')->sole();
        expect($distinct->translationValues()->sole()->translation_value)->toBe('Different');
    }

    expect($original->refresh()->context)->toBe('original');
    expect($original->translationValues()->sole()->translation_value)->toBe('Title');
})->with(['CLI' => true, 'session' => false]);

test('uploading the first source value on an imported key only queues missing targets', function () {
    $team = Team::factory()->create();
    $user = User::factory()->asTeamOwner($team)->create();
    $project = Project::factory()->create(['team_id' => $team->id]);
    app(ProjectSettingsService::class)->saveForProject($project, new ProjectSettingsData(
        default_language: 'en',
        translated_languages: ['de', 'da'],
        target_language_rules: [],
        translation_rules: '',
        translation_context: '',
        cdn_output_format: 'json',
    ));

    $key = TranslationKey::factory()->create(['project_id' => $project->id, 'key' => 'form.weeks']);
    TranslationValue::factory()->create([
        'translation_key_id' => $key->id,
        'language_code' => language_token('de'),
        'translation_value' => 'Wochen',
        'version' => 1,
        'is_ai_translation' => false,
    ]);
    [$plainToken] = createCliTokenForUpload($user, $project, ['translations:write']);
    $url = "/api/projects/{$project->public_id}/translation-keys";
    $this->withHeader('Authorization', 'Bearer '.$plainToken);
    Bus::fake();

    $this->getJson($url)->assertOk()->assertExactJson(['data' => ['keys' => ['form.weeks']]]);
    $this->getJson($url.'?includeSourceKeys=1')->assertOk()
        ->assertExactJson(['data' => ['keys' => ['form.weeks'], 'sourceKeys' => []]]);

    $payload = ['entries' => [[
        'translationKey' => 'form.weeks',
        'sourceValue' => 'Weeks',
        'sourceLanguage' => 'en',
    ]]];
    $this->postJson($url, $payload)->assertOk()->assertJsonPath('data.accepted', 1);
    $this->getJson($url.'?includeSourceKeys=1')->assertOk()
        ->assertExactJson(['data' => ['keys' => ['form.weeks'], 'sourceKeys' => ['form.weeks']]]);
    $this->getJson($url.'?includeSourceKeys=1&includeSourceValues=1')->assertOk()
        ->assertExactJson(['data' => [
            'keys' => ['form.weeks'],
            'sourceKeys' => ['form.weeks'],
            'sourceValues' => ['form.weeks' => 'Weeks'],
        ]]);
    $this->postJson($url, $payload)->assertOk()->assertJsonPath('data.skipped', 1);

    expect($key->translationValues()->pluck('translation_value', 'language_code')->all())
        ->toMatchArray([language_token('en') => 'Weeks', language_token('de') => 'Wochen'])
        ->toHaveCount(2);
    Bus::assertBatchCount(1);
    Bus::assertBatched(fn ($batch) => $batch->jobs->count() === 1
        && $batch->jobs->first() instanceof BatchTranslateTranslationKeysJob
        && $batch->jobs->first()->targetLanguage === language_token('da')
        && $batch->jobs->first()->translationKeyIds === [$key->id]);
});

test('only changed source text queues translation jobs on re-upload', function (bool $changeSource) {
    $team = Team::factory()->create();
    $user = User::factory()->asTeamOwner($team)->create();
    $project = Project::factory()->create(['team_id' => $team->id]);
    app(ProjectSettingsService::class)->saveForProject($project, new ProjectSettingsData(
        default_language: 'en',
        translated_languages: ['de'],
        target_language_rules: [],
        translation_rules: '',
        translation_context: '',
        cdn_output_format: 'json',
    ));
    $key = TranslationKey::factory()->create(['project_id' => $project->id, 'key' => 'form.weeks', 'context' => 'old.vue:1']);
    TranslationValue::factory()->for($key)->forLanguage(language_token('en'))->create(['translation_value' => 'Weeks']);
    TranslationValue::factory()->for($key)->forLanguage(language_token('de'))->create(['translation_value' => 'Wochen', 'is_ai_translation' => false]);
    [$plainToken] = createCliTokenForUpload($user, $project, ['translations:write']);
    Bus::fake();

    $this->withHeader('Authorization', 'Bearer '.$plainToken)
        ->postJson("/api/projects/{$project->public_id}/translation-keys", ['entries' => [[
            'translationKey' => 'form.weeks',
            'sourceValue' => $changeSource ? 'Weeks left' : 'Weeks',
            'sourceLanguage' => 'en',
            'codeContext' => 'new.vue:2',
        ]]])
        ->assertOk()
        ->assertJsonPath('data.accepted', 1);

    expect($key->refresh()->context)->toBe('new.vue:2');
    if (! $changeSource) {
        Bus::assertNothingBatched();

        return;
    }

    Bus::assertBatched(fn ($batch) => $batch->jobs->count() === 1
        && $batch->jobs->first()->translationKeyIds === [$key->id]);
})->with([
    'context only' => false,
    'source changed' => true,
]);

test('existing keys endpoint allows a team scoped token within the same team', function () {
    $team = Team::factory()->create();
    $user = User::factory()->asTeamOwner($team)->create();
    $project = Project::factory()->create(['team_id' => $team->id]);

    TranslationKey::factory()->create(['project_id' => $project->id, 'key' => 'home.title']);

    [$plainToken] = createCliTokenForUpload($user, $project, ['*'], [
        'project_id' => null,
        'team_id' => $team->id,
    ]);

    $response = $this
        ->withHeader('Authorization', 'Bearer ' . $plainToken)
        ->getJson("/api/projects/{$project->public_id}/translation-keys");

    $response->assertOk();
    expect($response->json('data.keys'))->toContain('home.title');
});

test('existing keys endpoint rejects a team scoped token for a different team project', function () {
    $teamA = Team::factory()->create();
    $teamB = Team::factory()->create();
    $user = User::factory()->asTeamOwner($teamA)->create();
    $projectA = Project::factory()->create(['team_id' => $teamA->id]);
    $projectB = Project::factory()->create(['team_id' => $teamB->id]);

    [$plainToken] = createCliTokenForUpload($user, $projectA, ['*'], [
        'project_id' => null,
        'team_id' => $teamA->id,
    ]);

    $response = $this
        ->withHeader('Authorization', 'Bearer ' . $plainToken)
        ->getJson("/api/projects/{$projectB->public_id}/translation-keys");

    $response->assertForbidden();
});

test('existing keys endpoint allows an authenticated user on an accessible team project', function () {
    $team = Team::factory()->create();
    $user = User::factory()->asTeamOwner($team)->create();
    $project = Project::factory()->create(['team_id' => $team->id]);

    TranslationKey::factory()->create(['project_id' => $project->id, 'key' => 'home.title']);

    $response = $this
        ->actingAs($user, 'sanctum')
        ->getJson("/api/projects/{$project->public_id}/translation-keys");

    $response->assertOk();
    expect($response->json('data.keys'))->toContain('home.title');
});

test('existing keys endpoint rejects an authenticated user outside the project team', function () {
    $teamA = Team::factory()->create();
    $teamB = Team::factory()->create();
    $user = User::factory()->asTeamOwner($teamA)->create();
    $project = Project::factory()->create(['team_id' => $teamB->id]);

    $response = $this
        ->actingAs($user, 'sanctum')
        ->getJson("/api/projects/{$project->public_id}/translation-keys");

    $response->assertForbidden();
});

test('existing keys endpoint returns empty array for project with no keys', function () {
    $team = Team::factory()->create();
    $user = User::factory()->asTeamOwner($team)->create();
    $project = Project::factory()->create(['team_id' => $team->id]);

    [$plainToken] = createCliTokenForUpload($user, $project);

    $response = $this
        ->withHeader('Authorization', 'Bearer ' . $plainToken)
        ->getJson("/api/projects/{$project->public_id}/translation-keys");

    $response->assertOk();
    expect($response->json('data.keys'))->toBeArray()->toBeEmpty();
});

// --- T011: Feature test for successful upload with new keys ---

test('upload stores new translation keys and returns counts', function () {
    $team = Team::factory()->create();
    $user = User::factory()->asTeamOwner($team)->create();
    $project = Project::factory()->create(['team_id' => $team->id]);

    [$plainToken] = createCliTokenForUpload($user, $project, ['translations:write']);

    Bus::fake();

    $response = $this
        ->withHeader('Authorization', 'Bearer ' . $plainToken)
        ->postJson("/api/projects/{$project->public_id}/translation-keys", [
            'entries' => [
                [
                    'translationKey' => 'home.welcome',
                    'sourceValue' => 'Welcome',
                    'sourceLanguage' => 'en',
                    'codeContext' => 'src/pages/Home.vue:12',
                ],
                [
                    'translationKey' => 'home.goodbye',
                    'sourceValue' => 'Goodbye',
                    'sourceLanguage' => 'en',
                    'codeContext' => 'src/pages/Home.vue:15',
                ],
            ],
        ]);

    $response->assertOk();
    $response->assertJsonStructure(['data' => ['accepted', 'skipped', 'duplicates']]);
    expect($response->json('data.accepted'))->toBe(2);
    expect($response->json('data.skipped'))->toBe(0);
    expect($response->json('data.duplicates'))->toBe(0);

    $this->assertDatabaseHas('translation_keys', [
        'project_id' => $project->id,
        'key' => 'home.welcome',
    ]);
    $this->assertDatabaseHas('translation_keys', [
        'project_id' => $project->id,
        'key' => 'home.goodbye',
    ]);
});

test('upload keeps a single normalized source language across initial upload and re-upload', function () {
    $team = Team::factory()->create();
    $user = User::factory()->asTeamOwner($team)->create();
    $project = Project::factory()->create(['team_id' => $team->id]);
    $sourceLanguage = app(LanguageTokenService::class)
        ->normalizeTokenOrLanguage('en');

    [$plainToken] = createCliTokenForUpload($user, $project, ['translations:write']);

    Bus::fake();

    $this
        ->withHeader('Authorization', 'Bearer ' . $plainToken)
        ->postJson("/api/projects/{$project->public_id}/translation-keys", [
            'entries' => [
                [
                    'translationKey' => 'home.welcome',
                    'sourceValue' => 'Welcome',
                    'sourceLanguage' => 'en',
                    'codeContext' => 'src/pages/Home.vue:12',
                ],
            ],
        ])
        ->assertOk();

    $this
        ->withHeader('Authorization', 'Bearer ' . $plainToken)
        ->postJson("/api/projects/{$project->public_id}/translation-keys", [
            'entries' => [
                [
                    'translationKey' => 'home.welcome',
                    'sourceValue' => 'Welcome back',
                    'sourceLanguage' => 'en',
                    'codeContext' => 'src/pages/Home.vue:12',
                ],
            ],
        ])
        ->assertOk();

    $translationKey = TranslationKey::query()
        ->where('project_id', $project->id)
        ->where('key', 'home.welcome')
        ->first();

    expect($translationKey)->not->toBeNull();

    $sourceValues = TranslationValue::query()
        ->where('translation_key_id', $translationKey->id)
        ->orderBy('version')
        ->get();

    expect($sourceValues)->toHaveCount(2);
    expect($sourceValues->pluck('language_code')->unique()->values()->all())->toBe([$sourceLanguage]);
    expect($sourceValues->pluck('version')->all())->toBe([1, 2]);
});

test('upload stores structured code context arrays as formatted context text', function () {
    $team = Team::factory()->create();
    $user = User::factory()->asTeamOwner($team)->create();
    $project = Project::factory()->create(['team_id' => $team->id]);

    [$plainToken] = createCliTokenForUpload($user, $project, ['translations:write']);

    Bus::fake();

    $response = $this
        ->withHeader('Authorization', 'Bearer ' . $plainToken)
        ->postJson("/api/projects/{$project->public_id}/translation-keys", [
            'entries' => [
                [
                    'translationKey' => 'home.structured_context',
                    'sourceValue' => 'Welcome',
                    'sourceLanguage' => 'en',
                    'codeContext' => [
                        [
                            'filePath' => 'src/pages/Home.vue',
                            'lineNumber' => 12,
                            'snippet' => '<h1>{{ t("home.structured_context") }}</h1>',
                        ],
                        'src/components/Hero.vue:8',
                    ],
                ],
            ],
        ]);

    $response->assertOk();
    expect($response->json('data.accepted'))->toBe(1);

    $key = TranslationKey::where('project_id', $project->id)
        ->where('key', 'home.structured_context')
        ->first();

    expect($key)->not->toBeNull();
    expect($key->context)->toBe("src/pages/Home.vue:12\n<h1>{{ t(\"home.structured_context\") }}</h1>\n\nsrc/components/Hero.vue:8");
});

test('upload stores partial structured code context entries without placeholder garbage', function () {
    $team = Team::factory()->create();
    $user = User::factory()->asTeamOwner($team)->create();
    $project = Project::factory()->create(['team_id' => $team->id]);

    [$plainToken] = createCliTokenForUpload($user, $project, ['translations:write']);

    Bus::fake();

    $response = $this
        ->withHeader('Authorization', 'Bearer ' . $plainToken)
        ->postJson("/api/projects/{$project->public_id}/translation-keys", [
            'entries' => [
                [
                    'translationKey' => 'home.partial_context',
                    'sourceValue' => 'Welcome',
                    'sourceLanguage' => 'en',
                    'codeContext' => [
                        [
                            'filePath' => 'src/pages/Home.vue',
                        ],
                        [
                            'lineNumber' => 12,
                        ],
                        [
                            'snippet' => '<h1>{{ t("home.partial_context") }}</h1>',
                        ],
                    ],
                ],
            ],
        ]);

    $response->assertOk();
    expect($response->json('data.accepted'))->toBe(1);

    $key = TranslationKey::where('project_id', $project->id)
        ->where('key', 'home.partial_context')
        ->first();

    expect($key)->not->toBeNull();
    expect($key->context)->toBe("src/pages/Home.vue\n\nline 12\n\n<h1>{{ t(\"home.partial_context\") }}</h1>");
    expect($key->context)->not->toContain(':0');
});

// --- T012: Feature test for upload with existing keys (should skip) ---

test('upload skips keys that already exist for the project', function () {
    $team = Team::factory()->create();
    $user = User::factory()->asTeamOwner($team)->create();
    $project = Project::factory()->create(['team_id' => $team->id]);
    $sourceLanguage = app(LanguageTokenService::class)
        ->normalizeTokenOrLanguage('en');

    $existingKey = TranslationKey::factory()->create([
        'project_id' => $project->id,
        'key' => 'home.existing',
        'context' => 'src/pages/Home.vue:5',
    ]);
    $existingSourceValue = new TranslationValue();
    $existingSourceValue->translation_key_id = $existingKey->id;
    $existingSourceValue->language_code = 'en';
    $existingSourceValue->translation_value = 'Existing';
    $existingSourceValue->version = 1;
    $existingSourceValue->save();

    [$plainToken] = createCliTokenForUpload($user, $project, ['translations:write']);

    Bus::fake();

    $response = $this
        ->withHeader('Authorization', 'Bearer ' . $plainToken)
        ->postJson("/api/projects/{$project->public_id}/translation-keys", [
            'entries' => [
                [
                    'translationKey' => 'home.existing',
                    'sourceValue' => 'Existing',
                    'sourceLanguage' => 'en',
                    'codeContext' => 'src/pages/Home.vue:5',
                ],
                [
                    'translationKey' => 'home.new_key',
                    'sourceValue' => 'New Key',
                    'sourceLanguage' => 'en',
                    'codeContext' => 'src/pages/Home.vue:10',
                ],
            ],
        ]);

    $response->assertOk();
    expect($response->json('data.accepted'))->toBe(1);
    expect($response->json('data.skipped'))->toBe(1);
    expect($response->json('data.duplicates'))->toBe(0);

    expect(TranslationKey::where('project_id', $project->id)->count())->toBe(2);
    expect(TranslationValue::where('translation_key_id', $existingKey->id)->where('language_code', $sourceLanguage)->count())->toBe(1);
});

test('upload updates existing key context and source value when they changed', function () {
    $team = Team::factory()->create();
    $user = User::factory()->asTeamOwner($team)->create();
    $project = Project::factory()->create(['team_id' => $team->id]);
    $sourceLanguage = app(\App\Modules\Projects\Services\LanguageTokenService::class)
        ->normalizeTokenOrLanguage('en');

    app(\App\Modules\Projects\Services\ProjectSettingsService::class)->saveForProject(
        $project,
        new \App\Modules\Projects\Data\ProjectSettingsData(
            default_language: 'en',
            translated_languages: ['en', 'de'],
            target_language_rules: [],
            translation_rules: '',
            translation_context: '',
        ),
    );

    $existingKey = TranslationKey::factory()->create([
        'project_id' => $project->id,
        'key' => 'home.existing',
        'context' => 'src/pages/Home.vue:5',
    ]);
    $existingSourceValue = new TranslationValue();
    $existingSourceValue->translation_key_id = $existingKey->id;
    $existingSourceValue->language_code = 'en';
    $existingSourceValue->translation_value = 'Existing';
    $existingSourceValue->version = 1;
    $existingSourceValue->save();

    $existingTargetValue = new TranslationValue();
    $existingTargetValue->translation_key_id = $existingKey->id;
    $existingTargetValue->language_code = 'de';
    $existingTargetValue->translation_value = 'Bestehend';
    $existingTargetValue->is_ai_translation = true;
    $existingTargetValue->version = 1;
    $existingTargetValue->save();

    [$plainToken] = createCliTokenForUpload($user, $project, ['translations:write']);

    Bus::fake();

    $response = $this
        ->withHeader('Authorization', 'Bearer ' . $plainToken)
        ->postJson("/api/projects/{$project->public_id}/translation-keys", [
            'entries' => [
                [
                    'translationKey' => 'home.existing',
                    'sourceValue' => 'Existing Updated',
                    'sourceLanguage' => 'en',
                    'codeContext' => 'src/pages/Home.vue:9',
                ],
            ],
        ]);

    $response->assertOk();
    expect($response->json('data.accepted'))->toBe(1);
    expect($response->json('data.skipped'))->toBe(0);
    expect($response->json('data.duplicates'))->toBe(0);

    $existingKey->refresh();
    expect($existingKey->context)->toBe('src/pages/Home.vue:9');

    $latestSourceValue = TranslationValue::query()
        ->where('translation_key_id', $existingKey->id)
        ->where('language_code', $sourceLanguage)
        ->orderByDesc('version')
        ->first();

    expect($latestSourceValue)->not->toBeNull();
    expect($latestSourceValue?->translation_value)->toBe('Existing Updated');
    expect($latestSourceValue?->version)->toBe(2);

    Bus::assertBatched(function ($batch) {
        return $batch->jobs->count() > 0;
    });
});

// --- T013: Feature test for authorization failure ---

test('upload rejects request with token scoped to different project', function () {
    $team = Team::factory()->create();
    $user = User::factory()->asTeamOwner($team)->create();
    $project = Project::factory()->create(['team_id' => $team->id]);
    $otherProject = Project::factory()->create(['team_id' => $team->id]);

    [$plainToken] = createCliTokenForUpload($user, $otherProject, ['translations:write']);

    $response = $this
        ->withHeader('Authorization', 'Bearer ' . $plainToken)
        ->postJson("/api/projects/{$project->public_id}/translation-keys", [
            'entries' => [
                [
                    'translationKey' => 'test.key',
                    'sourceValue' => 'Test',
                    'sourceLanguage' => 'en',
                    'codeContext' => 'test.vue:1',
                ],
            ],
        ]);

    $response->assertForbidden();
});

test('upload rejects request with team scoped token for a different team project', function () {
    $teamA = Team::factory()->create();
    $teamB = Team::factory()->create();
    $user = User::factory()->asTeamOwner($teamA)->create();
    $projectA = Project::factory()->create(['team_id' => $teamA->id]);
    $projectB = Project::factory()->create(['team_id' => $teamB->id]);

    [$plainToken] = createCliTokenForUpload($user, $projectA, ['translations:write'], [
        'project_id' => null,
        'team_id' => $teamA->id,
    ]);

    $response = $this
        ->withHeader('Authorization', 'Bearer ' . $plainToken)
        ->postJson("/api/projects/{$projectB->public_id}/translation-keys", [
            'entries' => [
                [
                    'translationKey' => 'test.key',
                    'sourceValue' => 'Test',
                    'sourceLanguage' => 'en',
                    'codeContext' => 'test.vue:1',
                ],
            ],
        ]);

    $response->assertForbidden();
});

test('upload allows ownerless team scoped token within the same team', function () {
    $team = Team::factory()->create();
    $project = Project::factory()->create(['team_id' => $team->id]);

    $plainToken = Str::random(40);
    CliToken::factory()->create([
        'type' => CliToken::TYPE_API_TOKEN,
        'name' => 'Team Scoped CI Token',
        'scopes' => ['translations:write'],
        'token_hash' => hash('sha256', $plainToken),
        'secret_suffix' => (string) Str::upper(Str::substr($plainToken, -6)),
        'user_id' => null,
        'team_id' => $team->id,
        'project_id' => null,
        'expires_at' => null,
    ]);

    Bus::fake();

    $response = $this
        ->withHeader('Authorization', 'Bearer ' . $plainToken)
        ->postJson("/api/projects/{$project->public_id}/translation-keys", [
            'entries' => [
                [
                    'translationKey' => 'team.ownerless',
                    'sourceValue' => 'Ownerless Team Token',
                    'sourceLanguage' => 'en',
                    'codeContext' => 'test.vue:1',
                ],
            ],
        ]);

    $response->assertOk();
    expect($response->json('data.accepted'))->toBe(1);
});

test('upload rejects request without authentication', function () {
    $team = Team::factory()->create();
    $project = Project::factory()->create(['team_id' => $team->id]);

    $response = $this
        ->postJson("/api/projects/{$project->public_id}/translation-keys", [
            'entries' => [
                [
                    'translationKey' => 'test.key',
                    'sourceValue' => 'Test',
                    'sourceLanguage' => 'en',
                    'codeContext' => 'test.vue:1',
                ],
            ],
        ]);

    $response->assertUnauthorized();
});

// --- T018.1: Test BatchTranslateTranslationKeysJob dispatch ---

test('upload dispatches batch translation jobs for new keys', function () {
    $team = Team::factory()->create();
    $user = User::factory()->asTeamOwner($team)->create();
    $project = Project::factory()->create(['team_id' => $team->id]);

    // Set up project settings with languages using the service
    app(\App\Modules\Projects\Services\ProjectSettingsService::class)->saveForProject(
        $project,
        new \App\Modules\Projects\Data\ProjectSettingsData(
            default_language: 'en',
            translated_languages: ['en', 'de', 'fr'],
            target_language_rules: [],
            translation_rules: '',
            translation_context: '',
        ),
    );

    [$plainToken] = createCliTokenForUpload($user, $project, ['translations:write']);

    Bus::fake();

    $response = $this
        ->withHeader('Authorization', 'Bearer ' . $plainToken)
        ->postJson("/api/projects/{$project->public_id}/translation-keys", [
            'entries' => [
                [
                    'translationKey' => 'home.title',
                    'sourceValue' => 'Welcome Home',
                    'sourceLanguage' => 'en',
                    'codeContext' => 'src/Home.vue:1',
                ],
            ],
        ]);

    $response->assertOk();
    expect($response->json('data.accepted'))->toBe(1);

    Bus::assertBatched(function ($batch) {
        return $batch->jobs->count() > 0;
    });
});

test('upload reports incomplete project settings and still stores the uploaded key', function () {
    $team = Team::factory()->create();
    $user = User::factory()->asTeamOwner($team)->create();
    $project = Project::factory()->create(['team_id' => $team->id]);

    [$plainToken] = createCliTokenForUpload($user, $project, ['translations:write']);

    Bus::fake();
    Exceptions::fake();

    $response = $this
        ->withHeader('Authorization', 'Bearer ' . $plainToken)
        ->postJson("/api/projects/{$project->public_id}/translation-keys", [
            'entries' => [
                [
                    'translationKey' => 'home.misconfigured',
                    'sourceValue' => 'Welcome',
                    'sourceLanguage' => 'en',
                    'codeContext' => 'src/Home.vue:1',
                ],
            ],
        ]);

    $response->assertOk();
    expect($response->json('data.accepted'))->toBe(1);

    $this->assertDatabaseHas('translation_keys', [
        'project_id' => $project->id,
        'key' => 'home.misconfigured',
    ]);

    Bus::assertNothingBatched();

    Exceptions::assertReported(function (SkippedTranslationJobDispatchException $exception) use ($project): bool {
        return $exception->projectId() === $project->id
            && $exception->getPrevious() instanceof UnprocessableEntityHttpException
            && $exception->getPrevious()?->getMessage() === 'Project settings are incomplete.';
    });
});

// --- T019: Feature test for validation errors on missing fields ---

test('upload returns validation errors for missing required fields', function () {
    $team = Team::factory()->create();
    $user = User::factory()->asTeamOwner($team)->create();
    $project = Project::factory()->create(['team_id' => $team->id]);

    [$plainToken] = createCliTokenForUpload($user, $project, ['translations:write']);

    $response = $this
        ->withHeader('Authorization', 'Bearer ' . $plainToken)
        ->postJson("/api/projects/{$project->public_id}/translation-keys", [
            'entries' => [
                [
                    'translationKey' => 'test.key',
                    // missing sourceValue, sourceLanguage
                ],
            ],
        ]);

    $response->assertUnprocessable();
    $response->assertJsonValidationErrors([
        'entries.0.sourceValue',
        'entries.0.sourceLanguage',
    ]);
});

test('upload rejects mixed valid and malformed entries without partial storage', function () {
    $team = Team::factory()->create();
    $user = User::factory()->asTeamOwner($team)->create();
    $project = Project::factory()->create(['team_id' => $team->id]);

    [$plainToken] = createCliTokenForUpload($user, $project, ['translations:write']);

    $response = $this
        ->withHeader('Authorization', 'Bearer ' . $plainToken)
        ->postJson("/api/projects/{$project->public_id}/translation-keys", [
            'entries' => [
                [
                    'translationKey' => 'home.valid',
                    'sourceValue' => 'Welcome',
                    'sourceLanguage' => 'en',
                    'codeContext' => 'src/Home.vue:1',
                ],
                [
                    'translationKey' => 'home.invalid',
                ],
            ],
        ]);

    $response->assertUnprocessable();
    $response->assertJsonValidationErrors([
        'entries.1.sourceValue',
        'entries.1.sourceLanguage',
    ]);

    expect(TranslationKey::where('project_id', $project->id)->count())->toBe(0);
});

test('upload returns validation error when entries is empty', function () {
    $team = Team::factory()->create();
    $user = User::factory()->asTeamOwner($team)->create();
    $project = Project::factory()->create(['team_id' => $team->id]);

    [$plainToken] = createCliTokenForUpload($user, $project, ['translations:write']);

    $response = $this
        ->withHeader('Authorization', 'Bearer ' . $plainToken)
        ->postJson("/api/projects/{$project->public_id}/translation-keys", [
            'entries' => [],
        ]);

    $response->assertUnprocessable();
    $response->assertJsonValidationErrors(['entries']);
});

test('upload returns validation error when entries is missing', function () {
    $team = Team::factory()->create();
    $user = User::factory()->asTeamOwner($team)->create();
    $project = Project::factory()->create(['team_id' => $team->id]);

    [$plainToken] = createCliTokenForUpload($user, $project, ['translations:write']);

    $response = $this
        ->withHeader('Authorization', 'Bearer ' . $plainToken)
        ->postJson("/api/projects/{$project->public_id}/translation-keys", []);

    $response->assertUnprocessable();
    $response->assertJsonValidationErrors(['entries']);
});

test('upload returns validation error for malformed codeContext values', function () {
    $team = Team::factory()->create();
    $user = User::factory()->asTeamOwner($team)->create();
    $project = Project::factory()->create(['team_id' => $team->id]);

    [$plainToken] = createCliTokenForUpload($user, $project, ['translations:write']);

    $response = $this
        ->withHeader('Authorization', 'Bearer ' . $plainToken)
        ->postJson("/api/projects/{$project->public_id}/translation-keys", [
            'entries' => [
                [
                    'translationKey' => 'test.key',
                    'sourceValue' => 'Welcome',
                    'sourceLanguage' => 'en',
                    'codeContext' => 123,
                ],
            ],
        ]);

    $response->assertUnprocessable();
    $response->assertJsonValidationErrors(['entries.0.codeContext']);

    expect(TranslationKey::where('project_id', $project->id)->count())->toBe(0);
});

test('upload returns validation error for codeContext objects without supported values', function () {
    $team = Team::factory()->create();
    $user = User::factory()->asTeamOwner($team)->create();
    $project = Project::factory()->create(['team_id' => $team->id]);

    [$plainToken] = createCliTokenForUpload($user, $project, ['translations:write']);

    $response = $this
        ->withHeader('Authorization', 'Bearer ' . $plainToken)
        ->postJson("/api/projects/{$project->public_id}/translation-keys", [
            'entries' => [
                [
                    'translationKey' => 'test.key',
                    'sourceValue' => 'Welcome',
                    'sourceLanguage' => 'en',
                    'codeContext' => [
                        [
                            'foo' => 'bar',
                        ],
                    ],
                ],
            ],
        ]);

    $response->assertUnprocessable();
    $response->assertJsonValidationErrors(['entries.0.codeContext']);

    expect(TranslationKey::where('project_id', $project->id)->count())->toBe(0);
});

// --- T020: Feature test for validation errors on empty sourceValue ---

test('upload returns validation errors for blank source text and keys', function (string $blank) {
    $team = Team::factory()->create();
    $user = User::factory()->asTeamOwner($team)->create();
    $project = Project::factory()->create(['team_id' => $team->id]);

    [$plainToken] = createCliTokenForUpload($user, $project, ['translations:write']);

    $response = $this
        ->withHeader('Authorization', 'Bearer ' . $plainToken)
        ->postJson("/api/projects/{$project->public_id}/translation-keys", [
            'entries' => [
                [
                    'translationKey' => $blank,
                    'sourceValue' => $blank,
                    'sourceLanguage' => 'en',
                    'codeContext' => 'test.vue:1',
                ],
            ],
        ]);

    $response->assertUnprocessable();
    $response->assertJsonValidationErrors(['entries.0.sourceValue', 'entries.0.translationKey']);
})->with(['empty' => '', 'whitespace' => " \t ", 'nonbreaking space' => "\u{00A0}"]);

// --- T023: Feature test for non-existent project UUID ---

test('returns 404 for non-existent project UUID on index', function () {
    $team = Team::factory()->create();
    $user = User::factory()->asTeamOwner($team)->create();
    $project = Project::factory()->create(['team_id' => $team->id]);

    [$plainToken] = createCliTokenForUpload($user, $project);

    $fakeUuid = Str::uuid()->toString();

    $response = $this
        ->withHeader('Authorization', 'Bearer ' . $plainToken)
        ->getJson("/api/projects/{$fakeUuid}/translation-keys");

    $response->assertNotFound();
});

test('returns 404 for non-existent project UUID on store', function () {
    $team = Team::factory()->create();
    $user = User::factory()->asTeamOwner($team)->create();
    $project = Project::factory()->create(['team_id' => $team->id]);

    [$plainToken] = createCliTokenForUpload($user, $project, ['translations:write']);

    $fakeUuid = Str::uuid()->toString();

    $response = $this
        ->withHeader('Authorization', 'Bearer ' . $plainToken)
        ->postJson("/api/projects/{$fakeUuid}/translation-keys", [
            'entries' => [
                [
                    'translationKey' => 'home.missing',
                    'sourceValue' => 'Missing',
                    'sourceLanguage' => 'en',
                ],
            ],
        ]);

    $response->assertNotFound();
});

// --- T024: Feature test for duplicate keys in payload ---

test('upload deduplicates keys within a single payload', function () {
    $team = Team::factory()->create();
    $user = User::factory()->asTeamOwner($team)->create();
    $project = Project::factory()->create(['team_id' => $team->id]);

    [$plainToken] = createCliTokenForUpload($user, $project, ['translations:write']);

    Bus::fake();

    $response = $this
        ->withHeader('Authorization', 'Bearer ' . $plainToken)
        ->postJson("/api/projects/{$project->public_id}/translation-keys", [
            'entries' => [
                [
                    'translationKey' => 'home.title',
                    'sourceValue' => 'Welcome',
                    'sourceLanguage' => 'en',
                    'codeContext' => 'src/Home.vue:1',
                ],
                [
                    'translationKey' => 'home.title',
                    'sourceValue' => 'Welcome Again',
                    'sourceLanguage' => 'en',
                    'codeContext' => 'src/Home.vue:5',
                ],
            ],
        ]);

    $response->assertOk();
    expect($response->json('data.accepted'))->toBe(1);
    expect($response->json('data.skipped'))->toBe(0);
    expect($response->json('data.duplicates'))->toBe(1);

    expect(TranslationKey::where('project_id', $project->id)->where('key', 'home.title')->count())->toBe(1);
});

// --- T025: Feature test for translation_context field being ignored ---

test('upload ignores translation_context field in payload', function () {
    $team = Team::factory()->create();
    $user = User::factory()->asTeamOwner($team)->create();
    $project = Project::factory()->create(['team_id' => $team->id]);

    [$plainToken] = createCliTokenForUpload($user, $project, ['translations:write']);

    Bus::fake();

    $response = $this
        ->withHeader('Authorization', 'Bearer ' . $plainToken)
        ->postJson("/api/projects/{$project->public_id}/translation-keys", [
            'entries' => [
                [
                    'translationKey' => 'home.title',
                    'sourceValue' => 'Welcome',
                    'sourceLanguage' => 'en',
                    'codeContext' => 'src/Home.vue:1',
                    'translation_context' => 'This should be ignored',
                ],
            ],
        ]);

    $response->assertOk();
    expect($response->json('data.accepted'))->toBe(1);

    $key = TranslationKey::where('project_id', $project->id)->where('key', 'home.title')->first();
    expect($key)->not->toBeNull();
    expect($key->context)->not->toContain('This should be ignored');
});

test('upload returns validation error for invalid source language tokens without partial storage', function () {
    $team = Team::factory()->create();
    $user = User::factory()->asTeamOwner($team)->create();
    $project = Project::factory()->create(['team_id' => $team->id]);

    [$plainToken] = createCliTokenForUpload($user, $project, ['translations:write']);

    $response = $this
        ->withHeader('Authorization', 'Bearer ' . $plainToken)
        ->postJson("/api/projects/{$project->public_id}/translation-keys", [
            'entries' => [
                [
                    'translationKey' => 'home.invalid_language',
                    'sourceValue' => 'Welcome',
                    'sourceLanguage' => '{"l":"en","f":"loud"}',
                    'codeContext' => 'src/Home.vue:1',
                ],
            ],
        ]);

    $response->assertUnprocessable();
    $response->assertJsonValidationErrors(['entries.0.sourceLanguage']);

    expect(TranslationKey::query()->where('project_id', $project->id)->count())->toBe(0);
    expect(TranslationValue::query()->count())->toBe(0);
});

test('upload returns validation error when source language does not match project default language', function () {
    $team = Team::factory()->create();
    $user = User::factory()->asTeamOwner($team)->create();
    $project = Project::factory()->create(['team_id' => $team->id]);

    app(ProjectSettingsService::class)->saveForProject($project, new ProjectSettingsData(
        default_language: language_token('en'),
        translated_languages: [language_token('de')],
        target_language_rules: [],
        translation_rules: 'Follow the glossary.',
        translation_context: 'Product UI.',
    ));

    [$plainToken] = createCliTokenForUpload($user, $project, ['translations:write']);

    $response = $this
        ->withHeader('Authorization', 'Bearer ' . $plainToken)
        ->postJson("/api/projects/{$project->public_id}/translation-keys", [
            'entries' => [
                [
                    'translationKey' => 'home.non_default_source',
                    'sourceValue' => 'Willkommen',
                    'sourceLanguage' => 'de',
                    'codeContext' => 'src/Home.vue:1',
                ],
            ],
        ]);

    $response->assertUnprocessable();
    $response->assertJsonValidationErrors(['entries.0.sourceLanguage']);

    expect(TranslationKey::query()->where('project_id', $project->id)->count())->toBe(0);
    expect(TranslationValue::query()->count())->toBe(0);
});

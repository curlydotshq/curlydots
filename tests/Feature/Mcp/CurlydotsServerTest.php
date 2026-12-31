<?php

use App\Mcp\CurlydotsServer;
use App\Mcp\Resources\ProjectGuidelinesResource;
use App\Mcp\Tools\DeleteTranslationKeyTool;
use App\Mcp\Tools\GetProjectSettingsTool;
use App\Mcp\Tools\GetProjectStatusTool;
use App\Mcp\Tools\GetTranslationKeyTool;
use App\Mcp\Tools\ListProjectsTool;
use App\Mcp\Tools\ListTeamsTool;
use App\Mcp\Tools\SearchTranslationsTool;
use App\Mcp\Tools\TranslateTranslationKeyTool;
use App\Mcp\Tools\UpdateProjectSettingsTool;
use App\Mcp\Tools\UpdateTranslationValuesTool;
use App\Mcp\Tools\UpsertTranslationKeysTool;
use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use App\Modules\AiUsage\Enums\AiProcessingMode;
use App\Modules\Projects\Data\ProjectSettingsData;
use App\Modules\Projects\Services\ProjectSettingsService;
use App\Modules\Translations\Jobs\AutotranslateProjectJob;
use App\Modules\Translations\Jobs\BatchTranslateTranslationKeysJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\TransientToken;

uses(RefreshDatabase::class);

beforeEach(function () {
    Queue::fake();
    $this->user = User::factory()->create()->withAccessToken(new TransientToken);
    $this->team = Team::factory()->create();
    $this->team->users()->attach($this->user, ['role' => 'member']);
    $this->project = Project::factory()->for($this->team)->create();
    $this->id = ['project_id' => $this->project->public_id];
    $this->slugs = ['team_slug' => $this->team->slug, 'project_slug' => $this->project->slug];
    $this->settings = new ProjectSettingsData('en', ['de'], ['de' => 'Formal'], 'Be clear', 'An editor', 'json', 'preserve');
    app(ProjectSettingsService::class)->saveForProject($this->project, $this->settings);
});

test('streamable HTTP requires authentication and exposes only the project tools', function () {
    $request = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'];
    $this->postJson('/mcp', $request)->assertUnauthorized();
    $token = $this->user->createToken('test')->plainTextToken;
    $result = $this->withToken($token)->postJson('/mcp', $request)->assertOk()->json('result.tools');
    expect(array_column($result, 'name'))->toEqualCanonicalizing([
        'list_teams', 'list_projects', 'get_project_status', 'search_translations', 'get_translation_key',
        'upsert_translation_keys', 'update_translation_values', 'translate_translation_key', 'delete_translation_key',
        'get_project_settings', 'update_project_settings',
        'list_translation_questions', 'answer_translation_question',
    ]);
});

test('lists memberships and scopes projects to the selected team', function () {
    $other = Project::factory()->create();
    $server = CurlydotsServer::actingAs($this->user);
    $server->tool(ListTeamsTool::class)->assertOk()->assertStructuredContentPath('teams.0.role', 'member')->assertStructuredContentCount(1, 'teams');
    $server->tool(ListProjectsTool::class, ['team_slug' => $this->team->slug])->assertOk()
        ->assertStructuredContentPath('projects.0.project_id', $this->project->public_id)
        ->assertStructuredContentPath('projects.0.translated_languages.0', language_token('de'));
    $server->tool(ListProjectsTool::class, ['team_slug' => $other->team->slug])->assertStructuredContentCount(0, 'projects');
    $server->tool(ListProjectsTool::class)->assertStructuredContentCount(1, 'projects');
});

test('reads project guidelines and patches settings without losing existing rules or the transformer', function () {
    $server = CurlydotsServer::actingAs($this->user);
    $server->resource(ProjectGuidelinesResource::class, ['projectId' => $this->project->public_id])
        ->assertOk()->assertSee(['Formal', 'Be clear', 'An editor'])->assertDontSee('preserve');
    $server->tool(GetProjectSettingsTool::class, $this->slugs)->assertOk()->assertStructuredContentPath('cdn_output_format', 'json');
    $server->tool(UpdateProjectSettingsTool::class, $this->id + [
        'translated_languages' => ['de', 'fr'], 'target_language_rules' => ['fr' => 'Friendly'], 'cdn_output_format' => 'yaml',
    ])->assertOk()->assertStructuredContentPath('cdn_output_format', 'yaml')->assertSee(['Formal', 'Friendly', 'An editor']);
    expect(app(ProjectSettingsService::class)->getForProject($this->project)->cdn_output_transformer)->toBe('preserve');
    $server->tool(UpdateProjectSettingsTool::class, $this->id + ['translation_rules' => 'Short'])->assertOk();
    Queue::assertPushed(AutotranslateProjectJob::class, 1);
    Queue::assertPushed(AutotranslateProjectJob::class, fn ($job) => $job->projectId === $this->project->id
        && $job->includeRecentKeys && $job->onlyLanguages === [language_token('fr')]);
});

test('upserts source values and searches only current versions with pagination and missing filters', function () {
    $server = CurlydotsServer::actingAs($this->user);
    $server->tool(UpsertTranslationKeysTool::class, $this->id + ['keys' => [
        ['key' => 'a', 'value' => 'First', 'context' => 'Button'],
        ['key' => 'b', 'value' => 'Second'],
    ]])->assertOk()->assertStructuredContentPath('keys.0.version', 1);
    $server->tool(UpsertTranslationKeysTool::class, $this->slugs + ['keys' => [['key' => 'a', 'value' => 'Changed']], 'translate' => false])
        ->assertOk()->assertStructuredContentPath('keys.0.version', 2);
    Queue::assertPushed(AutotranslateProjectJob::class, 1);
    Queue::assertPushed(AutotranslateProjectJob::class, fn ($job) => $job->projectId === $this->project->id && $job->includeRecentKeys);
    $server->tool(SearchTranslationsTool::class, $this->id + ['query' => 'First'])->assertOk()->assertStructuredContentPath('meta.total', 0);
    $server->tool(SearchTranslationsTool::class, $this->id + ['query' => 'Changed', 'language' => 'en'])->assertOk()
        ->assertStructuredContentPath('data.0.context', 'Button');
    $server->tool(SearchTranslationsTool::class, $this->id + ['per_page' => 1, 'page' => 2, 'missing_only' => true, 'language' => 'de'])
        ->assertOk()->assertStructuredContentPath('data.0.key', 'b')->assertStructuredContentPath('meta.total', 2);
    $server->tool(GetTranslationKeyTool::class, $this->id + ['key' => 'a'])->assertOk()
        ->assertStructuredContentPath('translations.0.value_history.0.value', 'First');
});

test('manual translations honor optimistic versions and update dashboard coverage', function () {
    $server = CurlydotsServer::actingAs($this->user);
    $server->tool(UpsertTranslationKeysTool::class, $this->id + ['keys' => [['key' => 'hello', 'value' => 'Hello']]])->assertOk();
    $key = $this->project->translationKeys()->sole();
    $server->tool(GetProjectStatusTool::class, $this->id)->assertOk()->assertStructuredContentPath('languages.0.missing_keys', 1)
        ->assertStructuredContentPath('is_translating', false)->assertStructuredContentPath('needs_setup_issues', []);
    $input = $this->id + ['key_id' => $key->public_id, 'translations' => [['language_code' => 'de', 'value' => 'Hallo', 'expected_version' => 0]]];
    $server->tool(UpdateTranslationValuesTool::class, $input)->assertOk()->assertStructuredContentPath('translations.1.latest_version', 1);
    $input['translations'][0]['value'] = 'Stale';
    $server->tool(UpdateTranslationValuesTool::class, $input)->assertHasErrors(['version conflict']);
    $server->tool(GetTranslationKeyTool::class, $this->id + ['key_id' => $key->public_id])->assertOk()->assertStructuredContentPath('translations.1.value', 'Hallo');
    $server->tool(GetProjectStatusTool::class, $this->id)->assertOk()->assertStructuredContentPath('coverage_percent', 100);
    $server->tool(SearchTranslationsTool::class, $this->id + ['missing_only' => true])->assertStructuredContentPath('meta.total', 0);
});

test('denies access to other teams by ID and slugs and prevents cross-project key access', function () {
    $foreign = Project::factory()->create();
    app(ProjectSettingsService::class)->saveForProject($foreign, $this->settings);
    $key = $foreign->translationKeys()->create(['key' => 'secret']);
    $server = CurlydotsServer::actingAs($this->user);
    foreach ([['project_id' => $foreign->public_id], ['team_slug' => $foreign->team->slug, 'project_slug' => $foreign->slug]] as $selector) {
        $server->tool(GetProjectSettingsTool::class, $selector)->assertHasErrors(['not found']);
        $server->tool(UpdateProjectSettingsTool::class, $selector + ['translation_rules' => 'Wrong'])->assertHasErrors(['not found']);
        $server->tool(UpsertTranslationKeysTool::class, $selector + ['keys' => [['key' => 'x', 'value' => 'test']]])->assertHasErrors(['not found']);
    }
    $server->resource(ProjectGuidelinesResource::class, ['projectId' => $foreign->public_id])->assertHasErrors();
    $server->tool(GetTranslationKeyTool::class, $this->id + ['key_id' => $key->public_id])->assertHasErrors();
    $server->tool(UpdateTranslationValuesTool::class, $this->id + ['key_id' => $key->public_id, 'translations' => [
        ['language_code' => 'de', 'value' => 'Wrong', 'expected_version' => 0],
    ]])->assertHasErrors(['not found']);
    expect($key->translationValues()->count())->toBe(0);
    expect(app(ProjectSettingsService::class)->getForProject($foreign)->translation_rules)->toBe('Be clear');
    Queue::assertNothingPushed();
});

test('rejects invalid arguments', function (string $tool, array $args) {
    CurlydotsServer::actingAs($this->user)->tool($tool, $this->id + $args)->assertHasErrors();
    Queue::assertNothingPushed();
})->with([
    [GetProjectSettingsTool::class, ['team_slug' => 'mixed']],
    [GetTranslationKeyTool::class, []],
    [UpdateProjectSettingsTool::class, ['translated_languages' => ['en']]],
    [UpdateProjectSettingsTool::class, ['translated_languages' => ['de', 'DE']]],
    [UpdateProjectSettingsTool::class, ['target_language_rules' => ['it' => 'Unknown']]],
    [UpdateProjectSettingsTool::class, ['cdn_output_format' => 'xml']],
    [UpsertTranslationKeysTool::class, ['keys' => [['key' => 'missing-value']]]],
    [SearchTranslationsTool::class, ['per_page' => 101]],
    [SearchTranslationsTool::class, ['language' => 'it']],
]);

test('CLI imports use the same source versions as MCP and isolate teams', function () {
    $url = "/api/projects/{$this->project->public_id}/translation-keys";
    $payload = ['entries' => [['translationKey' => 'welcome', 'sourceValue' => 'Welcome', 'sourceLanguage' => 'en', 'codeContext' => []]],
        'current_batch' => 1, 'total_batch' => 1];
    $this->actingAs(User::factory()->create(), 'sanctum')->postJson($url, $payload)->assertNotFound();
    $this->actingAs($this->user, 'sanctum')->postJson($url, $payload)->assertOk();
    $this->getJson($url)->assertJsonPath('data.keys', ['welcome']);
    CurlydotsServer::actingAs($this->user)->tool(UpsertTranslationKeysTool::class, $this->id + [
        'keys' => [['key' => 'welcome', 'value' => 'Welcome']], 'translate' => false,
    ])->assertOk()->assertStructuredContentPath('keys.0.version', 1);
});

test('a bearer-token client can initialize and call a project tool over HTTP', function () {
    $this->withToken($this->user->createToken('client')->plainTextToken);
    $this->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize',
        'params' => ['protocolVersion' => '2025-11-25', 'capabilities' => [], 'clientInfo' => ['name' => 'test', 'version' => '1']],
    ])->assertOk()->assertJsonPath('result.serverInfo.name', 'CurlyDots');
    $this->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call',
        'params' => ['name' => 'get_project_settings', 'arguments' => $this->id],
    ])->assertOk()->assertJsonPath('result.structuredContent.translation_rules', 'Be clear');
});

test('rejects duplicate or unknown languages and rolls back a batch on a stale value', function () {
    $server = CurlydotsServer::actingAs($this->user);
    $server->tool(UpsertTranslationKeysTool::class, $this->id + ['keys' => [['key' => 'welcome', 'value' => 'Welcome']], 'translate' => false])->assertOk();
    Queue::fake();
    $input = $this->id + ['key' => 'welcome'];
    $german = ['language_code' => 'de', 'value' => 'Willkommen', 'expected_version' => 0];
    foreach (['DE', 'it', 'en'] as $language) {
        $server->tool(UpdateTranslationValuesTool::class, $input + ['translations' => [
            $german, ['language_code' => $language, 'value' => 'Wrong', 'expected_version' => 0],
        ]])->assertHasErrors();
    }
    $server->tool(SearchTranslationsTool::class, $this->id + ['query' => 'Welcome', 'language' => 'de', 'missing_only' => true])
        ->assertOk()->assertStructuredContentPath('meta.total', 1);
    expect($this->project->translationKeys()->sole()->translationValues()->count())->toBe(1);
    Queue::assertNothingPushed();
});

test('full settings configure a new project and can later remove a target and its rule', function () {
    $project = Project::factory()->for($this->team)->create();
    $server = CurlydotsServer::actingAs($this->user);
    $selector = ['project_id' => $project->public_id];
    $server->tool(UpdateProjectSettingsTool::class, $selector + [
        'default_language' => 'en', 'translated_languages' => ['fr', 'de'], 'translation_rules' => 'Simple',
        'translation_context' => 'Shop', 'target_language_rules' => ['de' => 'Formal'], 'cdn_output_format' => 'json',
    ])->assertOk()->assertSee('Formal');
    $server->tool(UpdateProjectSettingsTool::class, $selector + ['translated_languages' => ['fr']])->assertOk()->assertDontSee('Formal');
    Queue::assertPushed(AutotranslateProjectJob::class, 1);
});

test('read-only bearer tokens can read projects but cannot change settings or translations', function () {
    $this->withToken($this->user->createToken('reader', ['mcp:read'])->plainTextToken);
    $call = fn (string $name, array $arguments) => $this->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => compact('name', 'arguments'),
    ])->assertOk();

    $call('list_projects', ['team_slug' => $this->team->slug])->assertJsonPath('result.structuredContent.projects.0.project_id', $this->project->public_id);
    $call('get_project_settings', $this->id)->assertJsonPath('result.structuredContent.translation_rules', 'Be clear');
    foreach ([
        'update_project_settings' => ['translation_rules' => 'Changed'],
        'upsert_translation_keys' => ['keys' => [['key' => 'hello', 'value' => 'Hello']]],
        'update_translation_values' => ['key' => 'hello'],
        'translate_translation_key' => ['key' => 'hello'],
        'delete_translation_key' => ['key' => 'hello'],
    ] as $name => $arguments) {
        $call($name, $this->id + $arguments)->assertJsonPath('result.isError', true)
            ->assertJsonPath('result.content.0.text', 'This token requires mcp:write.');
    }
    expect($this->project->translationKeys()->exists())->toBeFalse();
    expect(app(ProjectSettingsService::class)->getForProject($this->project)->translation_rules)->toBe('Be clear');
    Queue::assertNothingPushed();
});

test('empty CLI code context preserves stored context and leaves new context null', function () {
    $this->project->translationKeys()->create(['key' => 'old', 'context' => 'Button']);
    $entry = ['sourceValue' => 'Hello', 'sourceLanguage' => 'en', 'codeContext' => []];
    $this->actingAs($this->user, 'sanctum')->postJson("/api/projects/{$this->project->public_id}/translation-keys", [
        'entries' => [['translationKey' => 'old'] + $entry, ['translationKey' => 'new'] + $entry],
    ])->assertOk();
    expect($this->project->translationKeys()->orderBy('key')->pluck('context', 'key')->all())
        ->toBe(['new' => null, 'old' => 'Button']);
});

test('CLI language normalization errors are validation errors', function () {
    $this->actingAs($this->user, 'sanctum')->postJson("/api/projects/{$this->project->public_id}/translation-keys", [
        'entries' => [['translationKey' => 'hello', 'sourceValue' => 'Hello', 'sourceLanguage' => '{"l":""}']],
    ])->assertUnprocessable()->assertJsonValidationErrors('entries.0.sourceLanguage');
});

test('only an equivalent default language can be supplied once keys exist', function () {
    $this->project->translationKeys()->create(['key' => 'hello']);
    $server = CurlydotsServer::actingAs($this->user);
    $server->tool(UpdateProjectSettingsTool::class, $this->id + ['default_language' => 'EN'])->assertOk();
    $server->tool(UpdateProjectSettingsTool::class, $this->id + ['default_language' => 'fr'])->assertHasErrors(['Cannot change']);
    expect(app(ProjectSettingsService::class)->getForProject($this->project)->default_language)->toBe(language_token('en'));
});

test('invalid stored languages leave projects discoverable but guidelines unavailable', function () {
    $this->project->settings()->where('setting_key', 'default_language')->update(['setting_value' => '{"l":""}']);
    $server = CurlydotsServer::actingAs($this->user);
    $server->tool(ListProjectsTool::class)->assertOk()->assertStructuredContentPath('projects.0.default_language', null);
    $server->resource(ProjectGuidelinesResource::class, ['projectId' => $this->project->public_id])->assertHasErrors();
});

test('write-only tokens cannot read lists, project settings or resources', function () {
    $this->user->withAccessToken($this->user->createToken('writer', ['mcp:write'])->accessToken);
    $server = CurlydotsServer::actingAs($this->user);
    $server->tool(ListTeamsTool::class)->assertHasErrors(['mcp:read']);
    $server->tool(ListProjectsTool::class)->assertHasErrors(['mcp:read']);
    $server->tool(GetProjectSettingsTool::class, $this->id)->assertHasErrors(['mcp:read']);
    $server->resource(ProjectGuidelinesResource::class, ['projectId' => $this->project->public_id])->assertHasErrors();
    $server->tool(UpdateProjectSettingsTool::class, $this->id + ['translation_rules' => 'Updated'])->assertOk();
});

test('MCP can translate and delete individual translation keys', function () {
    Bus::fake([BatchTranslateTranslationKeysJob::class]);
    config(['ai_translation.database_locks' => true]);
    $server = CurlydotsServer::actingAs($this->user);

    $server->tool(UpsertTranslationKeysTool::class, $this->id + [
        'keys' => [['key' => 'btn.submit', 'value' => 'Submit']],
        'translate' => false,
    ])->assertOk();

    $key = $this->project->translationKeys()->sole();

    $server->tool(TranslateTranslationKeyTool::class, $this->id + [
        'key' => 'btn.submit',
        'languages' => ['de'],
    ])
        ->assertOk()
        ->assertStructuredContentPath('key', 'btn.submit')
        ->assertStructuredContentPath('queued_translations', 1)
        ->assertStructuredContentPath('queued_keys', 1);

    Bus::assertDispatched(BatchTranslateTranslationKeysJob::class, fn (BatchTranslateTranslationKeysJob $job) => $job->processingMode === AiProcessingMode::Batch
        && $job->targetLanguage === language_token('de')
        && $job->translationKeyIds === [$key->id]);

    $server->tool(DeleteTranslationKeyTool::class, $this->id + [
        'key_id' => $key->public_id,
    ])
        ->assertOk()
        ->assertStructuredContentPath('id', $key->public_id)
        ->assertStructuredContentPath('key', 'btn.submit')
        ->assertStructuredContentPath('deleted', true);

    expect($this->project->translationKeys()->exists())->toBeFalse();
});

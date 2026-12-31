<?php

use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use App\Modules\Projects\Data\ProjectSettingsData;
use App\Modules\Projects\Services\ProjectSettingsService;
use App\Modules\Translations\Jobs\AutotranslateProjectJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

beforeEach(function () {
    Queue::fake();
    $this->user = User::factory()->create();
    $this->team = Team::factory()->create();
    $this->team->users()->attach($this->user, ['role' => 'member']);
    $this->project = Project::factory()->for($this->team)->create();
    $this->selector = ['project_id' => $this->project->public_id];
    $this->uri = "curlydots://projects/{$this->project->public_id}/guidelines";
    app(ProjectSettingsService::class)->saveForProject($this->project,
        new ProjectSettingsData('en', ['de'], ['de' => 'Formal'], 'Be clear', 'Editor', 'json', 'preserve'));
    $this->withToken($this->user->createToken('client')->plainTextToken);
});

function mcpHttp(string $method, array $params = []): TestResponse
{
    static $id = 0;
    // Each HTTP request must authenticate its own bearer token.
    Auth::forgetGuards();
    $request = ['jsonrpc' => '2.0', 'id' => ++$id, 'method' => $method, 'params' => (object) $params];

    return test()->postJson('/mcp', $request, ['Accept' => 'application/json, text/event-stream'])
        ->assertHeader('Content-Type', 'application/json')
        ->assertJsonPath('jsonrpc', '2.0')->assertJsonPath('id', $id);
}

function mcpCall(string $name, array $arguments = []): TestResponse
{
    return mcpHttp('tools/call', ['name' => $name, 'arguments' => (object) $arguments])
        ->assertOk()->assertJsonMissingPath('error');
}

function mcpContent(string $name, array $arguments = []): array
{
    return mcpCall($name, $arguments)->assertJsonPath('result.isError', false)
        ->json('result.structuredContent');
}

function mcpRejection(string $name, array $arguments): string
{
    return mcpCall($name, $arguments)->assertJsonPath('result.isError', true)
        ->assertJsonPath('result.content.0.type', 'text')->assertJsonMissingPath('result.structuredContent')
        ->json('result.content.0.text');
}

test('negotiates streamable HTTP and advertises the complete project tool and resource catalog', function () {
    $request = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => [
        'protocolVersion' => '2025-11-25', 'capabilities' => (object) [],
        'clientInfo' => ['name' => 'e2e', 'version' => '1'],
    ]];
    $this->withoutToken()->post('/mcp')->assertUnauthorized()->assertHeaderMissing('Location');
    $this->postJson('/mcp', $request)->assertUnauthorized();
    $this->withToken($this->user->createToken('handshake')->plainTextToken);
    $response = mcpHttp('initialize', $request['params'])->assertOk()
        ->assertJsonPath('result.serverInfo.name', 'CurlyDots')
        ->assertJsonPath('result.protocolVersion', '2025-11-25')
        ->assertJsonStructure(['result' => ['capabilities' => ['tools', 'resources']]]);
    if ($session = $response->headers->get('MCP-Session-Id')) {
        $this->withHeader('MCP-Session-Id', $session);
    }
    $this->withHeader('MCP-Protocol-Version', '2025-11-25')
        ->postJson('/mcp', ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'])
        ->assertAccepted()->assertContent('');

    $tools = mcpHttp('tools/list')->assertOk()->assertJsonCount(13, 'result.tools')->json('result.tools');
    $catalog = array_column($tools, null, 'name');
    $hints = [
        'list_teams' => 'readOnlyHint', 'list_projects' => 'readOnlyHint',
        'get_project_status' => 'readOnlyHint', 'search_translations' => 'readOnlyHint',
        'get_translation_key' => 'readOnlyHint', 'get_project_settings' => 'readOnlyHint',
        'upsert_translation_keys' => 'idempotentHint', 'update_translation_values' => 'idempotentHint',
        'translate_translation_key' => 'openWorldHint', 'delete_translation_key' => 'destructiveHint',
        'update_project_settings' => 'destructiveHint',
        'list_translation_questions' => 'readOnlyHint', 'answer_translation_question' => 'destructiveHint',
    ];
    expect(array_keys($catalog))->toEqualCanonicalizing(array_keys($hints));
    foreach ($hints as $name => $hint) {
        expect($catalog[$name]['annotations'][$hint])->toBeTrue()
            ->and($catalog[$name]['inputSchema']['type'])->toBe('object')
            ->and($catalog[$name]['inputSchema']['properties'])->toBeArray();
    }
    expect($catalog['upsert_translation_keys']['inputSchema']['properties']['keys']['items']['required'])
        ->toEqualCanonicalizing(['key', 'value']);
    mcpHttp('resources/templates/list')->assertOk()->assertJsonCount(1, 'result.resourceTemplates')
        ->assertJsonPath('result.resourceTemplates.0.uriTemplate', 'curlydots://projects/{projectId}/guidelines');
    $text = mcpHttp('resources/read', ['uri' => $this->uri])->assertOk()
        ->assertJsonPath('result.contents.0.uri', $this->uri)->json('result.contents.0.text');
    expect(json_decode($text, true, flags: JSON_THROW_ON_ERROR))
        ->toMatchArray(['translation_rules' => 'Be clear', 'target_language_rules' => [language_token('de') => 'Formal']])
        ->not->toHaveKey('cdn_output_transformer');
});

test('read-only bearer tokens can use every read but cannot write', function () {
    $key = ['key' => 'welcome', 'value' => 'Welcome'];
    mcpContent('upsert_translation_keys', $this->selector + ['keys' => [$key], 'translate' => false]);
    Queue::fake();
    $this->withToken($this->user->createToken('reader', ['mcp:read'])->plainTextToken);
    expect(mcpContent('list_teams')['teams'])->toHaveCount(1)
        ->and(mcpContent('list_projects')['projects'])->toHaveCount(1)
        ->and(mcpContent('get_project_status', $this->selector)['total_keys'])->toBe(1)
        ->and(mcpContent('search_translations', $this->selector)['meta']['total'])->toBe(1)
        ->and(mcpContent('get_translation_key', $this->selector + ['key' => 'welcome'])['key'])->toBe('welcome')
        ->and(mcpContent('get_project_settings', $this->selector)['translation_rules'])->toBe('Be clear');
    mcpHttp('resources/read', ['uri' => $this->uri])->assertOk();
    foreach ([
        'upsert_translation_keys' => ['keys' => [['key' => 'new', 'value' => 'New']]],
        'update_translation_values' => ['key' => 'welcome', 'translations' => [
            ['language_code' => 'de', 'value' => 'Hallo', 'expected_version' => 0],
        ]],
        'translate_translation_key' => ['key' => 'welcome'],
        'delete_translation_key' => ['key' => 'welcome'],
        'update_project_settings' => ['translation_rules' => 'Changed'],
        'answer_translation_question' => ['question_id' => fake()->uuid(), 'answer' => 'Battery'],
    ] as $tool => $arguments) {
        expect(mcpRejection($tool, $this->selector + $arguments))->toContain('mcp:write');
    }
    Queue::assertNothingPushed();
});

test('discovers a project, publishes sources and tracks manual versions, history and coverage', function () {
    $team = mcpContent('list_teams')['teams'][0];
    $projects = mcpContent('list_projects', ['team_slug' => $team['slug']])['projects'];
    expect($projects)->toBe(mcpContent('list_projects')['projects'])->toHaveCount(1);
    $selector = ['project_id' => $projects[0]['project_id']];
    $slugs = ['team_slug' => $team['slug'], 'project_slug' => $projects[0]['slug']];
    $first = mcpContent('upsert_translation_keys', $selector + [
        'keys' => [['key' => 'a', 'value' => 'First']], 'translate' => false,
    ])['keys'][0];
    expect($first['version'])->toBe(1);
    Queue::assertNotPushed(AutotranslateProjectJob::class);
    mcpContent('upsert_translation_keys', $slugs + [
        'keys' => [['key' => 'b', 'value' => 'Second']], 'translate' => true,
    ]);
    Queue::assertPushed(AutotranslateProjectJob::class, 1);
    Queue::assertPushed(AutotranslateProjectJob::class, fn ($job) => $job->projectId === $this->project->id && $job->includeRecentKeys);
    $missing = $selector + ['language' => 'de', 'missing_only' => true];
    $page = mcpContent('search_translations', $missing + ['per_page' => 1, 'page' => 2]);
    expect($page['meta']['total'])->toBe(2)->and($page['data'][0]['key'])->toBe('b');
    $match = mcpContent('search_translations', $missing + ['query' => 'First']);
    expect($match['meta']['total'])->toBe(1)->and($match['data'][0]['id'])->toBe($first['id']);
    $key = $selector + ['key_id' => $first['id']];
    expect(mcpContent('get_translation_key', $key)['translations'][0]['value'])->toBe('First')
        ->and(mcpContent('get_project_status', $slugs))->toMatchArray(['coverage_percent' => 0, 'missing_translations' => 2]);

    foreach (['Hallo', 'Guten Tag'] as $version => $value) {
        $updated = mcpContent('update_translation_values', $key + ['translations' => [
            ['language_code' => 'de', 'value' => $value, 'expected_version' => $version],
        ]]);
        expect($updated['translations'][1]['latest_version'])->toBe($version + 1);
    }
    $target = mcpContent('get_translation_key', $selector + ['key' => 'a'])['translations'][1];
    expect($target)->toMatchArray(['value' => 'Guten Tag', 'latest_version' => 2])
        ->and($target['value_history'][0]['value'])->toBe('Hallo')
        ->and(mcpContent('search_translations', $missing)['meta']['total'])->toBe(1)
        ->and(mcpContent('search_translations', $selector + ['language' => 'de', 'query' => 'Hallo'])['meta']['total'])->toBe(0)
        ->and(mcpContent('get_project_status', $selector))->toMatchArray(['coverage_percent' => 50, 'missing_translations' => 1]);
});

test('settings changes translate only new languages and CLI pushes preserve MCP context', function () {
    $settings = mcpContent('get_project_settings', $this->selector);
    expect($settings['translated_languages'])->toBe([language_token('de')]);
    $updated = mcpContent('update_project_settings', $this->selector + [
        'translated_languages' => [...$settings['translated_languages'], 'fr'],
    ]);
    expect($updated['translated_languages'])->toEqualCanonicalizing([language_token('de'), language_token('fr')])
        ->and($updated['target_language_rules'])->toBe($settings['target_language_rules'])
        ->and(app(ProjectSettingsService::class)->getForProject($this->project)->cdn_output_transformer)->toBe('preserve');
    Queue::assertPushed(AutotranslateProjectJob::class, 1);
    Queue::assertPushed(AutotranslateProjectJob::class, fn ($job) => $job->projectId === $this->project->id
        && $job->includeRecentKeys && $job->onlyLanguages === [language_token('fr')]);

    mcpContent('upsert_translation_keys', $this->selector + [
        'keys' => [['key' => 'save', 'value' => 'Save', 'context' => 'Editor button']], 'translate' => false,
    ]);
    expect(mcpRejection('update_project_settings', $this->selector + ['default_language' => 'it']))
        ->toContain('Cannot change the default language');
    expect(mcpContent('get_project_settings', $this->selector))->toBe($updated);

    $this->postJson("/api/projects/{$this->project->public_id}/translation-keys", [
        'entries' => [
            ['translationKey' => 'open', 'sourceValue' => 'Open', 'sourceLanguage' => 'en', 'codeContext' => []],
            ['translationKey' => 'save', 'sourceValue' => 'Save now', 'sourceLanguage' => 'en', 'codeContext' => []],
        ],
        'current_batch' => 1, 'total_batch' => 1,
    ])->assertOk();
    $new = mcpContent('get_translation_key', $this->selector + ['key' => 'open']);
    $existing = mcpContent('get_translation_key', $this->selector + ['key' => 'save']);
    expect($new['translations'][0])->toMatchArray(['value' => 'Open', 'latest_version' => 1])
        ->and($existing['context'])->toBe('Editor button')
        ->and($existing['translations'][0])->toMatchArray(['value' => 'Save now', 'latest_version' => 2]);
});

test('other teams remain inaccessible by UUID, slug pair and guidelines URI', function () {
    $other = Project::factory()->create();
    $service = app(ProjectSettingsService::class);
    $service->saveForProject($other, new ProjectSettingsData('en', ['de'], [], 'Private rules', 'Private context', 'json'));
    $key = $other->translationKeys()->create(['key' => 'private']);
    expect(mcpContent('list_projects', ['team_slug' => $other->team->slug])['projects'])->toBe([]);
    foreach ([
        ['project_id' => $other->public_id],
        ['team_slug' => $other->team->slug, 'project_slug' => $other->slug],
    ] as $selector) {
        foreach ([
            'get_project_settings' => [], 'get_project_status' => [], 'search_translations' => [],
            'get_translation_key' => ['key_id' => $key->public_id],
            'upsert_translation_keys' => ['keys' => [['key' => 'new', 'value' => 'New']]],
            'update_translation_values' => ['key_id' => $key->public_id, 'translations' => [
                ['language_code' => 'de', 'value' => 'Neu', 'expected_version' => 0],
            ]],
            'update_project_settings' => ['translation_rules' => 'Changed'],
            'list_translation_questions' => [],
            'answer_translation_question' => ['question_id' => fake()->uuid(), 'answer' => 'Battery'],
        ] as $tool => $arguments) {
            expect(mcpRejection($tool, $selector + $arguments))->toBe('Project, translation key or question not found.');
        }
    }
    mcpHttp('resources/read', ['uri' => "curlydots://projects/{$other->public_id}/guidelines"])
        ->assertBadRequest()->assertJsonPath('error.code', -32602)
        ->assertJsonPath('error.message', 'Project guidelines unavailable.')->assertJsonMissingPath('result');
    expect($other->translationKeys()->count())->toBe(1)
        ->and($key->translationValues()->count())->toBe(0)
        ->and($service->getForProject($other)->translation_rules)->toBe('Private rules');
    Queue::assertNothingPushed();
});

test('reports invalid tool input as an MCP error without side effects', function (string $tool, array $arguments) {
    expect(mcpRejection($tool, $this->selector + $arguments))->not->toBeEmpty();
    expect($this->project->translationKeys()->count())->toBe(0);
    Queue::assertNothingPushed();
})->with([
    'malformed token' => ['search_translations', ['language' => '{"l":']],
    'unconfigured language' => ['search_translations', ['language' => 'it']],
    'oversized query' => ['search_translations', ['query' => str_repeat('x', 201)]],
    'oversized page' => ['search_translations', ['per_page' => 101]],
    'empty batch' => ['upsert_translation_keys', ['keys' => []]],
    'empty source' => ['upsert_translation_keys', ['keys' => [['key' => 'a', 'value' => '']]]],
    'oversized source' => ['upsert_translation_keys', ['keys' => [['key' => 'a', 'value' => str_repeat('x', 10001)]]]],
    'oversized batch' => ['upsert_translation_keys', ['keys' => array_map(fn ($i) => ['key' => "key.$i", 'value' => 'Text'], range(1, 101))]],
    'empty patch' => ['update_project_settings', []],
    'missing key' => ['get_translation_key', ['key' => 'unknown']],
    'missing key on write' => ['update_translation_values', ['key' => 'unknown', 'translations' => [
        ['language_code' => 'de', 'value' => 'Neu', 'expected_version' => 0],
    ]]],
]);

<?php

use App\Mcp\CurlydotsServer;
use App\Mcp\Tools\UpsertTranslationKeysTool;
use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use App\Modules\CliAuth\Models\CliToken;
use App\Modules\Projects\Data\ProjectSettingsData;
use App\Modules\Projects\Services\ProjectSettingsService;
use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Services\ProjectTranslationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\TransientToken;

uses(RefreshDatabase::class);

beforeEach(function () {
    Bus::fake();
    config()->set('billing.enabled', true);
    config()->set('billing.free.source_key_limit', 5);

    $this->team = Team::factory()->create(['slug' => 'acme']);
    $this->owner = User::factory()->asTeamOwner($this->team)->create();
    $this->project = Project::factory()->create(['team_id' => $this->team->id]);
    app(ProjectSettingsService::class)->saveForProject($this->project, new ProjectSettingsData('en', ['de'], [], 'Be clear', 'An editor', 'json', 'preserve'));
    $otherProject = Project::factory()->create(['team_id' => $this->team->id]);
    TranslationKey::factory()->count(2)->create(['project_id' => $this->project->id]);
    TranslationKey::factory()->count(2)->create(['project_id' => $otherProject->id]);
    TranslationKey::factory()->count(3)->create();

    $plainToken = Str::random(40);
    CliToken::factory()->create([
        'type' => CliToken::TYPE_API_TOKEN,
        'scopes' => ['*'],
        'token_hash' => hash('sha256', $plainToken),
        'secret_suffix' => Str::upper(Str::substr($plainToken, -6)),
        'user_id' => $this->owner->id,
        'project_id' => $this->project->id,
        'expires_at' => null,
    ]);
    $this->cliToken = $plainToken;
});

/**
 * @param  list<string>  $keys
 */
function uploadKeysWithCli(string $token, Project $project, array $keys): Illuminate\Testing\TestResponse
{
    return test()->withHeader('Authorization', 'Bearer '.$token)->postJson("/api/projects/{$project->public_id}/translation-keys", [
        'entries' => array_map(fn (string $key): array => ['translationKey' => $key, 'sourceValue' => "Text for {$key}", 'sourceLanguage' => 'en'], $keys),
    ]);
}

test('a free team can add keys up to the limit across all its projects', function () {
    uploadKeysWithCli($this->cliToken, $this->project, ['new.one'])->assertOk();

    expect(TranslationKey::query()->where('project_id', $this->project->id)->count())->toBe(3);
});

test('an upload that would pass the free limit is rejected whole with an explanation', function () {
    uploadKeysWithCli($this->cliToken, $this->project, ['new.one', 'new.two'])
        ->assertStatus(402)
        ->assertJsonPath('limit', 5)
        ->assertJsonPath('used', 4)
        ->assertJsonPath('requested', 2)
        ->assertJsonPath('message', 'This upload adds 2 new source keys, but the Free plan allows 5 per team and 4 are in use. Upgrade to the Cloud plan in the team billing settings for unlimited keys.');

    expect(TranslationKey::query()->where('project_id', $this->project->id)->count())->toBe(2);
});

test('updating keys that already exist does not count against the limit', function () {
    TranslationKey::factory()->create(['project_id' => $this->project->id, 'key' => 'existing.key']);
    $existing = $this->project->translationKeys()->pluck('key')->all();

    uploadKeysWithCli($this->cliToken, $this->project, $existing)->assertOk();
});

test('cloud teams and installations without billing have no key limit', function (string $setup) {
    if ($setup === 'cloud') {
        $this->team->subscriptions()->create(['type' => 'default', 'stripe_id' => 'sub_1', 'stripe_status' => 'active']);
    } else {
        config()->set('billing.enabled', false);
    }

    uploadKeysWithCli($this->cliToken, $this->project, ['new.one', 'new.two', 'new.three'])->assertOk();
})->with(['cloud', 'billing disabled']);

test('the web app and mcp upserts enforce the same limit', function () {
    $this->actingAs($this->owner)->postJson("/api/projects/{$this->project->public_id}/translation-keys", [
        'entries' => [
            ['translationKey' => 'web.one', 'sourceValue' => 'One', 'sourceLanguage' => 'en'],
            ['translationKey' => 'web.two', 'sourceValue' => 'Two', 'sourceLanguage' => 'en'],
        ],
    ])->assertStatus(402);

    CurlydotsServer::actingAs($this->owner->withAccessToken(new TransientToken))
        ->tool(UpsertTranslationKeysTool::class, [
            'project_id' => $this->project->public_id,
            'keys' => [['key' => 'mcp.one', 'value' => 'One'], ['key' => 'mcp.two', 'value' => 'Two']],
            'translate' => false,
        ])
        ->assertHasErrors();

    expect(TranslationKey::query()->where('project_id', $this->project->id)->count())->toBe(2);
});

test('CLI upload batches use the configured credential queue', function () {
    config()->set('ai_credentials.worker.queue', 'translation-vault');

    uploadKeysWithCli($this->cliToken, $this->project, ['queued'])->assertOk();

    Bus::assertBatched(fn ($batch) => $batch->queue() === 'translation-vault');
});

test('team capacity is checked in the same transaction as the source key write', function (string $path) {
    $baseLevel = DB::transactionLevel();
    $scopes = Team::getAllGlobalScopes();
    $events = [];
    // SQLite omits FOR UPDATE from its SQL. Observe the lock on the builder.
    Team::addGlobalScope('observeTeamLock', function ($builder) use (&$events, $baseLevel) {
        if ($builder->getQuery()->lock === true && DB::transactionLevel() > $baseLevel) {
            $events[] = 'team lock';
        }
    });
    DB::listen(function ($query) use (&$events, $baseLevel) {
        if ($query->connection->transactionLevel() <= $baseLevel) {
            return;
        }

        $sql = strtolower(str_replace(['"', '`'], '', $query->sql));
        if (str_starts_with($sql, 'select count(*) as aggregate from translation_keys where project_id in')) {
            $events[] = 'capacity';
        } elseif (str_starts_with($sql, 'insert into translation_keys ')) {
            $events[] = 'insert';
        }
    });

    try {
        if ($path === 'cli') {
            uploadKeysWithCli($this->cliToken, $this->project, ['last.slot'])->assertOk();
        } else {
            app(ProjectTranslationService::class)
                ->upsert($this->project, [['key' => 'last.slot', 'value' => 'Last']], false);
        }

        expect($events)->toBe(['team lock', 'capacity', 'insert']);
    } finally {
        Team::setAllGlobalScopes($scopes);
    }
})->with(['cli', 'mcp']);

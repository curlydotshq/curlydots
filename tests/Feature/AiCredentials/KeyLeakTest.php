<?php

/*
| One known key (the canary) is stored for a team and pushed through every place a
| key could end up by accident. Each test then searches that place for the canary.
*/

use App\Mcp\CurlydotsServer;
use App\Mcp\Resources\ProjectGuidelinesResource;
use App\Mcp\Tools\GetProjectSettingsTool;
use App\Mcp\Tools\GetProjectStatusTool;
use App\Mcp\Tools\ListProjectsTool;
use App\Mcp\Tools\ListTeamsTool;
use App\Mcp\Tools\SearchTranslationsTool;
use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use App\Modules\AiCredentials\Exceptions\ProviderKeyInQueryException;
use App\Modules\AiCredentials\Logging\RedactingLogManager;
use App\Modules\AiCredentials\Models\TeamAiProviderKey;
use App\Modules\AiCredentials\Services\TeamAiKeyVault;
use App\Modules\AiCredentials\Support\SecretRedactor;
use App\Modules\AiCredentials\Support\SecretString;
use App\Modules\AiUsage\Contracts\AiCredentialResolver;
use App\Modules\AiUsage\Contracts\AiSecretDetector;
use App\Modules\AiUsage\Data\AiTokenUsage;
use App\Modules\AiUsage\Data\AiUsageContext;
use App\Modules\AiUsage\Enums\AiCredentialSource;
use App\Modules\AiUsage\Enums\AiProcessingMode;
use App\Modules\AiUsage\Enums\AiUsageStatus;
use App\Modules\AiUsage\Models\AiUsageRecord;
use App\Modules\AiUsage\Services\AiUsageRecorder;
use App\Modules\Projects\Data\ProjectSettingsData;
use App\Modules\Projects\Services\ProjectSettingsService;
use App\Modules\Teams\Data\TeamData;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Laravel\Sanctum\TransientToken;
use Monolog\Formatter\NormalizerFormatter;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Handler\SlackWebhookHandler;
use Monolog\Handler\TestHandler;
use Monolog\LogRecord;
use Sentry\ClientBuilder;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\Laravel\ServiceProvider as SentryServiceProvider;
use Sentry\Options;
use Sentry\Serializer\PayloadSerializer;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;
use Symfony\Component\VarDumper\Cloner\VarCloner;
use Symfony\Component\VarDumper\Dumper\CliDumper;
use Tests\Feature\AiCredentials\Fixtures\JobCarryingCredentials;
use Tests\Feature\AiCredentials\Fixtures\LeakyProviderJob;

uses(RefreshDatabase::class);

// Deliberately not shaped like any provider's keys, so only knowing the exact value
// can redact it; the pattern rules get their own test.
const LEAK_CANARY = 'canary_7Hq2vX9LmZ4pT8wK1nB6rD3fY5sJ0aGcEuQi';

beforeEach(function () {
    useAiCredentialKeys();
    Http::preventStrayRequests();

    $this->team = Team::factory()->create(['slug' => 'acme']);
    $this->owner = User::factory()->create();
    $this->team->users()->attach($this->owner->id, ['role' => 'owner']);
    $this->stored = TeamAiProviderKey::factory()->for($this->team)->withKey(LEAK_CANARY)->create();

    $this->logPath = storage_path('logs/key-leak-test-'.uniqid().'.log');
    config(['logging.default' => 'single', 'logging.channels.single.path' => $this->logPath]);
    Log::forgetChannel('single');
});

afterEach(function () {
    Log::forgetChannel('single');
    @unlink($this->logPath);
});

test('the database holds the key only as ciphertext', function () {
    $database = keyLeakWholeDatabase();

    expect($database)->toContain('team_ai_provider_keys')->toContain('cdk1.')
        ->and($database)->not->toContain(LEAK_CANARY)
        ->and($database)->not->toContain(base64_encode(LEAK_CANARY))
        ->and($database)->not->toContain(substr(LEAK_CANARY, 0, 12));
});

test('models and API data never include the key or its ciphertext', function () {
    $team = Team::query()->with('aiProviderKey')->findOrFail($this->team->id);

    $rendered = json_encode([
        $team->toArray(),
        $team->aiProviderKey->toArray(),
        $team->aiProviderKey->toJson(),
        TeamData::fromModel($team)->toArray(),
    ]);

    expect($rendered)->toContain('key_hint')->not->toContain('cdk1.')->not->toContain('encrypted_key')->not->toContain('canary_');
});

test('using the key leaves no trace in config or in the next team', function () {
    config(['prism.providers.openai.api_key' => 'sk-platform-key']);
    $otherTeam = Team::factory()->create();

    $credentials = app(AiCredentialResolver::class)->forTeam($this->team->id);

    expect($credentials->apiKey())->toBe(LEAK_CANARY)
        ->and(json_encode(config()->all()))->not->toContain(LEAK_CANARY)
        ->and(app(AiCredentialResolver::class)->forTeam($otherTeam->id)->apiKey())->toBe('sk-platform-key');
});

test('credentials cannot be put into a queued job', function (Closure $credentials) {
    config(['queue.default' => 'database']);

    expect(fn () => dispatch(new JobCarryingCredentials($credentials($this))))
        ->toThrow(RuntimeException::class, 'must not be serialized');
    expect(DB::table('jobs')->count())->toBe(0);
})->with([
    'the resolved provider credentials' => [fn ($test) => app(AiCredentialResolver::class)->forTeam($test->team->id)],
    'the decrypted secret' => [fn ($test) => app(TeamAiKeyVault::class)->reveal($test->stored)],
]);

test('a failing job leaks nothing into failed_jobs, the jobs table or the log, even when the provider echoes the key', function () {
    config(['queue.default' => 'database']);

    dispatch(new LeakyProviderJob($this->team->id));
    expect(DB::table('jobs')->value('payload'))->not->toContain(LEAK_CANARY);

    Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--tries' => 1]);

    $failed = DB::table('failed_jobs')->sole();

    expect($failed->exception)->toContain('Incorrect API key provided: [redacted]')
        ->and($failed->exception)->not->toContain(LEAK_CANARY)
        ->and($failed->exception)->not->toContain(substr(LEAK_CANARY, 0, 10))
        ->and($failed->payload)->not->toContain(LEAK_CANARY)
        ->and(keyLeakLogContents($this->logPath))->toContain('Sending to the model failed.')
        ->and(keyLeakLogContents($this->logPath))->not->toContain(LEAK_CANARY)
        ->and(keyLeakWholeDatabase())->not->toContain(LEAK_CANARY);
});

test('the same failure on the sync queue leaves the exception clean for whatever reports it', function () {
    try {
        LeakyProviderJob::dispatchSync($this->team->id);
        $this->fail('The job should have failed.');
    } catch (RuntimeException $exception) {
        report($exception);

        expect((string) $exception)->not->toContain(LEAK_CANARY)
            ->and($exception->getPrevious()?->getMessage())->toContain('[redacted]')
            ->and(keyLeakLogContents($this->logPath))->not->toContain(LEAK_CANARY);
    }
});

test('stack traces carry no argument values, so a key passed as an argument is not printed', function () {
    expect(ini_get('zend.exception_ignore_args'))->toBe('1');

    $callProvider = function (string $apiKey): never {
        throw new RuntimeException('Provider call failed.');
    };

    try {
        $callProvider(LEAK_CANARY);
    } catch (RuntimeException $exception) {
        expect((string) $exception)->not->toContain(substr(LEAK_CANARY, 0, 8))
            ->and(json_encode($exception->getTrace()))->not->toContain(substr(LEAK_CANARY, 0, 8));
    }
});

test('a decrypted key is redacted from log messages, context and logged exceptions', function () {
    $key = app(TeamAiKeyVault::class)->reveal($this->stored)->reveal();

    Log::error("Provider rejected {$key}", [
        'headers' => ['x-custom' => $key, 'nested' => ['deep' => "prefix-{$key}-suffix"]],
        'url' => 'https://example.test/v1/models?token='.rawurlencode($key),
        'basic' => base64_encode($key),
        'exception' => new RuntimeException("Request failed with {$key}"),
    ]);

    expect(keyLeakLogContents($this->logPath))->toContain('Provider rejected [redacted]')
        ->and(keyLeakLogContents($this->logPath))->not->toContain(LEAK_CANARY)
        ->and(keyLeakLogContents($this->logPath))->not->toContain(base64_encode(LEAK_CANARY));
});

test('anything shaped like a provider key or an auth header is redacted even when this process never decrypted it', function (string $leak, string $mustNotAppear) {
    Log::warning('Upstream error: '.$leak);

    expect(keyLeakLogContents($this->logPath))->toContain('Upstream error')
        ->and(keyLeakLogContents($this->logPath))->not->toContain($mustNotAppear);
})->with([
    'OpenAI project key' => ['key sk-proj-Ab3dEf6hIj9kLmNoPqRsTuVwXyZ012345 was rejected', 'Ab3dEf6hIj9k'],
    'OpenAI service account key' => ['sk-svcacct-Zz9Yy8Xx7Ww6Vv5Uu4Tt3Ss2Rr1Qq0', 'Zz9Yy8Xx7Ww6'],
    'Anthropic key' => ['sk-ant-api03-Qw3rTy6uIo9pAs2dFg5hJk8l', 'Qw3rTy6uIo9p'],
    'Gemini key' => ['AIzaSyD4nG3r0usK3yM4t3r14lH3r3xxxxxxxxx', 'D4nG3r0usK3y'],
    'bearer header' => ['Authorization: Bearer some-opaque-token-value-123', 'some-opaque-token'],
    'x-api-key header in a dumped array' => ['["x-api-key" => "opaque-key-value-456789"]', 'opaque-key-value'],
    'x-goog-api-key header as JSON' => ['{"x-goog-api-key":"opaque-google-value-0001"}', 'opaque-google-value'],
    'key in a URL' => ['cURL error 28 for https://generativelanguage.googleapis.com/v1beta/models?key=opaque-url-key-778899&alt=json', 'opaque-url-key'],
]);

/**
 * Everything a log call can carry a key in: the message, nested context, an
 * exception chain, and an object that a formatter turns into text.
 *
 * @return array{0: string, 1: array<string, mixed>}
 */
function leakyLogCall(string $key): array
{
    return ["Provider rejected {$key}", [
        'headers' => ['x-api-key' => $key, 'nested' => ['deep' => "prefix-{$key}-suffix"]],
        'exception' => new RuntimeException("outer {$key}", 0, new RuntimeException("inner {$key}")),
        'object' => new class($key)
        {
            public function __construct(public string $header) {}
        },
    ]];
}

test('every configured log channel redacts records before any handler sees them', function () {
    config([
        'logging.channels.slack.url' => 'https://hooks.slack.invalid/services/T000/B000/unused',
        'logging.channels.papertrail.handler_with.host' => '127.0.0.1',
        'logging.channels.papertrail.handler_with.port' => 514,
    ]);
    $key = app(TeamAiKeyVault::class)->reveal($this->stored)->reveal();
    $channels = collect(config('logging.channels'))->filter(fn (array $channel): bool => isset($channel['driver']))->keys();

    expect($channels->all())->toContain('stack', 'single', 'daily', 'slack', 'stderr', 'syslog', 'errorlog');

    $channels->each(function (string $name) use ($key): void {
        Log::forgetChannel($name);
        $channel = Log::channel($name);
        $channel->getLogger()->setHandlers([$handler = new TestHandler]);

        $channel->emergency(...leakyLogCall($key));

        $seen = json_encode(array_map(fn (LogRecord $record): mixed => (new NormalizerFormatter)->format($record), $handler->getRecords()));

        $this->assertNotEmpty($handler->getRecords(), "Log channel [{$name}] recorded nothing.");
        $this->assertStringNotContainsString(LEAK_CANARY, (string) $seen, "Log channel [{$name}] handed a key to its handlers.");
        $this->assertStringContainsString('Provider rejected [redacted]', (string) $seen);
    });
});

test('the Slack channel sends no key, with attachments (built from the record itself) or without', function (bool $attachment) {
    config(['logging.channels.slack.url' => 'https://hooks.slack.invalid/services/T000/B000/unused', 'logging.channels.slack.attachment' => $attachment]);
    Log::forgetChannel('slack');
    $key = app(TeamAiKeyVault::class)->reveal($this->stored)->reveal();

    $monolog = Log::channel('slack')->getLogger();
    $slack = collect($monolog->getHandlers())->sole(fn ($handler): bool => $handler instanceof SlackWebhookHandler);

    // Stands in for the HTTP call only: it builds the payload exactly as
    // SlackWebhookHandler::write() does and keeps it instead of sending it.
    $capture = new class($slack) extends AbstractProcessingHandler
    {
        /** @var list<array<string, mixed>> */
        public array $payloads = [];

        public function __construct(private readonly SlackWebhookHandler $slack)
        {
            parent::__construct($slack->getLevel());
            $this->setFormatter($slack->getFormatter());
        }

        protected function write(LogRecord $record): void
        {
            $this->payloads[] = $this->slack->getSlackRecord()->getSlackData($record);
        }
    };
    $monolog->setHandlers([$capture]);

    Log::channel('slack')->critical(...leakyLogCall($key));

    expect($capture->payloads)->toHaveCount(1)
        ->and(json_encode($capture->payloads))->not->toContain(LEAK_CANARY)
        ->and(json_encode($capture->payloads))->toContain('Provider rejected [redacted]');
})->with(['attachments' => [true], 'plain text' => [false]]);

test('a channel built on demand and an on-demand stack redact too, although no configuration mentions redaction', function () {
    $key = app(TeamAiKeyVault::class)->reveal($this->stored)->reveal();
    $onDemandPath = storage_path('logs/key-leak-on-demand-'.uniqid().'.log');

    Log::build(['driver' => 'single', 'path' => $onDemandPath])->error(...leakyLogCall($key));
    Log::stack(['single'])->error(...leakyLogCall($key));

    $written = keyLeakLogContents($onDemandPath).keyLeakLogContents($this->logPath);
    @unlink($onDemandPath);

    expect(substr_count($written, 'Provider rejected [redacted]'))->toBe(2)
        ->and($written)->not->toContain(LEAK_CANARY);
});

test('the emergency logger Laravel falls back to when a channel is broken redacts too', function () {
    $key = app(TeamAiKeyVault::class)->reveal($this->stored)->reveal();
    $emergencyPath = storage_path('logs/key-leak-emergency-'.uniqid().'.log');
    config(['logging.channels.broken' => ['driver' => 'no-such-driver'], 'logging.channels.emergency.path' => $emergencyPath]);

    Log::channel('broken')->error(...leakyLogCall($key));

    $written = keyLeakLogContents($emergencyPath);
    @unlink($emergencyPath);

    expect($written)->toContain('Unable to create configured logger')
        ->and($written)->toContain('Provider rejected [redacted]')
        ->and($written)->not->toContain(LEAK_CANARY);
});

test('redaction is part of the log manager, not of any channel configuration', function () {
    expect(app('log'))->toBeInstanceOf(RedactingLogManager::class)
        ->and(Log::getFacadeRoot())->toBeInstanceOf(RedactingLogManager::class)
        ->and(json_encode(config('logging.channels')))->not->toContain('RedactSecretsInLogs');
});

test('the redactor forgets decrypted keys when a request or a worker loop ends', function () {
    $redactor = app(SecretRedactor::class);
    app(TeamAiKeyVault::class)->reveal($this->stored);
    expect($redactor->redact('value '.LEAK_CANARY))->toBe('value [redacted]');

    $this->app->terminate();
    expect($redactor->redact('value '.LEAK_CANARY))->toBe('value '.LEAK_CANARY);

    app(TeamAiKeyVault::class)->reveal($this->stored);
    event(new Looping('database', 'default'));
    expect($redactor->redact('value '.LEAK_CANARY))->toBe('value '.LEAK_CANARY);
});

test('a provider that echoes the key while it is being verified cannot leak it through the API or the log', function () {
    config(['external_services.mode' => 'live']);
    Sleep::fake();
    $submitted = 'sk-proj-SUBMITTEDa1b2c3d4e5f6g7h8i9j0k1l2m3n4';

    Http::fake(['api.openai.com/*' => Http::response(['error' => ['message' => "Incorrect API key provided: {$submitted}"]], 401)]);

    $response = $this->actingAs($this->owner)
        ->putJson('/api/teams/acme/ai-provider-key', ['provider' => 'openai', 'api_key' => $submitted])
        ->assertUnprocessable();

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.openai.com/v1/models'
        && $request->hasHeader('Authorization', 'Bearer '.$submitted));

    expect($response->getContent())->not->toContain('SUBMITTED')
        ->and(keyLeakLogContents($this->logPath))->not->toContain('SUBMITTED')
        ->and(keyLeakWholeDatabase())->not->toContain('SUBMITTED')
        ->and(json_encode(request()->all()))->not->toContain('SUBMITTED');
});

test('after a key is stored, the request that carried it no longer holds it', function () {
    $submitted = 'sk-proj-SUBMITTEDz9y8x7w6v5u4t3s2r1q0p9o8n7m6';

    $this->actingAs($this->owner)
        ->putJson('/api/teams/acme/ai-provider-key', ['provider' => 'openai', 'api_key' => $submitted])
        ->assertOk();

    expect(json_encode(request()->all()))->not->toContain('SUBMITTED')
        ->and(json_encode(request()->json()->all()))->not->toContain('SUBMITTED')
        ->and(keyLeakLogContents($this->logPath))->toContain('Team AI provider key replaced.')
        ->and(keyLeakLogContents($this->logPath))->not->toContain('SUBMITTED');
});

test('the key is out of the request, raw body included, before authentication, authorization or validation run', function (Closure $send, int $status) {
    $response = $send($this, 'sk-proj-SUBMITTED-raw-body-0123456789abcdef');

    expect($response->getStatusCode())->toBe($status)
        ->and(request()->getContent())->not->toContain('SUBMITTED')
        ->and(request()->getContent())->toContain('provider')
        ->and(json_encode(request()->all()))->not->toContain('SUBMITTED')
        ->and(json_encode(request()->json()->all()))->not->toContain('SUBMITTED')
        ->and(json_encode(request()->request->all()))->not->toContain('SUBMITTED')
        ->and(json_encode($_POST))->not->toContain('SUBMITTED')
        ->and((string) $response->getContent())->not->toContain('SUBMITTED')
        ->and(keyLeakLogContents($this->logPath))->not->toContain('SUBMITTED');
})->with([
    'stored' => [fn ($test, string $key) => $test->actingAs($test->owner)
        ->putJson('/api/teams/acme/ai-provider-key', ['provider' => 'openai', 'api_key' => $key]), 200],
    'signed out' => [fn ($test, string $key) => $test
        ->putJson('/api/teams/acme/ai-provider-key', ['provider' => 'openai', 'api_key' => $key]), 401],
    'not a member of the team' => [fn ($test, string $key) => $test->actingAs(User::factory()->create())
        ->putJson('/api/teams/acme/ai-provider-key', ['provider' => 'openai', 'api_key' => $key]), 403],
    'invalid provider' => [fn ($test, string $key) => $test->actingAs($test->owner)
        ->putJson('/api/teams/acme/ai-provider-key', ['provider' => 'not-a-provider', 'api_key' => $key]), 422],
    'form encoded' => [fn ($test, string $key) => $test->actingAs($test->owner)
        ->put('/api/teams/acme/ai-provider-key', ['provider' => 'openai', 'api_key' => $key], ['Accept' => 'application/json']), 200],
]);

test('validation never sees the key, so a validation error cannot carry it', function () {
    $response = $this->actingAs($this->owner)
        ->putJson('/api/teams/acme/ai-provider-key', ['provider' => 'openai', 'api_key' => 'sk-proj-SUBMITTED with a space 0123456789'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['api_key' => 'must not contain spaces']);

    expect((string) $response->getContent())->not->toContain('SUBMITTED')
        ->and(request()->getContent())->not->toContain('SUBMITTED');
});

test('a key sent in the URL is refused, removed from the request, and nothing is stored or sent', function () {
    $response = $this->actingAs($this->owner)
        ->putJson('/api/teams/acme/ai-provider-key?api_key=sk-proj-SUBMITTED-in-the-url-0123456789abcdef', ['provider' => 'openai'])
        ->assertStatus(400);

    expect($this->stored->refresh()->key_hint)->toBe(substr(LEAK_CANARY, -4))
        ->and(request()->fullUrl())->not->toContain('SUBMITTED')
        ->and((string) request()->server('REQUEST_URI'))->not->toContain('SUBMITTED')
        ->and((string) request()->server('QUERY_STRING'))->not->toContain('SUBMITTED')
        ->and(json_encode(request()->query()))->not->toContain('SUBMITTED')
        ->and((string) $response->getContent())->not->toContain('SUBMITTED')
        ->and(app(SecretRedactor::class)->redact('seen sk-proj-SUBMITTED-in-the-url-0123456789abcdef'))->toBe('seen [redacted]');

    Http::assertNothingSent();
});

test('a rejected form submission does not flash the key into the session', function () {
    $this->actingAs($this->owner)
        ->withHeader('Referer', 'http://localhost')
        ->put('/api/teams/acme/ai-provider-key', ['provider' => 'not-a-provider', 'api_key' => 'sk-proj-SUBMITTEDflashflashflashflash'])
        ->assertSessionHasErrors('provider');

    expect(json_encode(session()->all()))->not->toContain('SUBMITTED');
});

test('the MCP server exposes nothing about the key', function () {
    $project = Project::factory()->for($this->team)->create();
    app(ProjectSettingsService::class)->saveForProject($project, new ProjectSettingsData('en', ['de'], [], 'Be clear', 'An editor', 'json', 'preserve'));
    $server = CurlydotsServer::actingAs($this->owner->withAccessToken(new TransientToken));
    $forbidden = [LEAK_CANARY, 'cdk1.', 'encrypted_key', 'key_hint', $this->stored->key_hint];

    $server->tool(ListTeamsTool::class)->assertOk()->assertDontSee($forbidden);
    $server->tool(ListProjectsTool::class, ['team_slug' => 'acme'])->assertOk()->assertDontSee($forbidden);
    $server->tool(GetProjectStatusTool::class, ['project_id' => $project->public_id])->assertOk()->assertDontSee($forbidden);
    $server->tool(GetProjectSettingsTool::class, ['project_id' => $project->public_id])->assertOk()->assertDontSee($forbidden);
    $server->tool(SearchTranslationsTool::class, ['project_id' => $project->public_id])->assertOk()->assertDontSee($forbidden);
    $server->resource(ProjectGuidelinesResource::class, ['projectId' => $project->public_id])->assertOk()->assertDontSee($forbidden);
});

test('error reports carry no key, database value, header, body or query string', function () {
    $transport = new class implements TransportInterface
    {
        /** @var list<Event> */
        public array $events = [];

        public function send(Event $event): Result
        {
            $this->events[] = $event;

            return new Result(ResultStatus::success(), $event);
        }

        public function close(?int $timeout = null): Result
        {
            return new Result(ResultStatus::success());
        }
    };
    $scrub = config('sentry.before_send');
    $unscrubbedRequest = [];
    config([
        'sentry.dsn' => 'https://public@errors.invalid/1',
        'sentry.before_send' => function (Event $event, ?EventHint $hint) use ($scrub, &$unscrubbedRequest): Event {
            $unscrubbedRequest = $event->getRequest();

            return $scrub($event, $hint);
        },
    ]);
    app()->resolving(ClientBuilder::class, fn (ClientBuilder $builder) => $builder->setTransport($transport));
    app()->register(SentryServiceProvider::class, force: true);

    // Generated, because a report quotes the source lines around the error.
    [$email, $header, $bearer, $query, $body] = array_map(fn (): string => Str::random(24), range(1, 5));

    Route::post('/failing', function () use ($email): never {
        $key = app(TeamAiKeyVault::class)->reveal($this->stored)->reveal();
        try {
            DB::table('users')->insert(['email' => $email, 'no_such_column' => 1]);
        } catch (QueryException $exception) {
            throw new RuntimeException("Provider rejected {$key}", 0, $exception);
        }
    });

    $this->withHeaders(['x-api-key' => $header, 'Authorization' => "Bearer {$bearer}"])
        ->postJson("/failing?token={$query}", ['text' => $body])
        ->assertServerError();

    expect($transport->events)->toHaveCount(1)
        ->and($unscrubbedRequest)->toHaveKeys(['headers', 'query_string']);
    $event = $transport->events[0];
    $sent = (new PayloadSerializer(new Options(['dsn' => 'https://public@errors.invalid/1'])))->serialize($event);

    expect($event->getExceptions()[0]->getValue())->toBe('Provider rejected [redacted]')
        ->and($event->getExceptions()[1]->getValue())->toStartWith('SQLSTATE[')->toContain('insert into')
        ->and($event->getRequest())->toBe(['method' => 'POST', 'url' => 'http://localhost/failing']);

    foreach ([LEAK_CANARY, $email, $header, $bearer, $query, $body] as $private) {
        expect($sent)->not->toContain($private);
    }
});

test('no package that records HTTP requests, jobs or exceptions is installed without a decision about keys', function () {
    $recorders = [
        'laravel/telescope', 'laravel/pulse', 'laravel/nightwatch', 'bugsnag/bugsnag-laravel',
        'spatie/laravel-ray', 'spatie/laravel-ignition', 'spatie/laravel-flare', 'barryvdh/laravel-debugbar', 'itsgoingd/clockwork',
        'rollbar/rollbar-laravel', 'honeybadger-io/honeybadger-laravel', 'inspector-apm/inspector-laravel',
    ];

    $lock = json_decode((string) file_get_contents(base_path('composer.lock')), true);
    $installed = array_column([...$lock['packages'], ...$lock['packages-dev']], 'name');

    expect(array_values(array_intersect($recorders, $installed)))->toBe(
        [],
        'These packages can record request headers, job payloads or exception context. Before adding one, make it skip '
        .'x-api-key, x-goog-api-key and Authorization headers and the api_key request field, cover that with a test in '
        .'KeyLeakTest, and then remove it from this list.',
    );
});

test('no query can carry a key this process decrypted, however the query is built', function (Closure $write) {
    app(TeamAiKeyVault::class)->reveal($this->stored);

    try {
        $write(LEAK_CANARY);
        $this->fail('The query ran.');
    } catch (ProviderKeyInQueryException $exception) {
        expect($exception->getMessage())->not->toContain(LEAK_CANARY)->not->toContain('insert')->not->toContain('update');
    }

    app(SecretRedactor::class)->forget();

    expect(keyLeakWholeDatabase())->not->toContain(LEAK_CANARY)
        ->not->toContain(base64_encode(LEAK_CANARY))
        ->not->toContain('holds-the-canary');
})->with([
    'an Eloquent model' => [fn (string $key) => Team::factory()->create(['name' => "holds-the-canary {$key}"])],
    'an Eloquent update' => [fn (string $key) => Team::query()->firstOrFail()->update(['name' => "holds-the-canary {$key}"])],
    'the query builder' => [fn (string $key) => DB::table('cache')->insert(['key' => 'holds-the-canary', 'value' => "prefix {$key} suffix", 'expiration' => 0])],
    'a mass update' => [fn (string $key) => DB::table('teams')->update(['name' => "holds-the-canary {$key}"])],
    'raw SQL with the key written into it' => [fn (string $key) => DB::statement("insert into cache (key, value, expiration) values ('holds-the-canary', '{$key}', 0)")],
    'the key base64 encoded' => [fn (string $key) => DB::table('cache')->insert(['key' => 'holds-the-canary', 'value' => base64_encode($key), 'expiration' => 0])],
    'the key URL encoded inside JSON' => [fn (string $key) => DB::table('cache')->insert(['key' => 'holds-the-canary', 'value' => json_encode(['url' => 'https://example.test/?key='.rawurlencode($key)]), 'expiration' => 0])],
]);

test('a key received from the browser is watched for in queries too, until the request ends', function () {
    app(SecretRedactor::class)->remember('received_from_the_browser_0123456789');

    expect(fn () => DB::table('cache')->insert(['key' => 'k', 'value' => 'received_from_the_browser_0123456789', 'expiration' => 0]))
        ->toThrow(ProviderKeyInQueryException::class);

    app()->terminate();

    DB::table('cache')->insert(['key' => 'k', 'value' => 'received_from_the_browser_0123456789', 'expiration' => 0]);

    expect(DB::table('cache')->count())->toBe(1);
});

test('the query guard leaves ciphertext, hints and ordinary rows alone', function () {
    $key = app(TeamAiKeyVault::class)->reveal($this->stored);

    $other = TeamAiProviderKey::factory()->withKey(LEAK_CANARY)->create();
    $this->stored->forceFill(['last_used_at' => now()])->save();
    Team::factory()->create(['name' => 'An ordinary team']);

    expect($other->key_hint)->toBe(substr(LEAK_CANARY, -4))
        ->and($key->reveal())->toBe(LEAK_CANARY)
        ->and(keyLeakWholeDatabase())->not->toContain(LEAK_CANARY);
});

test('the usage ledger never stores a key the provider put where a request ID belongs', function () {
    app(TeamAiKeyVault::class)->reveal($this->stored);

    try {
        $record = app(AiUsageRecorder::class)->record(
            new AiUsageContext($this->team->id),
            'gemini',
            (string) config('ai_translation.models.gemini'),
            AiProcessingMode::Standard,
            AiCredentialSource::Team,
            AiUsageStatus::Failed,
            new AiTokenUsage,
            LEAK_CANARY,
            LEAK_CANARY,
        );

        expect($record->provider_request_id)->toBeNull();
    } catch (ProviderKeyInQueryException) {
        expect(AiUsageRecord::query()->count())->toBe(0);
    }

    app(SecretRedactor::class)->forget();

    expect(keyLeakWholeDatabase())->not->toContain(LEAK_CANARY);
});

test('the detector the pipeline asks about provider IDs knows decrypted team keys, the platform keys and key shapes', function () {
    config(['prism.providers.openai.api_key' => 'platform_key_without_any_key_shape_0000']);
    $detector = app(AiSecretDetector::class);

    expect($detector)->toBe(app(SecretRedactor::class))
        ->and($detector->containsSecret('batch_'.LEAK_CANARY))->toBeFalse();

    app(TeamAiKeyVault::class)->reveal($this->stored);

    expect($detector->containsSecret('batch_'.LEAK_CANARY))->toBeTrue()
        ->and($detector->containsSecret('batches/'.rawurlencode(LEAK_CANARY)))->toBeTrue()
        ->and($detector->containsSecret('req_platform_key_without_any_key_shape_0000'))->toBeTrue()
        ->and($detector->containsSecret('resp_sk-proj-abcdefghijklmnopqrstuvwx'))->toBeTrue()
        ->and($detector->containsSecret('AIzaSyA1234567890abcdefghijklmnop'))->toBeTrue();

    foreach (['resp_0a1b2c3d4e5f', 'msgbatch_01HkZx9', 'batches/abc-123', 'file-AbC123', 'req_011CSHoEeqs5C35K2UUqR7Fy', 'chatcmpl-9XyZ', 'task-0123456789abcdefghij'] as $id) {
        expect($detector->containsSecret($id))->toBeFalse();
    }
});

test('the platform keys are redacted from logs like team keys are', function () {
    config(['prism.providers.anthropic.api_key' => 'platform_key_without_any_key_shape_0000']);

    Log::error('Provider said: bad key platform_key_without_any_key_shape_0000');

    expect(keyLeakLogContents($this->logPath))->toContain('Provider said: bad key [redacted]')
        ->not->toContain('platform_key_without_any_key_shape_0000');
});

test('the secret wrapper and the resolved credentials both refuse serialization', function () {
    $credentials = app(AiCredentialResolver::class)->forTeam($this->team->id);

    expect(fn () => serialize($credentials))->toThrow(LogicException::class)
        ->and(fn () => serialize(new SecretString(LEAK_CANARY)))->toThrow(LogicException::class)
        ->and(json_encode($credentials))->not->toContain(LEAK_CANARY)
        ->and(print_r($credentials, true))->not->toContain(LEAK_CANARY)
        ->and(var_export($credentials, true))->not->toContain(LEAK_CANARY)
        ->and(print_r((array) $credentials, true))->not->toContain(LEAK_CANARY)
        ->and((new CliDumper)->dump((new VarCloner)->cloneVar($credentials), true))->not->toContain(LEAK_CANARY)
        ->and((string) $credentials)->not->toContain(LEAK_CANARY);
});

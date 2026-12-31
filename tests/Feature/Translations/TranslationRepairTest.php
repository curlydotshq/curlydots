<?php

use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use App\Modules\AiUsage\Contracts\AiCredentialResolver;
use App\Modules\AiUsage\Contracts\AiSpendGate;
use App\Modules\AiUsage\Data\AiProviderCredentials;
use App\Modules\AiUsage\Data\AiSpendRequest;
use App\Modules\AiUsage\Enums\AiCredentialSource;
use App\Modules\AiUsage\Enums\AiProcessingMode;
use App\Modules\AiUsage\Enums\AiSpendReservation;
use App\Modules\AiUsage\Enums\AiUsageFeature;
use App\Modules\AiUsage\Enums\AiUsageStatus;
use App\Modules\AiUsage\Models\AiUsageRecord;
use App\Modules\AiUsage\Services\UnrestrictedAiSpendGate;
use App\Modules\Billing\Enums\CreditHoldStatus;
use App\Modules\Billing\Models\CreditHold;
use App\Modules\Billing\Services\CreditLedger;
use App\Modules\Projects\Data\ProjectSettingsData;
use App\Modules\Projects\Services\ProjectSettingsService;
use App\Modules\Translations\Jobs\BatchTranslateTranslationKeysJob;
use App\Modules\Translations\Jobs\RepairTranslationsJob;
use App\Modules\Translations\Models\AiTranslationBatch;
use App\Modules\Translations\Models\AiTranslationOutput;
use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Models\TranslationQaFinding;
use App\Modules\Translations\Models\TranslationQuestion;
use App\Modules\Translations\Models\TranslationRepair;
use App\Modules\Translations\Models\TranslationValue;
use App\Modules\Translations\Repositories\TranslationValueRepository;
use App\Modules\Translations\Services\AiBatch\AiTranslationBatchService;
use App\Modules\Translations\Services\AiTranslationService;
use App\Modules\Translations\Services\Qa\TranslationRepairService;
use App\Modules\Translations\Services\TranslationContextService;
use App\Modules\Translations\Services\TranslationDispatchLockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Structured\Response as StructuredResponse;
use Prism\Prism\ValueObjects\Meta;
use Prism\Prism\ValueObjects\Usage;

uses(RefreshDatabase::class);

const REPAIR_SOURCE = 'Hello {name}, welcome back';
const REPAIR_BROKEN = 'Bonjour {nom}, bon retour';
const REPAIR_FIXED = 'Bonjour {name}, bon retour';

beforeEach(function (): void {
    Carbon::setTestNow('2026-12-21 10:00:00');
    Sleep::fake();
    Queue::fake();
    config()->set('external_services.mode', 'live');
    config()->set('ai_translation.provider', 'openai');
    config()->set('prism.providers.openai.api_key', 'sk-platform');
    config()->set('billing.enabled', true);

    app()->instance(TranslationContextService::class, new class extends TranslationContextService
    {
        public function __construct() {}

        public function buildExamples(TranslationKey $translationKey, string $sourceLanguage, string $targetLanguage, string $sourceValue): array
        {
            return ['terms' => [], 'examples' => [], 'suggestions' => []];
        }
    });
    $this->locks = new class extends TranslationDispatchLockService
    {
        /** @var list<string> */
        public array $calls = [];

        public function reserve(int $translationKeyId, string $targetLanguage, ?int $ttlSeconds = null): bool
        {
            $this->calls[] = "reserve:{$translationKeyId}";

            return true;
        }

        public function renew(int $translationKeyId, string $targetLanguage, int $delaySeconds = 0): void
        {
            $this->calls[] = "renew:{$translationKeyId}";
        }

        public function release(int $translationKeyId, string $targetLanguage): void
        {
            $this->calls[] = "release:{$translationKeyId}";
        }
    };
    app()->instance(TranslationDispatchLockService::class, $this->locks);

    $this->team = Team::factory()->withVerifiedOwner()->create();
    $this->project = Project::factory()->for($this->team)->create();
    app(ProjectSettingsService::class)->saveForProject($this->project, new ProjectSettingsData(
        default_language: language_token('en'),
        translated_languages: [language_token('fr')],
        target_language_rules: [],
        translation_rules: '',
        translation_context: '',
        cdn_output_format: 'json',
    ));
    $this->credit = app(CreditLedger::class)->availableUsdMicros($this->team);
});

function repairKey(string $source = REPAIR_SOURCE): TranslationKey
{
    $key = TranslationKey::factory()->create(['project_id' => test()->project->id, 'context' => null]);
    TranslationValue::factory()->create(['translation_key_id' => $key->id, 'language_code' => language_token('en'), 'translation_value' => $source, 'version' => 0]);

    return $key;
}

/**
 * @param  array<string, mixed>  $output
 */
function repairResponse(array $output): StructuredResponse
{
    return new StructuredResponse(new Collection, '', $output, FinishReason::Stop, new Usage(1000, 100), new Meta('response-1', 'model'));
}

function repairCorrection(string $text): StructuredResponse
{
    return repairResponse(['corrected_translation' => $text]);
}

function repairFrench(TranslationKey $key): ?string
{
    return app(TranslationValueRepository::class)->getLatestValuesForKey($key)->get(language_token('fr'))?->translation_value;
}

function repairWrite(TranslationKey $key, string $language, ?int $expectedVersion, string $text): void
{
    app(TranslationValueRepository::class)->createNextVersions($key, [['language_code' => language_token($language), 'expected_version' => $expectedVersion, 'value' => $text]]);
}

function repairJob(TranslationKey ...$keys): BatchTranslateTranslationKeysJob
{
    return new BatchTranslateTranslationKeysJob(array_map(fn (TranslationKey $key): int => $key->id, $keys), language_token('fr'), language_token('en'), processingMode: AiProcessingMode::Standard);
}

function repairRunJob(BatchTranslateTranslationKeysJob $job): void
{
    $job->handle(app(AiTranslationService::class), app(TranslationValueRepository::class), app(TranslationDispatchLockService::class));
}

/**
 * Translates the key with a result that has to be corrected.
 *
 * @param  array<string, mixed>  $output
 */
function repairDeferred(TranslationKey $key, array $output = ['translated_value' => REPAIR_BROKEN]): TranslationRepair
{
    Prism::fake([repairResponse($output)]);
    repairRunJob(repairJob($key));

    return TranslationRepair::query()->where('translation_key_id', $key->id)->sole();
}

function repairProcess(): bool
{
    return app(TranslationRepairService::class)->processNext();
}

function repairRecords(): Collection
{
    return AiUsageRecord::query()->where('feature', AiUsageFeature::TranslationRepair)->get();
}

/**
 * Lets the platform's credit cover translations but no corrections.
 */
function repairWithoutCredit(): void
{
    app()->instance(AiSpendGate::class, new class extends UnrestrictedAiSpendGate
    {
        public function reserve(AiSpendRequest $request): AiSpendReservation
        {
            return str_starts_with($request->key, 'repair:') ? AiSpendReservation::Refused : AiSpendReservation::Held;
        }
    });
}

test('a broken translation is stored only after one correction, which is charged like a translation', function (): void {
    $key = repairKey();
    $repair = repairDeferred($key);

    expect(repairFrench($key))->toBeNull()
        ->and($repair->candidate)->toBe(REPAIR_BROKEN)
        ->and($this->locks->calls)->not->toContain("release:{$key->id}");
    Queue::assertPushed(RepairTranslationsJob::class, 1);

    $fake = Prism::fake([repairCorrection(REPAIR_FIXED)]);
    expect(repairProcess())->toBeTrue()->and(repairProcess())->toBeFalse();

    $fake->assertCallCount(1);
    $fake->assertRequest(fn (array $requests) => expect($requests[0]->prompt())
        ->toContain('The variable {name} was changed to {nom}.', htmlspecialchars(REPAIR_BROKEN)));
    $records = AiUsageRecord::query()->orderBy('id')->get();
    $holds = CreditHold::query()->orderBy('id')->get();
    expect(repairFrench($key))->toBe(REPAIR_FIXED)
        ->and(TranslationValue::query()->where('language_code', language_token('fr'))->count())->toBe(1)
        ->and(TranslationQaFinding::query()->count())->toBe(0)
        ->and($records->pluck('feature')->all())->toBe([AiUsageFeature::Translation, AiUsageFeature::TranslationRepair])
        ->and($records[1]->billed_usd_micros)->toBe($records[0]->billed_usd_micros)->toBeGreaterThan(0)
        ->and($records[1]->translation_key_id)->toBe($key->id)
        ->and($holds->pluck('status')->all())->toBe([CreditHoldStatus::Settled, CreditHoldStatus::Settled])
        ->and($holds[1]->charged_usd_micros)->toBe($holds[0]->charged_usd_micros)
        ->and(app(CreditLedger::class)->availableUsdMicros($this->team))->toBe($this->credit - (int) $holds->sum('charged_usd_micros'))
        ->and(AiTranslationOutput::query()->count())->toBe(0)
        ->and($this->locks->calls)->toContain("release:{$key->id}");
});

test('a discarded correction is charged, the original is stored with its finding, and the same discrepancy is never paid for again', function (string $correction): void {
    $key = repairKey('<b>Hello</b> {name}, welcome back');
    $original = '<b>Bonjour</b> {nom}, bon retour';
    repairDeferred($key, ['translated_value' => $original]);
    Prism::fake([repairCorrection($correction)]);
    repairProcess();

    $finding = TranslationQaFinding::query()->sole();
    expect(repairFrench($key))->toBe($original)
        ->and($finding->repair_attempted_at)->not->toBeNull()
        ->and($finding->severity->value)->toBe('error')
        ->and(repairRecords()->sole()->billed_usd_micros)->toBeGreaterThan(0)
        ->and(CreditHold::query()->where('charged_usd_micros', '>', 0)->count())->toBe(2);

    // The source text changes, and the model makes the same mistake again.
    repairWrite($key, 'en', 0, '<b>Hello</b> {name}, good to see you');
    $fake = Prism::fake([repairResponse(['translated_value' => $original.' !'])]);
    repairRunJob(repairJob($key));
    $fake->assertCallCount(1);
    expect(TranslationRepair::query()->exists())->toBeFalse()
        ->and(repairFrench($key))->toBe($original.' !')
        ->and(TranslationQaFinding::query()->sole()->id)->toBe($finding->id);
})->with([
    'unchanged' => '<b>Bonjour</b> {nom}, bon retour',
    'new error' => '<b>Bonjour {name}, bon retour',
    'another wrong variable' => '<b>Bonjour</b> {prenom}, bon retour',
    'empty' => '',
    'a different text' => '<b>Bonjour</b> {name}'.str_repeat(' blah', 60),
]);

test('with its own provider key the team pays the provider and no credit', function (): void {
    $resolver = Mockery::mock(AiCredentialResolver::class);
    $resolver->shouldReceive('forTeam')->andReturn(new AiProviderCredentials('openai', AiCredentialSource::Team, 'sk-team', $this->team->id));
    app()->instance(AiCredentialResolver::class, $resolver);
    $key = repairKey();
    repairDeferred($key);
    Prism::fake([repairCorrection(REPAIR_FIXED)]);
    repairProcess();

    $record = repairRecords()->sole();
    expect(repairFrench($key))->toBe(REPAIR_FIXED)
        ->and($record->credential_source)->toBe(AiCredentialSource::Team)
        ->and($record->billed_usd_micros)->toBe(0)
        ->and(CreditHold::query()->count())->toBe(0)
        ->and(app(CreditLedger::class)->availableUsdMicros($this->team))->toBe($this->credit);
});

test('without credit the original is stored with its finding and nothing is sent', function (): void {
    repairWithoutCredit();
    $key = repairKey();
    repairDeferred($key);
    $fake = Prism::fake([]);
    repairProcess();

    $fake->assertCallCount(0);
    expect(repairFrench($key))->toBe(REPAIR_BROKEN)
        ->and(TranslationQaFinding::query()->sole()->repair_attempted_at)->toBeNull()
        ->and(repairRecords())->toBeEmpty()
        ->and(TranslationRepair::query()->exists())->toBeFalse();
});

test('a correction that fails is not tried again and the original is stored', function (string $errorCode, Closure $response): void {
    $key = repairKey();
    $sent = 0;
    Http::fake(function () use (&$sent, $response) {
        return ++$sent > 1 ? $response() : Http::response([
            'id' => 'resp_1',
            'model' => 'gpt-6.1-terra',
            'status' => 'completed',
            'output' => [['type' => 'message', 'id' => 'msg_1', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => json_encode(['translated_value' => REPAIR_BROKEN])]]]],
            'usage' => ['input_tokens' => 1000, 'output_tokens' => 100],
        ]);
    });
    repairRunJob(repairJob($key));
    repairProcess();

    expect(repairProcess())->toBeFalse()
        ->and($sent)->toBe(2)
        ->and(repairFrench($key))->toBe(REPAIR_BROKEN)
        ->and(TranslationQaFinding::query()->count())->toBe(1)
        ->and(repairRecords()->sole()->only(['status', 'error_code']))->toBe(['status' => AiUsageStatus::Failed, 'error_code' => $errorCode])
        ->and(CreditHold::query()->where('status', CreditHoldStatus::Held)->count())->toBe(0)
        ->and($this->locks->calls)->toContain("release:{$key->id}");
})->with([
    'timeout' => ['provider_error', fn () => throw new ConnectionException('cURL error 28: Operation timed out')],
    'server error' => ['http_500', fn () => Http::response(['error' => ['message' => 'down']], 500)],
    'client error' => ['http_400', fn () => Http::response(['error' => ['message' => 'bad']], 400)],
    'rate limit' => ['rate_limited', fn () => Http::response(['error' => ['message' => 'slow down']], 429)],
]);

test('a worker that died after the paid response leads to no second request or charge', function (): void {
    $key = repairKey();
    repairDeferred($key);
    $crash = true;
    TranslationValue::creating(function () use (&$crash): void {
        if ($crash) {
            throw new Error('worker killed');
        }
    });
    Prism::fake([repairCorrection(REPAIR_FIXED)]);
    repairProcess();
    expect(repairFrench($key))->toBeNull()->and(repairProcess())->toBeFalse();

    $crash = false;
    Carbon::setTestNow(now()->addSeconds(TranslationRepairService::LOST_AFTER_SECONDS + 1));
    $fake = Prism::fake([]);
    repairProcess();

    $fake->assertCallCount(0);
    expect(repairFrench($key))->toBe(REPAIR_FIXED)
        ->and(repairRecords())->toHaveCount(1)
        ->and(CreditHold::query()->where('charged_usd_micros', '>', 0)->count())->toBe(2)
        ->and(AiTranslationOutput::query()->count())->toBe(0);
});

test('a worker that died without a response leads to the original, no charge and no second request', function (): void {
    $key = repairKey();
    repairDeferred($key)->update(['requested_at' => now()]);
    expect(repairProcess())->toBeFalse();

    Carbon::setTestNow(now()->addSeconds(TranslationRepairService::LOST_AFTER_SECONDS + 1));
    $fake = Prism::fake([]);
    repairProcess();

    $fake->assertCallCount(0);
    expect(repairFrench($key))->toBe(REPAIR_BROKEN)
        ->and(repairRecords()->sole()->only(['status', 'error_code', 'billed_usd_micros']))->toBe(['status' => AiUsageStatus::Failed, 'error_code' => 'response_lost', 'billed_usd_micros' => 0]);
});

test('a translation that cannot be stored does not stop the others', function (): void {
    $stuck = repairKey();
    $other = repairKey('Bye {name}');
    repairDeferred($stuck);
    repairDeferred($other, ['translated_value' => 'Salut {nom}']);
    TranslationValue::creating(function (TranslationValue $value) use ($stuck): void {
        if ($value->translation_key_id === $stuck->id) {
            throw new RuntimeException('Storage failure');
        }
    });
    Prism::fake([repairCorrection(REPAIR_FIXED), repairCorrection('Salut {name}')]);
    app()->call([new RepairTranslationsJob, 'handle']);

    expect(repairFrench($other))->toBe('Salut {name}')
        ->and(TranslationRepair::query()->sole()->translation_key_id)->toBe($stuck->id);
    Queue::assertPushed(RepairTranslationsJob::class, fn (RepairTranslationsJob $job): bool => $job->delay > TranslationRepairService::LOST_AFTER_SECONDS);
});

test('an edit by a person wins over a waiting correction', function (bool $duringRequest): void {
    $key = repairKey();
    repairDeferred($key);
    $edit = fn () => repairWrite($key, 'fr', null, 'Salut {name}');

    if ($duringRequest) {
        AiUsageRecord::created(fn () => $edit());
    } else {
        $edit();
    }

    $fake = Prism::fake([repairCorrection(REPAIR_FIXED)]);
    repairProcess();

    $fake->assertCallCount((int) $duringRequest);
    expect(repairFrench($key))->toBe('Salut {name}')
        ->and(TranslationValue::query()->where('language_code', language_token('fr'))->count())->toBe(1)
        ->and(TranslationRepair::query()->exists())->toBeFalse()
        ->and($this->locks->calls)->toContain("release:{$key->id}");
})->with([false, true]);

test('no correction is paid for an outdated source text, which is translated again', function (): void {
    $key = repairKey();
    repairDeferred($key);
    repairWrite($key, 'en', 0, 'Hi {name}');
    $fake = Prism::fake([]);
    repairProcess();

    $fake->assertCallCount(0);
    expect(repairFrench($key))->toBe(REPAIR_BROKEN);
    Queue::assertPushed(BatchTranslateTranslationKeysJob::class, 1);
});

test('the question asked with a translation is kept until the translation is stored', function (): void {
    $key = repairKey('Book {name}');
    repairDeferred($key, ['translated_value' => 'Livre {nom}', 'question' => [
        'term' => 'book',
        'text' => 'What does "book" mean here?',
        'answers' => [
            ['meaning' => 'To reserve something', 'translated_value' => 'Réserver {name}', 'likelihood' => 50],
            ['meaning' => 'A book to read', 'translated_value' => 'Livre {name}', 'likelihood' => 50],
        ],
    ]]);
    expect(TranslationQuestion::query()->count())->toBe(0);

    Prism::fake([repairCorrection('Livre {name}')]);
    repairProcess();
    expect(repairFrench($key))->toBe('Livre {name}')
        ->and(TranslationQuestion::query()->sole()->term)->toBe('book');
});

test('a paid translation recovered after a crash gets its one correction', function (): void {
    $key = repairKey();
    $crash = true;
    TranslationRepair::creating(function () use (&$crash): void {
        if ($crash) {
            throw new Error('worker killed');
        }
    });
    $job = repairJob($key);
    Prism::fake([repairResponse(['translated_value' => REPAIR_BROKEN])]);
    try {
        repairRunJob($job);
    } catch (Throwable) {
        // The queue retries the job.
    }
    expect(AiTranslationOutput::query()->whereNotNull('response')->count())->toBe(1);

    $crash = false;
    $fake = Prism::fake([repairCorrection(REPAIR_FIXED)]);
    repairRunJob(unserialize(serialize($job)));
    repairRunJob(unserialize(serialize($job)));
    $fake->assertCallCount(0);
    expect(TranslationRepair::query()->count())->toBe(1);

    repairProcess();
    $fake->assertCallCount(1);
    expect(repairFrench($key))->toBe(REPAIR_FIXED)
        ->and(AiUsageRecord::query()->count())->toBe(2);
});

test('a waiting translation is not translated again by another job', function (): void {
    $key = repairKey();
    repairDeferred($key);
    $fake = Prism::fake([]);
    repairRunJob(repairJob($key));

    $fake->assertCallCount(0);
    expect(TranslationRepair::query()->count())->toBe(1);
});

test('at most the configured number of corrections run at a time', function (): void {
    config()->set('ai_translation.repair.max_concurrent', 2);
    $keys = [repairKey(), repairKey(), repairKey()];
    array_map(fn (TranslationKey $key) => repairDeferred($key), $keys);
    $slots = array_map(fn (int $number) => Cache::lock("translation-repair-slot:{$number}", 60), [1, 2]);
    array_map(fn ($slot) => $slot->get(), $slots);

    $fake = Prism::fake(array_fill(0, 3, repairCorrection(REPAIR_FIXED)));
    app()->call([new RepairTranslationsJob, 'handle']);
    $fake->assertCallCount(0);

    $slots[0]->release();
    app()->call([new RepairTranslationsJob, 'handle']);
    $fake->assertCallCount(3);
    expect(TranslationRepair::query()->exists())->toBeFalse();
});

test('a project whose corrections keep resolving nothing gets no more of them for a day', function (): void {
    for ($attempt = 0; $attempt < 10; $attempt++) {
        repairDeferred(repairKey());
        $fake = Prism::fake([repairCorrection(REPAIR_BROKEN)]);
        repairProcess();
        $fake->assertCallCount(1);
    }

    $paused = repairKey();
    repairDeferred($paused);
    $fake = Prism::fake([]);
    repairProcess();
    $fake->assertCallCount(0);
    expect(repairFrench($paused))->toBe(REPAIR_BROKEN);

    Carbon::setTestNow(now()->addDay()->addMinute());
    repairDeferred(repairKey());
    $fake = Prism::fake([repairCorrection(REPAIR_FIXED)]);
    repairProcess();
    $fake->assertCallCount(1);
});

test('an uncertain finding is stored without a paid correction', function (): void {
    $key = repairKey('Save 20 files');
    $fake = Prism::fake([repairResponse(['translated_value' => 'Enregistrer 30 fichiers'])]);
    repairRunJob(repairJob($key));

    $fake->assertCallCount(1);
    expect(repairFrench($key))->toBe('Enregistrer 30 fichiers')
        ->and(TranslationQaFinding::query()->count())->toBeGreaterThan(0)
        ->and(TranslationRepair::query()->exists())->toBeFalse();
});

test('texts by people are never corrected', function (): void {
    $user = User::factory()->withTeam($this->team)->create();
    $key = repairKey();
    $fake = Prism::fake([]);
    $this->actingAs($user, 'sanctum')->postJson("/api/teams/{$this->team->slug}/projects/{$this->project->slug}/translations/{$key->public_id}/values", [
        'translations' => [['language_code' => language_token('fr'), 'value' => REPAIR_BROKEN, 'expected_version' => 0]],
    ])->assertOk()->assertJsonPath('data.translations.1.qa_findings.0.check', 'changed_variable');

    $fake->assertCallCount(0);
    expect(repairFrench($key))->toBe(REPAIR_BROKEN)
        ->and(TranslationRepair::query()->exists())->toBeFalse();
    Queue::assertNotPushed(RepairTranslationsJob::class);
});

test('in a batch only the broken results wait, and a replayed poll defers and charges nothing twice', function (): void {
    $broken = repairKey();
    $fine = repairKey('Bye {name}');
    $customIds = [];
    Http::fake(function (Request $request) use (&$customIds) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);

        if ($path === '/v1/files') {
            $lines = explode("\n", trim((string) collect($request->data())->firstWhere('name', 'file')['contents']));
            $customIds = array_map(fn (string $line): string => json_decode($line, true)['custom_id'], $lines);

            return Http::response(['id' => 'file-in']);
        }

        return match (true) {
            $request->method() === 'DELETE' => Http::response([]),
            $path === '/v1/batches' => Http::response(['id' => 'batch_1', 'status' => 'validating']),
            $path === '/v1/batches/batch_1' => Http::response(['id' => 'batch_1', 'status' => 'completed', 'input_file_id' => 'file-in', 'output_file_id' => 'file-out']),
            $path === '/v1/files/file-out/content' => Http::response(implode("\n", array_map(fn (string $id, string $text): string => (string) json_encode([
                'custom_id' => $id,
                'response' => ['status_code' => 200, 'body' => [
                    'id' => 'resp_'.$text[0],
                    'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => json_encode(['translated_value' => $text])]]]],
                    'usage' => ['input_tokens' => 1000, 'output_tokens' => 100],
                ]],
                'error' => null,
            ]), $customIds, [REPAIR_BROKEN, 'Salut {name}']))),
            default => Http::response(['error' => 'unexpected '.$path], 404),
        };
    });
    repairRunJob(new BatchTranslateTranslationKeysJob([$broken->id, $fine->id], language_token('fr'), language_token('en'), processingMode: AiProcessingMode::Batch));
    $batch = AiTranslationBatch::query()->sole();
    $stale = clone $batch;
    app(AiTranslationBatchService::class)->poll($batch);

    expect(repairFrench($fine))->toBe('Salut {name}')
        ->and(repairFrench($broken))->toBeNull()
        ->and(TranslationRepair::query()->sole()->translation_key_id)->toBe($broken->id);
    Queue::assertPushed(RepairTranslationsJob::class, 1);
    app(AiTranslationBatchService::class)->poll($stale);

    $fake = Prism::fake([repairCorrection(REPAIR_FIXED)]);
    repairProcess();
    app(AiTranslationBatchService::class)->poll($stale);
    $fake->assertCallCount(1);
    expect(repairFrench($broken))->toBe(REPAIR_FIXED)
        ->and(TranslationRepair::query()->exists())->toBeFalse()
        ->and(repairRecords()->sole()->processing_mode)->toBe(AiProcessingMode::Standard)
        ->and(CreditHold::query()->where('charged_usd_micros', '>', 0)->count())->toBe(3);
    Queue::assertNotPushed(BatchTranslateTranslationKeysJob::class);
});

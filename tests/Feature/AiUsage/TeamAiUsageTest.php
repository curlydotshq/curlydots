<?php

use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use App\Modules\AiUsage\Models\AiUsageRecord;
use App\Modules\Billing\Enums\CreditHoldStatus;
use App\Modules\Billing\Models\CreditHold;
use App\Modules\Translations\Models\TranslationKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

beforeEach(function () {
    Carbon::setTestNow('2026-12-15 12:00:00');
    $this->team = Team::factory()->create(['slug' => 'acme']);
    $this->member = User::factory()->create();
    $this->team->users()->attach($this->member->id, ['role' => 'member']);
    $this->project = Project::factory()->create(['team_id' => $this->team->id, 'name' => 'Web app']);
});

afterEach(fn () => Carbon::setTestNow());

test('members see this month\'s usage with list price and billed amount but never our provider cost', function () {
    $key = TranslationKey::factory()->create(['project_id' => $this->project->id, 'key' => 'home.title']);
    AiUsageRecord::factory()->batch()->create([
        'team_id' => $this->team->id, 'project_id' => $this->project->id, 'translation_key_id' => $key->id,
        'list_price_usd_micros' => 2000, 'billed_usd_micros' => 2200, 'input_tokens' => 100, 'output_tokens' => 40,
        'provider_cost_usd_micros' => 987_654,
    ]);
    AiUsageRecord::factory()->withTeamKey()->create(['team_id' => $this->team->id, 'list_price_usd_micros' => 5000, 'input_tokens' => 10, 'output_tokens' => 5]);
    AiUsageRecord::factory()->failed()->create(['team_id' => $this->team->id, 'input_tokens' => 1]);
    AiUsageRecord::factory()->create(['team_id' => $this->team->id, 'created_at' => '2026-11-30 23:59:59']);
    AiUsageRecord::factory()->create(['billed_usd_micros' => 999_999]);

    $response = $this->actingAs($this->member)->getJson('/api/teams/acme/usage')
        ->assertOk()
        ->assertJsonPath('month', '2026-12')
        ->assertJsonPath('markup_percent', 15)
        ->assertJsonPath('totals', [
            'requests' => 3,
            'failed_requests' => 1,
            'team_key_requests' => 1,
            'input_tokens' => 111,
            'output_tokens' => 45,
            'list_price_usd_micros' => 7000,
            'billed_usd_micros' => 2200,
            'charged_usd_micros' => null,
        ])
        ->assertJsonCount(3, 'records')
        ->assertJsonPath('last_page', 1);

    $batch = collect($response->json('records'))->firstWhere('processing_mode', 'batch');
    expect($batch)->toMatchArray([
        'project_name' => 'Web app',
        'translation_key' => 'home.title',
        'credential_source' => 'platform',
        'list_price_usd_micros' => 2000,
        'billed_usd_micros' => 2200,
    ]);
    expect(collect($response->json('records'))->firstWhere('credential_source', 'team'))
        ->toMatchArray(['list_price_usd_micros' => 5000, 'billed_usd_micros' => 0]);

    expect($response->getContent())->not->toContain('provider_cost')->not->toContain('987654');
});

test('usage can be read for an earlier month and is paginated', function () {
    AiUsageRecord::factory()->withTeamKey()->count(30)->create(['team_id' => $this->team->id, 'created_at' => '2026-11-10 08:00:00']);

    $this->actingAs($this->member)->getJson('/api/teams/acme/usage?month=2026-11&page=2')
        ->assertOk()
        ->assertJsonPath('month', '2026-11')
        ->assertJsonPath('totals.requests', 30)
        ->assertJsonPath('page', 2)
        ->assertJsonPath('last_page', 2)
        ->assertJsonCount(5, 'records')
        ->assertJsonPath('models.0', [
            'provider' => 'openai', 'model' => 'gpt-6.1-terra', 'requests' => 30, 'input_tokens' => 36000,
            'output_tokens' => 12000, 'list_price_usd_micros' => 96000, 'billed_usd_micros' => 0, 'charged_usd_micros' => null,
        ]);
});

test('requests can be filtered by status and project while the totals keep the whole month', function () {
    $other = Project::factory()->create(['team_id' => $this->team->id, 'slug' => '0']);
    $record = fn (Project $project, string $createdAt, bool $failed = false): int => AiUsageRecord::factory()
        ->when($failed, fn ($factory) => $factory->failed())
        ->create(['team_id' => $this->team->id, 'project_id' => $project->id, 'created_at' => $createdAt])->id;
    $early = $record($this->project, '2026-12-01 00:00:00');
    $failed = $record($this->project, '2026-12-05 23:59:59', failed: true);
    $late = $record($other, '2026-12-06 00:00:00');

    $listed = function (array $filters): array {
        $response = $this->actingAs($this->member)->getJson('/api/teams/acme/usage?'.http_build_query($filters))
            ->assertOk()
            ->assertJsonPath('totals.requests', 3);

        return array_column($response->json('records'), 'id');
    };

    expect($listed([]))->toBe([$late, $failed, $early])
        ->and($listed(['status' => 'failed']))->toBe([$failed])
        ->and($listed(['status' => 'succeeded']))->toBe([$late, $early])
        ->and($listed(['project' => $other->slug]))->toBe([$late])
        ->and($listed(['project' => $this->project->slug, 'status' => 'succeeded']))->toBe([$early])
        ->and($listed(['project' => $other->slug, 'status' => 'failed']))->toBe([]);
});

test('request filters must be valid and name a project of the team', function (array $filters, string $field) {
    Project::factory()->create(['slug' => 'foreign']);

    $this->actingAs($this->member)->getJson('/api/teams/acme/usage?'.http_build_query($filters))
        ->assertUnprocessable()
        ->assertJsonValidationErrorFor($field);
})->with([
    'unknown status' => [['status' => 'pending'], 'status'],
    'another team\'s project' => [['project' => 'foreign'], 'project'],
]);

test('usage is private to the team and validates the month', function () {
    $outsider = User::factory()->create();

    $this->actingAs($outsider)->getJson('/api/teams/acme/usage')->assertForbidden();
    $this->actingAs($this->member)->getJson('/api/teams/acme/usage?month=2026-13')->assertUnprocessable();
});

test('with billing, each request shows the credit it used', function () {
    config()->set('billing.enabled', true);
    $capped = AiUsageRecord::factory()->create(['team_id' => $this->team->id, 'list_price_usd_micros' => 2_500_000, 'billed_usd_micros' => 2_750_000]);
    CreditHold::query()->create([
        'team_id' => $this->team->id, 'key' => 'standard:capped', 'amount_usd_micros' => 2_200_000, 'status' => CreditHoldStatus::Settled,
        'expires_at' => now(), 'ai_usage_record_id' => $capped->id, 'charged_usd_micros' => 2_200_000,
    ]);
    $unsettled = AiUsageRecord::factory()->create(['team_id' => $this->team->id, 'list_price_usd_micros' => 1_000_000, 'billed_usd_micros' => 1_100_000]);

    $response = $this->actingAs($this->member)->getJson('/api/teams/acme/usage')
        ->assertOk()
        ->assertJsonPath('totals.charged_usd_micros', 3_300_000);

    expect(collect($response->json('records'))->pluck('charged_usd_micros', 'id')->all())->toEqual([$capped->id => 2_200_000, $unsettled->id => 1_100_000]);
});

test('usage includes daily chart entries and per-project summaries for the month', function () {
    config()->set('billing.enabled', true);
    $otherProject = Project::factory()->create(['team_id' => $this->team->id, 'name' => 'Mobile app', 'slug' => 'mobile']);

    AiUsageRecord::factory()->create([
        'team_id' => $this->team->id,
        'project_id' => $this->project->id,
        'billed_usd_micros' => 4000,
        'list_price_usd_micros' => 3500,
        'input_tokens' => 200,
        'output_tokens' => 80,
        'created_at' => '2026-12-03 10:00:00',
    ]);
    AiUsageRecord::factory()->failed()->create([
        'team_id' => $this->team->id,
        'project_id' => $otherProject->id,
        'billed_usd_micros' => 0,
        'created_at' => '2026-12-03 11:00:00',
    ]);

    $response = $this->actingAs($this->member)->getJson('/api/teams/acme/usage')
        ->assertOk()
        ->assertJsonCount(31, 'daily')
        ->assertJsonCount(2, 'projects');

    $dec3 = collect($response->json('daily'))->firstWhere('date', '2026-12-03');
    expect($dec3)->toMatchArray([
        'date' => '2026-12-03',
        'requests' => 2,
        'failed_requests' => 1,
        'billed_usd_micros' => 4000,
        'charged_usd_micros' => 4000,
    ]);

    expect($response->json('projects.0'))->toMatchArray([
        'project_id' => $this->project->id,
        'project_name' => 'Web app',
        'project_slug' => $this->project->slug,
        'requests' => 1,
        'failed_requests' => 0,
        'charged_usd_micros' => 4000,
    ]);
    expect($response->getContent())->not->toContain('provider_cost');
});

test('the provider and model are only named for requests on the team\'s own key', function () {
    AiUsageRecord::factory()->create(['team_id' => $this->team->id, 'provider' => 'anthropic', 'model' => 'hosted-secret-model']);
    AiUsageRecord::factory()->withTeamKey()->create(['team_id' => $this->team->id, 'provider' => 'openai', 'model' => 'own-key-model']);

    $response = $this->actingAs($this->member)->getJson('/api/teams/acme/usage')
        ->assertOk()
        ->assertJsonPath('totals.requests', 2)
        ->assertJsonCount(1, 'models')
        ->assertJsonPath('models.0.model', 'own-key-model');

    $records = collect($response->json('records'))->keyBy('credential_source');
    expect($records['platform'])->toMatchArray(['provider' => null, 'model' => null])
        ->and($records['team'])->toMatchArray(['provider' => 'openai', 'model' => 'own-key-model'])
        ->and($response->getContent())->not->toContain('hosted-secret-model')->not->toContain('anthropic');
});

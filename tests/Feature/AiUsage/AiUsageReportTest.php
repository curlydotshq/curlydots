<?php

use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use App\Modules\AiUsage\Enums\AiUsageFeature;
use App\Modules\AiUsage\Models\AiUsageRecord;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/**
 * Two teams over 2026-12-01..10 with standard, batch, failed, team-key, and benchmark
 * rows, plus one row just before the period that the report must ignore.
 *
 * @return array{acme: Team, beta: Team, website: Project, app: Project}
 */
function seedAiUsageLedger(): array
{
    $acme = Team::factory()->create(['name' => 'Acme']);
    $beta = Team::factory()->create(['name' => 'Beta']);
    $website = Project::factory()->create(['team_id' => $acme->id, 'name' => 'Website']);
    $app = Project::factory()->create(['team_id' => $acme->id, 'name' => 'App']);

    $money = fn (int $list, int $cost, int $billed): array => [
        'list_price_usd_micros' => $list,
        'provider_cost_usd_micros' => $cost,
        'billed_usd_micros' => $billed,
    ];

    AiUsageRecord::factory()->count(2)->create([
        'team_id' => $acme->id, 'project_id' => $website->id, 'created_at' => '2026-12-02 10:00:00',
        'input_tokens' => 1000, 'output_tokens' => 200, ...$money(10_000, 10_000, 11_000),
    ]);
    AiUsageRecord::factory()->batch()->count(3)->create([
        'team_id' => $acme->id, 'project_id' => $website->id, 'created_at' => '2026-12-05 08:00:00',
        ...$money(20_000, 10_000, 22_000),
    ]);
    AiUsageRecord::factory()->failed()->create([
        'team_id' => $acme->id, 'project_id' => $app->id, 'created_at' => '2026-12-05 09:00:00',
        'provider' => 'anthropic', 'model' => 'claude-x',
    ]);
    AiUsageRecord::factory()->create([
        'team_id' => $acme->id, 'feature' => AiUsageFeature::Benchmark, 'created_at' => '2026-12-10 23:30:00',
        ...$money(7_000, 7_000, 0),
    ]);
    AiUsageRecord::factory()->withTeamKey()->create([
        'team_id' => $beta->id, 'created_at' => '2026-12-09 12:00:00', ...$money(5_000, 0, 0),
    ]);
    AiUsageRecord::factory()->batch()->create([
        'team_id' => $beta->id, 'created_at' => '2026-12-09 13:00:00', ...$money(40_000, 20_000, 44_000),
    ]);
    AiUsageRecord::factory()->create([
        'team_id' => $beta->id, 'created_at' => '2026-11-30 23:59:59', ...$money(999_000, 999_000, 999_000),
    ]);

    return ['acme' => $acme, 'beta' => $beta, 'website' => $website, 'app' => $app];
}

test('OpenAI reconciliation compares only synced days on our project across all features', function () {
    $this->travelTo('2026-12-11');
    config(['ai_usage.openai_project_id' => 'proj_ours']);
    seedAiUsageLedger();
    DB::table('open_ai_daily_costs')->insert([
        ['day' => '2026-12-02', 'project_id' => 'proj_ours', 'cost_usd_micros' => 18_000],
        ['day' => '2026-12-05', 'project_id' => 'other', 'cost_usd_micros' => 999_000],
        ['day' => '2026-12-10', 'project_id' => 'proj_ours', 'cost_usd_micros' => 8_000],
    ]);
    $url = '/api/admin/ai-usage?from=2026-12-01&to=2026-12-10';
    $this->actingAs(User::factory()->superadmin()->create(), 'sanctum')->getJson($url)->assertOk()
        ->assertJsonPath('totals.batch_savings_usd_micros', 50_000)
        ->assertJsonPath('openai_reconciliation.days', 2)
        ->assertJsonPath('openai_reconciliation.estimated_usd_micros', 27_000)
        ->assertJsonPath('openai_reconciliation.reported_usd_micros', 26_000)
        ->assertJsonPath('openai_reconciliation.difference_usd_micros', -1000)
        ->assertJsonPath('openai_reconciliation.margin_usd_micros', -4000);
    $this->getJson($url.'&feature=translation')->assertOk()->assertJsonPath('openai_reconciliation', null);
});

test('the report sums the period by team, project, model, and failure', function () {
    ['acme' => $acme, 'beta' => $beta, 'website' => $website, 'app' => $app] = seedAiUsageLedger();

    $response = $this->actingAs(User::factory()->superadmin()->create(), 'sanctum')
        ->getJson('/api/admin/ai-usage?from=2026-12-01&to=2026-12-10')
        ->assertOk();

    expect($response->json('totals'))->toMatchArray([
        'requests' => 9,
        'failed_requests' => 1,
        'platform_requests' => 8,
        'batch_requests' => 4,
        'team_key_requests' => 1,
        'list_price_usd_micros' => 127_000,
        'batch_list_price_usd_micros' => 100_000,
        'provider_cost_usd_micros' => 77_000,
        'billed_usd_micros' => 132_000,
        'margin_usd_micros' => 55_000,
        'team_key_list_price_usd_micros' => 5_000,
    ]);

    $teams = $response->json('teams');
    expect(array_column($teams, 'team_name'))->toBe(['Acme', 'Beta'])
        ->and($teams[0])->toMatchArray(['team_id' => $acme->id, 'requests' => 7, 'billed_usd_micros' => 88_000, 'margin_usd_micros' => 31_000])
        ->and(array_column($teams[0]['projects'], 'project_name'))->toBe(['Website', null, 'App'])
        ->and($teams[0]['projects'][0])->toMatchArray(['project_id' => $website->id, 'requests' => 5, 'input_tokens' => 2000 + 3 * 1200])
        ->and($teams[0]['projects'][2])->toMatchArray(['project_id' => $app->id, 'failed_requests' => 1])
        ->and($teams[1])->toMatchArray(['team_id' => $beta->id, 'team_key_requests' => 1, 'team_key_list_price_usd_micros' => 5_000, 'billed_usd_micros' => 44_000]);

    expect($response->json('models'))->toHaveCount(2)
        ->and($response->json('models.0'))->toMatchArray(['provider' => 'openai', 'requests' => 8, 'batch_requests' => 4])
        ->and($response->json('failures'))->toHaveCount(1)
        ->and($response->json('failures.0'))->toMatchArray(['provider' => 'anthropic', 'model' => 'claude-x', 'error_code' => 'provider_error', 'requests' => 1]);

    $daily = collect($response->json('daily'))->keyBy('date');
    expect($daily)->toHaveCount(10)
        ->and($daily->keys()->first())->toBe('2026-12-01')
        ->and($daily['2026-12-01']['requests'])->toBe(0)
        ->and($daily['2026-12-02']['requests'])->toBe(2)
        ->and($daily['2026-12-05']['billed_usd_micros'])->toBe(66_000)
        ->and($daily['2026-12-10']['provider_cost_usd_micros'])->toBe(7_000);
});

test('the report can be limited to one feature', function () {
    seedAiUsageLedger();

    $response = $this->actingAs(User::factory()->superadmin()->create(), 'sanctum')
        ->getJson('/api/admin/ai-usage?from=2026-12-01&to=2026-12-10&feature=translation')
        ->assertOk();

    expect($response->json('totals'))->toMatchArray([
        'requests' => 8,
        'list_price_usd_micros' => 120_000,
        'provider_cost_usd_micros' => 70_000,
        'margin_usd_micros' => 62_000,
    ])->and(array_column($response->json('teams.0.projects'), 'project_name'))->toBe(['Website', 'App']);
});

test('the report defaults to the last 30 days', function () {
    Carbon::setTestNow('2026-12-21 15:00:00');

    $response = $this->actingAs(User::factory()->superadmin()->create(), 'sanctum')
        ->getJson('/api/admin/ai-usage')
        ->assertOk()
        ->assertJsonPath('from', '2026-11-22')
        ->assertJsonPath('to', '2026-12-21')
        ->assertJsonPath('markup_percent', 15)
        ->assertJsonPath('totals.requests', 0)
        ->assertJsonPath('teams', []);

    expect($response->json('daily'))->toHaveCount(30);
});

test('only superadmins can read the report', function () {
    $this->getJson('/api/admin/ai-usage')->assertUnauthorized();

    $owner = User::factory()->asTeamOwner()->create();
    $this->actingAs($owner, 'sanctum')->getJson('/api/admin/ai-usage')->assertForbidden();
});

test('the report rejects reversed, overlong, and malformed periods', function (string $query) {
    $this->actingAs(User::factory()->superadmin()->create(), 'sanctum')
        ->getJson("/api/admin/ai-usage?{$query}")
        ->assertUnprocessable();
})->with([
    'reversed' => 'from=2026-12-10&to=2026-12-01',
    'from after default end' => 'from=2099-01-01',
    'longer than a year' => 'from=2025-01-01&to=2026-12-01',
    'not a date' => 'from=yesterday',
    'unknown feature' => 'feature=chat',
]);

<?php

use App\Models\Project;
use App\Models\ProjectSetting;
use App\Models\Team;
use App\Models\User;
use App\Modules\AiUsage\Contracts\AiSpendGate;
use App\Modules\AiUsage\Models\AiUsageRecord;
use App\Modules\Billing\Models\CreditHold;
use App\Modules\Billing\Services\CreditBalanceSpendGate;
use App\Modules\Billing\Services\CreditLedger;
use App\Modules\Projects\Enums\ProjectSettingKey;
use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Models\TranslationValue;
use App\Modules\Translations\Services\ActiveTranslationTracker;
use App\Modules\Translations\Services\AiTranslationBlockNotice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Carbon::setTestNow(Carbon::parse('2026-02-06 12:00:00'));
});

afterEach(function (): void {
    Carbon::setTestNow();
});

/**
 * @param  array<string, string>  $overrides
 * @param  list<string>  $omitKeys
 */
function dashboardCreateProjectSettings(Project $project, array $overrides = [], array $omitKeys = []): void
{
    $defaults = [
        ProjectSettingKey::DefaultLanguage->value => 'en',
        ProjectSettingKey::TranslatedLanguages->value => json_encode(['de'], JSON_THROW_ON_ERROR),
        ProjectSettingKey::TargetLanguageRules->value => json_encode(['de' => 'Use formal tone.'], JSON_THROW_ON_ERROR),
        ProjectSettingKey::TranslationRules->value => 'Keep placeholders intact.',
        ProjectSettingKey::TranslationContext->value => 'Admin dashboard UI copy.',
        ProjectSettingKey::CdnOutputFormat->value => 'json',
    ];

    $settings = array_merge($defaults, $overrides);

    foreach ($settings as $key => $value) {
        if (in_array($key, $omitKeys, true)) {
            continue;
        }

        ProjectSetting::factory()
            ->for($project)
            ->setting($key, $value)
            ->create();
    }
}

function dashboardCreateTranslationValue(Project $project, string $languageCode, string $value, Carbon $createdAt): void
{
    $translationKey = TranslationKey::factory()->create([
        'project_id' => $project->id,
    ]);

    TranslationValue::factory()->create([
        'translation_key_id' => $translationKey->id,
        'language_code' => $languageCode,
        'translation_value' => $value,
        'created_at' => $createdAt,
        'updated_at' => $createdAt,
    ]);
}

test('dashboard endpoint requires authentication', function (): void {
    $response = $this->getJson('/api/dashboard');

    $response->assertUnauthorized();
});

test('dashboard data only includes projects where the user is a team member', function (): void {
    $user = User::factory()->create();

    $memberTeam = Team::factory()->create([
        'slug' => 'member-team',
    ]);
    $memberTeam->users()->attach($user->id, ['role' => 'member']);

    $memberProject = Project::factory()->create([
        'team_id' => $memberTeam->id,
        'name' => 'Member Project',
        'slug' => 'member-project',
    ]);
    dashboardCreateProjectSettings($memberProject);

    $otherTeam = Team::factory()->create([
        'slug' => 'other-team',
    ]);
    $otherProject = Project::factory()->create([
        'team_id' => $otherTeam->id,
        'name' => 'Other Project',
        'slug' => 'other-project',
    ]);
    dashboardCreateProjectSettings($otherProject);

    dashboardCreateTranslationValue($memberProject, 'en', 'Hello', now()->subDay());
    dashboardCreateTranslationValue($memberProject, 'de', 'Hallo', now()->subDay());
    dashboardCreateTranslationValue($otherProject, 'en', 'Hidden', now()->subDay());

    $response = $this->actingAs($user, 'sanctum')->getJson('/api/dashboard');

    $response->assertOk();
    $response->assertJsonPath('needs_setup.projects_total', 1);
    $response->assertJsonPath('chart.series.0.project_slug', 'member-project');

    $series = $response->json('chart.series');
    expect($series)->toHaveCount(1);
    expect(array_sum($series[0]['values']))->toBe(2);
});

test('dashboard tells a team why its AI translations did not start', function (): void {
    $user = User::factory()->create();
    $blockedTeam = Team::factory()->create();
    $healthyTeam = Team::factory()->create();
    foreach ([$blockedTeam, $healthyTeam] as $team) {
        $team->users()->attach($user->id, ['role' => 'member']);
    }
    $blocked = Project::factory()->create(['team_id' => $blockedTeam->id, 'name' => 'A blocked']);
    $healthy = Project::factory()->create(['team_id' => $healthyTeam->id, 'name' => 'B healthy']);
    dashboardCreateProjectSettings($blocked);
    dashboardCreateProjectSettings($healthy);
    app(AiTranslationBlockNotice::class)->block($blockedTeam->id, AiTranslationBlockNotice::MODEL_NOT_PRICED);

    $projects = collect($this->actingAs($user, 'sanctum')->getJson('/api/dashboard')->assertOk()->json('projects'))
        ->pluck('ai_translation_blocked_reason', 'project_name');

    expect($projects->all())->toBe(['A blocked' => 'model_not_priced', 'B healthy' => null]);
});

test('dashboard and billing call credit used up exactly when the balance is zero, whatever a job noted before', function (int $left, bool $held, ?string $reason): void {
    config(['billing.enabled' => true, 'billing.credits.starter_grant_usd_micros' => 5_000_000]);
    $team = Team::factory()->withVerifiedOwner()->create();
    $project = Project::factory()->create(['team_id' => $team->id]);
    dashboardCreateProjectSettings($project);
    if ($left < 5_000_000) {
        AiUsageRecord::factory()->create(['team_id' => $team->id, 'billed_usd_micros' => 5_000_000 - $left]);
    }
    if ($held) {
        CreditHold::query()->create(['team_id' => $team->id, 'key' => 'standard:a', 'provider' => 'openai', 'amount_usd_micros' => $left, 'max_cost_usd_micros' => $left, 'status' => 'held', 'expires_at' => now()->addHour()]);
        app(AiTranslationBlockNotice::class)->block($team->id, AiTranslationBlockNotice::WAITING);
    }

    $this->actingAs($team->users()->firstOrFail());
    $this->getJson('/api/dashboard')->assertOk()->assertJsonPath('projects.0.ai_translation_blocked_reason', $reason ?? ($held ? 'waiting_for_running' : null));
    $this->getJson("/api/teams/{$team->slug}/billing")->assertOk()
        ->assertJsonPath('credit_balance_usd_micros', $left)
        ->assertJsonPath('ai_paused_reason', $reason)
        ->assertJsonPath('ai_requests_running', $held);
})->with([
    'three cents left' => [30_000, false, null],
    'everything held' => [5_000_000, true, null],
    'nothing left' => [0, false, 'insufficient_credit'],
]);

test('dashboard chart returns 14 day project series and excludes older values', function (): void {
    $user = User::factory()->create();
    $team = Team::factory()->create([
        'slug' => 'team-alpha',
    ]);
    $team->users()->attach($user->id, ['role' => 'owner']);

    $projectA = Project::factory()->create([
        'team_id' => $team->id,
        'name' => 'Alpha',
        'slug' => 'alpha',
    ]);
    $projectB = Project::factory()->create([
        'team_id' => $team->id,
        'name' => 'Beta',
        'slug' => 'beta',
    ]);
    dashboardCreateProjectSettings($projectA);
    dashboardCreateProjectSettings($projectB);

    dashboardCreateTranslationValue($projectA, 'en', 'Alpha start 1', now()->subDays(13)->setTime(8, 0));
    dashboardCreateTranslationValue($projectA, 'de', 'Alpha start 2', now()->subDays(13)->setTime(9, 0));
    dashboardCreateTranslationValue($projectA, 'en', 'Alpha recent', now()->subDay()->setTime(10, 0));
    dashboardCreateTranslationValue($projectA, 'en', 'Alpha old', now()->subDays(20)->setTime(10, 0));

    dashboardCreateTranslationValue($projectB, 'en', 'Beta today', now()->setTime(11, 0));

    $response = $this->actingAs($user, 'sanctum')->getJson('/api/dashboard');

    $response->assertOk();
    $response->assertJsonCount(14, 'chart.days');

    $days = $response->json('chart.days');
    expect($days[0])->toBe(now()->subDays(13)->toDateString());
    expect($days[13])->toBe(now()->toDateString());

    $seriesByProjectSlug = collect($response->json('chart.series'))->keyBy('project_slug');

    $alphaSeries = $seriesByProjectSlug->get('alpha');
    $betaSeries = $seriesByProjectSlug->get('beta');

    expect($alphaSeries)->not->toBeNull();
    expect($betaSeries)->not->toBeNull();

    $startIndex = array_search(now()->subDays(13)->toDateString(), $days, true);
    $yesterdayIndex = array_search(now()->subDay()->toDateString(), $days, true);
    $todayIndex = array_search(now()->toDateString(), $days, true);

    expect($startIndex)->not->toBeFalse();
    expect($yesterdayIndex)->not->toBeFalse();
    expect($todayIndex)->not->toBeFalse();

    expect($alphaSeries['values'][$startIndex])->toBe(2);
    expect($alphaSeries['values'][$yesterdayIndex])->toBe(1);
    expect(array_sum($alphaSeries['values']))->toBe(3);
    expect($betaSeries['values'][$todayIndex])->toBe(1);
    expect(array_sum($betaSeries['values']))->toBe(1);
});

test('dashboard needs setup cards detect configuration gaps and legacy misconfiguration', function (): void {
    $user = User::factory()->create();
    $team = Team::factory()->create([
        'slug' => 'team-settings',
    ]);
    $team->users()->attach($user->id, ['role' => 'owner']);

    $complete = Project::factory()->create([
        'team_id' => $team->id,
        'name' => 'Complete',
        'slug' => 'complete',
    ]);
    dashboardCreateProjectSettings($complete);

    $missingRules = Project::factory()->create([
        'team_id' => $team->id,
        'name' => 'Missing Rules',
        'slug' => 'missing-rules',
    ]);
    dashboardCreateProjectSettings($missingRules, [
        ProjectSettingKey::TranslationRules->value => '   ',
    ]);

    $missingContext = Project::factory()->create([
        'team_id' => $team->id,
        'name' => 'Missing Context',
        'slug' => 'missing-context',
    ]);
    dashboardCreateProjectSettings($missingContext, [
        ProjectSettingKey::TranslationContext->value => '',
    ]);

    $missingTargetRules = Project::factory()->create([
        'team_id' => $team->id,
        'name' => 'Missing Target Rules',
        'slug' => 'missing-target-rules',
    ]);
    dashboardCreateProjectSettings($missingTargetRules, [
        ProjectSettingKey::TargetLanguageRules->value => json_encode([], JSON_THROW_ON_ERROR),
    ]);

    $noTargetLanguages = Project::factory()->create([
        'team_id' => $team->id,
        'name' => 'No Target Languages',
        'slug' => 'no-target-languages',
    ]);
    dashboardCreateProjectSettings($noTargetLanguages, [
        ProjectSettingKey::TranslatedLanguages->value => json_encode(['en'], JSON_THROW_ON_ERROR),
        ProjectSettingKey::TargetLanguageRules->value => json_encode([], JSON_THROW_ON_ERROR),
    ]);

    $incompleteSettings = Project::factory()->create([
        'team_id' => $team->id,
        'name' => 'Incomplete',
        'slug' => 'incomplete',
    ]);
    dashboardCreateProjectSettings(
        $incompleteSettings,
        [],
        [ProjectSettingKey::CdnOutputFormat->value],
    );

    $response = $this->actingAs($user, 'sanctum')->getJson('/api/dashboard');

    $response->assertOk();
    $response->assertJsonPath('needs_setup.projects_total', 6);
    $response->assertJsonPath('needs_setup.projects_needing_setup', 4);

    $cardsByKey = collect($response->json('needs_setup.cards'))->keyBy('key');
    expect($cardsByKey->get('incomplete_settings')['count'])->toBe(1);
    expect($cardsByKey->get('incomplete_settings'))->not->toHaveKey('label');
    expect($cardsByKey->get('missing_translation_rules')['count'])->toBe(1);
    expect($cardsByKey->get('missing_translation_context')['count'])->toBe(1);
    expect($cardsByKey->has('missing_target_language_rules'))->toBeFalse();
    expect($cardsByKey->get('no_target_languages')['count'])->toBe(1);

    $projectsBySlug = collect($response->json('needs_setup.projects'))->keyBy('project_slug');

    expect($projectsBySlug->has('complete'))->toBeFalse();
    expect($projectsBySlug->has('missing-target-rules'))->toBeFalse();
    expect($projectsBySlug->get('missing-rules')['issues'])->toContain('missing_translation_rules');
    expect($projectsBySlug->get('missing-context')['issues'])->toContain('missing_translation_context');
    expect($projectsBySlug->get('no-target-languages')['issues'])->toContain('no_target_languages');
    expect($projectsBySlug->get('incomplete')['issues'])->toContain('incomplete_settings');
});

test('dashboard ranks active, missing, setup and healthy projects and counts distinct source keys', function (): void {
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'owner']);

    $projects = [];
    foreach (['Zulu', 'Alpha', 'Setup', 'One', 'Several', 'Working'] as $name) {
        $project = Project::factory()->for($team)->create(['name' => $name]);
        $projects[$name] = $project;
        dashboardCreateProjectSettings($project, match ($name) {
            'Setup' => ['translation_context' => '', 'translation_rules' => ''],
            'Several' => ['translated_languages' => json_encode(['en', 'de', 'fr', language_token('fr')], JSON_THROW_ON_ERROR)],
            default => [],
        });
    }

    dashboardCreateTranslationValue($projects['One'], 'en', 'First', now());
    dashboardCreateTranslationValue($projects['Several'], 'en', 'Second', now());
    dashboardCreateTranslationValue($projects['Several'], 'fr', 'No source', now());
    $key = TranslationKey::factory()->create(['project_id' => $projects['Several']->id]);
    foreach (['en', 'de'] as $language) {
        foreach ([1, 2] as $version) {
            TranslationValue::factory()->create([
                'translation_key_id' => $key->id,
                'language_code' => $language,
                'version' => $version,
            ]);
        }
    }

    $tracker = app(ActiveTranslationTracker::class);
    $id = $projects['Working']->id;
    $tracker->start($id, language_token('de'), 'first');
    $tracker->start($id, language_token('de'), 'second');
    $tracker->finish($id, language_token('de'), 'first');

    $response = $this->actingAs($user, 'sanctum')->getJson('/api/dashboard')->assertOk();
    expect(array_column($response->json('projects'), 'project_name'))
        ->toBe(['Working', 'Several', 'One', 'Setup', 'Alpha', 'Zulu']);

    $response->assertJsonPath('projects.0.is_translating', true)
        ->assertJsonPath('projects.0.languages.0.is_translating', true)
        ->assertJsonPath('projects.1.team_name', $team->name)
        ->assertJsonPath('projects.1.project_id', $projects['Several']->public_id)
        ->assertJsonPath('projects.1.total_keys', 2)
        ->assertJsonPath('projects.1.missing_translations', 3)
        ->assertJsonPath('projects.1.translated_languages', [language_token('de'), language_token('fr')])
        ->assertJsonPath('projects.1.languages.0.translated_keys', 1)
        ->assertJsonPath('projects.1.languages.0.missing_keys', 1)
        ->assertJsonPath('projects.1.languages.1.missing_keys', 2)
        ->assertJsonPath('projects.1.languages.1.is_translating', false)
        ->assertJsonPath('projects.3.needs_setup_issues', ['missing_translation_rules', 'missing_translation_context'])
        ->assertJsonPath('projects.4.needs_setup_issues', []);

    $this->travel(5)->minutes();
    expect($tracker->activeLanguages([$id => [language_token('de')]]))->toBe([]);
});

test('new texts and new credit count as starting for a minute, unless something keeps them from being translated', function (): void {
    Queue::fake();
    config()->set('billing.enabled', true);
    config()->set('billing.credits.starter_grant_usd_micros', 5_000_000);
    $this->app->bind(AiSpendGate::class, CreditBalanceSpendGate::class);
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->users()->attach($user->id, ['role' => 'owner']);
    $project = Project::factory()->for($team)->create();
    dashboardCreateProjectSettings($project, []);
    dashboardCreateTranslationValue($project, 'en', 'First', now());
    $isStarting = fn (): bool => $this->actingAs($user, 'sanctum')->getJson('/api/dashboard')->assertOk()->json('projects.0.is_starting');

    expect($isStarting())->toBeFalse();
    app(CreditLedger::class)->grantStarterCredit($team);
    expect($isStarting())->toBeTrue();

    app(AiTranslationBlockNotice::class)->block($team->id, AiTranslationBlockNotice::SPEND_PAUSED);
    expect($isStarting())->toBeFalse();
    app(AiTranslationBlockNotice::class)->clear($team->id);

    $this->travel(61)->seconds();
    expect($isStarting())->toBeFalse();
    dashboardCreateTranslationValue($project, 'en', 'Second', now());
    expect($isStarting())->toBeTrue();
});

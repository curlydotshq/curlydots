<?php

use App\Models\Team;
use App\Models\User;
use App\Modules\Benchmarks\Models\BenchmarkCase;
use App\Modules\Benchmarks\Models\BenchmarkDataset;
use App\Modules\Benchmarks\Models\BenchmarkPipeline;
use App\Modules\Benchmarks\Models\BenchmarkResult;
use App\Modules\Benchmarks\Models\BenchmarkRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Benchmarks\BenchmarkFixtures;

uses(RefreshDatabase::class);

beforeEach(function () {
    BenchmarkFixtures::configureProviders();
    Queue::fake();
    $this->fakeClient = BenchmarkFixtures::fakeClient();
});

/**
 * @return list<RoutingRoute>
 */
function benchmarkApiRoutes(): array
{
    return array_values(array_filter(
        Route::getRoutes()->getRoutes(),
        static fn (RoutingRoute $route): bool => str_starts_with($route->uri(), 'api/teams/{team}/benchmarks'),
    ));
}

/**
 * Resolves every benchmark API route to a concrete request against real resources of the team.
 *
 * @return list<array{method: string, url: string}>
 */
function benchmarkRequestsFor(Team $team): array
{
    $dataset = BenchmarkDataset::factory()->forTeam($team)->create();
    $case = BenchmarkCase::factory()->forDataset($dataset)->create();
    $pipeline = BenchmarkPipeline::factory()->forTeam($team)->create();
    $runs = BenchmarkRun::factory()->forTeam($team)->count(2)->create([
        'benchmark_dataset_id' => $dataset->id,
        'benchmark_pipeline_id' => $pipeline->id,
    ]);
    $result = BenchmarkResult::factory()->judged('acceptable')->create([
        'benchmark_run_id' => $runs[0]->id,
        'benchmark_case_id' => $case->id,
    ]);

    $parameters = [
        '{team}' => $team->slug,
        '{dataset}' => $dataset->public_id,
        '{case}' => $case->public_id,
        '{reference}' => $case->references[0]['id'],
        '{pipeline}' => $pipeline->public_id,
        '{run}' => $runs[0]->public_id,
        '{result}' => $result->public_id,
    ];

    $requests = [];

    foreach (benchmarkApiRoutes() as $route) {
        $url = '/'.strtr($route->uri(), $parameters);
        if (str_ends_with($url, '/runs/compare')) {
            $url .= "?runs[]={$runs[0]->public_id}&runs[]={$runs[1]->public_id}";
        }

        foreach (array_diff($route->methods(), ['HEAD']) as $method) {
            $requests[] = ['method' => $method, 'url' => $url];
        }
    }

    return $requests;
}

/**
 * @return array<string, int>
 */
function benchmarkTableCounts(): array
{
    return [
        'datasets' => BenchmarkDataset::query()->count(),
        'dataset_versions' => (int) BenchmarkDataset::query()->sum('version'),
        'cases' => BenchmarkCase::query()->count(),
        'pipelines' => BenchmarkPipeline::query()->count(),
        'runs' => BenchmarkRun::query()->count(),
        'results' => BenchmarkResult::query()->count(),
    ];
}

test('every benchmark api route sits behind the superadmin gate', function () {
    $routes = benchmarkApiRoutes();

    expect(count($routes))->toBeGreaterThanOrEqual(22);

    foreach ($routes as $route) {
        $middleware = $route->gatherMiddleware();
        expect($middleware)->toContain('auth:sanctum', 'team.member', 'can:accessBenchmarks');
        expect(array_search('team.member', $middleware, true))
            ->toBeLessThan(array_search('can:accessBenchmarks', $middleware, true));
    }

    $uris = array_map(static fn (RoutingRoute $route): string => $route->uri(), $routes);
    expect($uris)->toContain(
        'api/teams/{team}/benchmarks/setup',
        'api/teams/{team}/benchmarks/runs/compare',
        'api/teams/{team}/benchmarks/runs/{run}/export',
        'api/teams/{team}/benchmarks/datasets/{dataset}/cases/{case}/references',
    );
});

test('ordinary members, admins and owners are forbidden from every benchmark route without side effects', function (string $role) {
    [$user, $team] = BenchmarkFixtures::ordinaryMemberWithTeam($role);
    $requests = benchmarkRequestsFor($team);
    $before = benchmarkTableCounts();

    expect($user->isSuperadmin())->toBeFalse();
    expect($requests)->not->toBeEmpty();

    foreach ($requests as ['method' => $method, 'url' => $url]) {
        $response = $this->actingAs($user, 'sanctum')->json($method, $url, ['text' => 'Neue Referenz', 'name' => 'Attempt']);
        expect($response->status())->toBe(403, "{$method} {$url} must be forbidden for a team {$role}");
    }

    expect(benchmarkTableCounts())->toBe($before);
    Queue::assertNothingPushed();
    expect($this->fakeClient->calls)->toBe([]);
})->with(['member', 'admin', 'owner']);

test('anonymous requests to every benchmark route are unauthenticated', function () {
    [, $team] = BenchmarkFixtures::ordinaryMemberWithTeam();
    $requests = benchmarkRequestsFor($team);
    $before = benchmarkTableCounts();

    foreach ($requests as ['method' => $method, 'url' => $url]) {
        expect($this->json($method, $url)->status())->toBe(401, "{$method} {$url} must require authentication");
    }

    expect(benchmarkTableCounts())->toBe($before);
    Queue::assertNothingPushed();
});

test('a superadmin who is not a member of the team is still forbidden', function () {
    [, $team] = BenchmarkFixtures::ordinaryMemberWithTeam('owner');
    $outsider = User::factory()->superadmin()->create();
    $requests = benchmarkRequestsFor($team);
    $before = benchmarkTableCounts();

    foreach ($requests as ['method' => $method, 'url' => $url]) {
        $response = $this->actingAs($outsider, 'sanctum')->json($method, $url);
        expect($response->status())->toBe(403, "{$method} {$url} must require team membership");
    }

    expect(benchmarkTableCounts())->toBe($before);
    Queue::assertNothingPushed();
});

test('a superadmin member passes the gate on every benchmark route', function () {
    [$user, $team] = BenchmarkFixtures::memberWithTeam();

    foreach (benchmarkRequestsFor($team) as ['method' => $method, 'url' => $url]) {
        if ($method !== 'GET') {
            continue;
        }

        $this->actingAs($user, 'sanctum')->getJson($url)->assertOk();
    }

    $dataset = BenchmarkDataset::query()->where('team_id', $team->id)->firstOrFail();
    $case = BenchmarkCase::query()->where('benchmark_dataset_id', $dataset->id)->firstOrFail();

    $this->actingAs($user, 'sanctum')
        ->postJson("/api/teams/{$team->slug}/benchmarks/datasets/{$dataset->public_id}/cases/{$case->public_id}/references", [
            'text' => 'Eine neue Alternative',
        ])
        ->assertCreated();

    foreach (benchmarkRequestsFor($team) as ['method' => $method, 'url' => $url]) {
        if ($method === 'GET' || str_ends_with($url, '/runs')) {
            continue;
        }

        $status = $this->actingAs($user, 'sanctum')->json($method, $url)->status();
        expect($status)->not->toBeIn([401, 403], "{$method} {$url} must not be blocked for a superadmin member");
    }

    expect($this->fakeClient->calls)->toBe([]);
});

test('the superadmin flag never exposes resources of another team', function () {
    [$user, $team] = BenchmarkFixtures::memberWithTeam();
    [, $otherTeam] = BenchmarkFixtures::ordinaryMemberWithTeam();
    $foreignDataset = BenchmarkDataset::factory()->forTeam($otherTeam)->create();
    $foreignPipeline = BenchmarkPipeline::factory()->forTeam($otherTeam)->create();
    $foreignRun = BenchmarkRun::factory()->forTeam($otherTeam)->create([
        'benchmark_dataset_id' => $foreignDataset->id,
        'benchmark_pipeline_id' => $foreignPipeline->id,
    ]);
    $base = "/api/teams/{$team->slug}/benchmarks";

    $this->actingAs($user, 'sanctum');

    $this->getJson("{$base}/datasets/{$foreignDataset->public_id}")->assertNotFound();
    $this->deleteJson("{$base}/pipelines/{$foreignPipeline->public_id}")->assertNotFound();
    $this->getJson("{$base}/runs/{$foreignRun->public_id}")->assertNotFound();
    $this->getJson("{$base}/runs/{$foreignRun->public_id}/export")->assertNotFound();
    $this->getJson("/api/teams/{$otherTeam->slug}/benchmarks/datasets")->assertForbidden();

    expect(BenchmarkPipeline::query()->whereKey($foreignPipeline->id)->exists())->toBeTrue();
});

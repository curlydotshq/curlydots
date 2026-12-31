<?php

namespace Tests\Feature\Benchmarks;

use App\Models\Team;
use App\Models\User;
use App\Modules\Benchmarks\Jobs\RunBenchmarkCaseJob;
use App\Modules\Benchmarks\Models\BenchmarkDataset;
use App\Modules\Benchmarks\Models\BenchmarkPipeline;
use App\Modules\Benchmarks\Models\BenchmarkRun;
use App\Modules\Benchmarks\Services\BenchmarkModelClient;
use App\Modules\Benchmarks\Services\BenchmarkRunService;
use Illuminate\Support\Facades\Queue;

class BenchmarkFixtures
{
    /**
     * Creates the benchmark actor: a superadmin who is a member of a fresh team, because
     * benchmarks are superadmin-only. Use ordinaryMemberWithTeam() for denial checks.
     *
     * @return array{0: User, 1: Team}
     */
    public static function memberWithTeam(string $role = 'member'): array
    {
        $user = User::factory()->superadmin()->create();
        $team = Team::factory()->create();
        $team->users()->attach($user->id, ['role' => $role]);

        return [$user, $team];
    }

    /**
     * Creates a user without the superadmin flag in a fresh team with the given role.
     *
     * @return array{0: User, 1: Team}
     */
    public static function ordinaryMemberWithTeam(string $role = 'member'): array
    {
        $user = User::factory()->create();
        $team = Team::factory()->create();
        $team->users()->attach($user->id, ['role' => $role]);

        return [$user, $team];
    }

    /**
     * Configures fake provider credentials and a persistent (database) benchmark queue,
     * because benchmark runs are rejected on synchronous queues. Jobs are still faked.
     */
    public static function configureProviders(): void
    {
        config([
            'prism.providers.openai.api_key' => 'sk-test-openai-secret',
            'prism.providers.anthropic.api_key' => 'sk-test-anthropic-secret',
            'prism.providers.gemini.api_key' => '',
            'prism.providers.mistral.api_key' => '',
        ]);

        self::useQueuedBenchmarkConnection();
    }

    public static function useQueuedBenchmarkConnection(string $driver = 'database'): void
    {
        config(['queue.connections.benchmarks' => [
            ...config("queue.connections.{$driver}"),
            'queue' => 'benchmarks',
            'retry_after' => (int) config('benchmarks.retry_after_seconds'),
        ]]);
    }

    public static function fakeClient(): FakeBenchmarkModelClient
    {
        $fake = new FakeBenchmarkModelClient;
        app()->instance(BenchmarkModelClient::class, $fake);

        return $fake;
    }

    /**
     * Creates a run without executing it; jobs are faked and run explicitly by the test.
     *
     * @param  array<string, mixed>  $options
     */
    public static function createRun(Team $team, User $user, BenchmarkDataset $dataset, BenchmarkPipeline $pipeline, array $options = []): BenchmarkRun
    {
        Queue::fake();

        return app(BenchmarkRunService::class)->create($team, $user, $dataset, $pipeline, [
            'split' => 'test',
            'direction' => 'all',
            'max_cases' => 20,
            'judge_provider' => 'openai',
            'judge_model' => 'gpt-test-judge',
            'judge_input_price_per_million' => null,
            'judge_output_price_per_million' => null,
            ...$options,
        ]);
    }

    public static function runJobs(BenchmarkRun $run): void
    {
        foreach ($run->results()->orderBy('position')->pluck('id') as $resultId) {
            app()->call([new RunBenchmarkCaseJob((int) $resultId), 'handle']);
        }
    }
}

<?php

namespace Database\Seeders;

use App\Models\User;
use App\Modules\Benchmarks\Models\BenchmarkPipeline;
use App\Modules\Benchmarks\Services\BenchmarkPipelineService;
use Illuminate\Database\Seeder;

/**
 * Seeds the preset pipelines for every team of the local development user. Runs and results are
 * intentionally not seeded: fake completed runs would show invented model quality.
 */
class BenchmarkSeeder extends Seeder
{
    public function run(BenchmarkPipelineService $pipelines): void
    {
        $user = User::query()->where('email', 'local@curlydots.com')->first();

        if ($user === null) {
            return;
        }

        foreach ($user->teams()->get() as $team) {
            foreach ($pipelines->presets() as $preset) {
                $exists = BenchmarkPipeline::query()
                    ->where('team_id', $team->id)
                    ->where('name', $preset['name'])
                    ->exists();

                if (! $exists) {
                    $pipelines->create($team, [
                        'name' => $preset['name'],
                        'description' => $preset['description'],
                        'stages' => $preset['stages'],
                    ]);
                }
            }
        }
    }
}

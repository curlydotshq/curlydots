<?php

namespace App\Modules\Benchmarks\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Team;
use App\Modules\Benchmarks\Data\BenchmarkResponseData;
use App\Modules\Benchmarks\Models\BenchmarkPipeline;
use App\Modules\Benchmarks\Requests\StoreBenchmarkPipelineRequest;
use App\Modules\Benchmarks\Services\BenchmarkPipelineService;
use App\Modules\Benchmarks\Services\BenchmarkPresenter;

class ApiBenchmarkPipelineController extends Controller
{
    public function __construct(
        private readonly BenchmarkPipelineService $pipelines,
        private readonly BenchmarkPresenter $presenter,
    ) {}

    public function index(Team $team): BenchmarkResponseData
    {
        $pipelines = BenchmarkPipeline::query()
            ->where('team_id', $team->id)
            ->latest()
            ->get();

        return new BenchmarkResponseData(
            $pipelines->map(fn (BenchmarkPipeline $pipeline): array => $this->presenter->pipeline($pipeline))->values()->all(),
        );
    }

    public function store(StoreBenchmarkPipelineRequest $request, Team $team): BenchmarkResponseData
    {
        /** @var array{name: string, description?: string|null, stages: list<array<string, mixed>>} $attributes */
        $attributes = $request->validated();

        return new BenchmarkResponseData(
            $this->presenter->pipeline($this->pipelines->create($team, $attributes)),
            'Pipeline created.',
        );
    }

    public function update(StoreBenchmarkPipelineRequest $request, Team $team, string $pipeline): BenchmarkResponseData
    {
        /** @var array{name: string, description?: string|null, stages: list<array<string, mixed>>} $attributes */
        $attributes = $request->validated();

        return new BenchmarkResponseData(
            $this->presenter->pipeline($this->pipelines->update($this->findPipeline($team, $pipeline), $attributes)),
            'Pipeline updated. Existing runs keep their original configuration.',
        );
    }

    public function destroy(Team $team, string $pipeline): BenchmarkResponseData
    {
        $pipelineModel = $this->findPipeline($team, $pipeline);
        $pipelineModel->delete();

        return new BenchmarkResponseData(['id' => $pipelineModel->public_id], 'Pipeline deleted. Existing runs keep their snapshot.');
    }

    private function findPipeline(Team $team, string $publicId): BenchmarkPipeline
    {
        return BenchmarkPipeline::query()
            ->where('team_id', $team->id)
            ->where('public_id', $publicId)
            ->firstOrFail();
    }
}

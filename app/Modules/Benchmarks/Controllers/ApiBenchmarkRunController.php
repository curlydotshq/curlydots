<?php

namespace App\Modules\Benchmarks\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Team;
use App\Models\User;
use App\Modules\Benchmarks\Data\BenchmarkResponseData;
use App\Modules\Benchmarks\Enums\BenchmarkResultStatus;
use App\Modules\Benchmarks\Enums\BenchmarkVerdict;
use App\Modules\Benchmarks\Models\BenchmarkDataset;
use App\Modules\Benchmarks\Models\BenchmarkPipeline;
use App\Modules\Benchmarks\Models\BenchmarkResult;
use App\Modules\Benchmarks\Models\BenchmarkRun;
use App\Modules\Benchmarks\Requests\StoreBenchmarkRunRequest;
use App\Modules\Benchmarks\Services\BenchmarkPresenter;
use App\Modules\Benchmarks\Services\BenchmarkRunService;
use App\Modules\Benchmarks\Services\BenchmarkRunSummarizer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ApiBenchmarkRunController extends Controller
{
    private const RESULT_FILTERS = ['failed', 'pending', 'cancelled'];

    public function __construct(
        private readonly BenchmarkRunService $runs,
        private readonly BenchmarkRunSummarizer $summarizer,
        private readonly BenchmarkPresenter $presenter,
    ) {}

    public function setup(): BenchmarkResponseData
    {
        return new BenchmarkResponseData($this->presenter->setup());
    }

    public function index(Team $team): BenchmarkResponseData
    {
        $runs = BenchmarkRun::query()
            ->where('team_id', $team->id)
            ->with('creator:id,name')
            ->latest()
            ->limit(50)
            ->get();

        $this->runs->recoverRuns($runs);
        $runs->load(['results' => fn ($query) => $query->select(BenchmarkRunSummarizer::SUMMARY_COLUMNS)]);

        return new BenchmarkResponseData($runs->map(
            fn (BenchmarkRun $run): array => $this->presenter->run($run, $this->summarizer->summarize($run->results)),
        )->values()->all());
    }

    public function store(StoreBenchmarkRunRequest $request, Team $team): BenchmarkResponseData
    {
        /** @var User $user */
        $user = $request->user();

        $dataset = BenchmarkDataset::query()->where('team_id', $team->id)->where('public_id', (string) $request->validated('dataset_id'))->firstOrFail();
        $pipeline = BenchmarkPipeline::query()->where('team_id', $team->id)->where('public_id', (string) $request->validated('pipeline_id'))->firstOrFail();

        $run = $this->runs->create($team, $user, $dataset, $pipeline, $request->runOptions());
        $run->load(['creator:id,name', 'results']);

        return new BenchmarkResponseData(
            $this->presenter->run($run, $this->summarizer->summarize($run->results)),
            sprintf('Run queued with %d case(s).', $run->case_count),
        );
    }

    public function show(Request $request, Team $team, string $run): BenchmarkResponseData
    {
        $filters = $request->validate([
            'verdict' => ['nullable', 'string', Rule::in([...BenchmarkVerdict::values(), ...self::RESULT_FILTERS])],
            'direction' => ['nullable', 'string', Rule::in(config('benchmarks.supported_directions'))],
            'unreviewed' => ['nullable', 'boolean'],
        ]);

        $runModel = $this->findRun($team, $run);
        $this->runs->failStaleResults($runModel);
        $runModel->load(['creator:id,name', 'results' => fn ($query) => $query->select(BenchmarkRunSummarizer::SUMMARY_COLUMNS)]);

        $results = $runModel->results()
            ->when($filters['direction'] ?? null, fn (Builder $query, string $direction) => $query->where('direction', $direction))
            ->when($request->boolean('unreviewed'), fn (Builder $query) => $query->whereNull('human_verdict'))
            ->when($filters['verdict'] ?? null, fn (Builder $query, string $verdict) => $this->filterByEffectiveVerdict($query, $verdict))
            ->orderBy('position')
            ->get();

        return new BenchmarkResponseData([
            'run' => $this->presenter->run($runModel, $this->summarizer->summarize($runModel->results)),
            'results' => $results->map(fn (BenchmarkResult $result): array => $this->presenter->result($result))->values()->all(),
        ]);
    }

    public function cancel(Team $team, string $run): BenchmarkResponseData
    {
        $runModel = $this->findRun($team, $run);
        $this->runs->cancel($runModel);
        $runModel->load(['creator:id,name', 'results' => fn ($query) => $query->select(BenchmarkRunSummarizer::SUMMARY_COLUMNS)]);

        return (new BenchmarkResponseData(
            $this->presenter->run($runModel, $this->summarizer->summarize($runModel->results)),
            'Run cancelled. Cases already in progress will finish; pending cases were skipped.',
        ))->withStatus(200);
    }

    public function export(Team $team, string $run): BenchmarkResponseData
    {
        $runModel = $this->findRun($team, $run)->load(['creator:id,name', 'results' => fn ($query) => $query->orderBy('position')]);

        return new BenchmarkResponseData([
            'exported_at' => now()->toIso8601String(),
            'run' => $this->presenter->run($runModel, $this->summarizer->summarize($runModel->results)),
            'frozen_inputs' => [
                'dataset' => $runModel->dataset_snapshot,
                'pipeline' => $runModel->pipeline_snapshot,
                'judge' => $runModel->judge_snapshot,
            ],
            'results' => $runModel->results->map(fn (BenchmarkResult $result): array => $this->presenter->result($result))->values()->all(),
        ]);
    }

    public function compare(Request $request, Team $team): BenchmarkResponseData
    {
        $validated = $request->validate([
            'runs' => ['required', 'array', 'min:2', 'max:4'],
            'runs.*' => ['required', 'string', 'distinct'],
        ]);

        $runs = BenchmarkRun::query()
            ->where('team_id', $team->id)
            ->whereIn('public_id', $validated['runs'])
            ->with(['creator:id,name', 'results' => fn ($query) => $query->select(BenchmarkRunSummarizer::SUMMARY_COLUMNS)])
            ->get();

        abort_if($runs->count() !== count($validated['runs']), 404, 'Run not found.');

        return new BenchmarkResponseData([
            'runs' => $runs->map(fn (BenchmarkRun $run): array => $this->presenter->run($run, $this->summarizer->summarize($run->results)))->values()->all(),
            'compatibility' => $this->summarizer->compatibility($runs),
        ]);
    }

    /**
     * @param  Builder<BenchmarkResult>  $query
     */
    private function filterByEffectiveVerdict(Builder $query, string $verdict): void
    {
        if ($verdict === 'failed') {
            $query->whereNull('human_verdict')->where('status', BenchmarkResultStatus::Failed->value);

            return;
        }

        if ($verdict === 'pending') {
            $query->whereIn('status', [BenchmarkResultStatus::Pending->value, BenchmarkResultStatus::Processing->value]);

            return;
        }

        if ($verdict === 'cancelled') {
            $query->where('status', BenchmarkResultStatus::Cancelled->value);

            return;
        }

        $query->where(function (Builder $inner) use ($verdict): void {
            $inner->where('human_verdict', $verdict)
                ->orWhere(function (Builder $autoOnly) use ($verdict): void {
                    $autoOnly->whereNull('human_verdict')
                        ->where('status', BenchmarkResultStatus::Completed->value)
                        ->where('auto_verdict', $verdict);
                });
        });
    }

    private function findRun(Team $team, string $publicId): BenchmarkRun
    {
        return BenchmarkRun::query()
            ->where('team_id', $team->id)
            ->where('public_id', $publicId)
            ->firstOrFail();
    }
}

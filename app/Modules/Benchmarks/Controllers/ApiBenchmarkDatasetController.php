<?php

namespace App\Modules\Benchmarks\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Team;
use App\Models\User;
use App\Modules\Benchmarks\Data\BenchmarkResponseData;
use App\Modules\Benchmarks\Models\BenchmarkCase;
use App\Modules\Benchmarks\Models\BenchmarkDataset;
use App\Modules\Benchmarks\Requests\DeleteBenchmarkReferenceRequest;
use App\Modules\Benchmarks\Requests\ImportBenchmarkDatasetRequest;
use App\Modules\Benchmarks\Requests\StoreBenchmarkCaseRequest;
use App\Modules\Benchmarks\Requests\StoreBenchmarkDatasetRequest;
use App\Modules\Benchmarks\Requests\StoreBenchmarkReferenceRequest;
use App\Modules\Benchmarks\Requests\UpdateBenchmarkReferenceRequest;
use App\Modules\Benchmarks\Requests\VerifyBenchmarkReferenceRequest;
use App\Modules\Benchmarks\Services\BenchmarkDatasetService;
use App\Modules\Benchmarks\Services\BenchmarkPresenter;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ApiBenchmarkDatasetController extends Controller
{
    public function __construct(
        private readonly BenchmarkDatasetService $datasets,
        private readonly BenchmarkPresenter $presenter,
    ) {}

    public function index(Team $team): BenchmarkResponseData
    {
        $datasets = BenchmarkDataset::query()
            ->where('team_id', $team->id)
            ->with(['cases' => fn ($query) => $query->select(['id', 'benchmark_dataset_id', 'source_language', 'target_language', 'split', 'domain', 'references'])])
            ->latest()
            ->get();

        return new BenchmarkResponseData(
            $datasets->map(fn (BenchmarkDataset $dataset): array => $this->presenter->dataset($dataset))->values()->all(),
        );
    }

    public function store(StoreBenchmarkDatasetRequest $request, Team $team): BenchmarkResponseData
    {
        /** @var array{name: string, description?: string|null, source_url?: string|null, license?: string|null, provenance?: string|null} $attributes */
        $attributes = $request->validated();
        $dataset = $this->datasets->create($team, $this->user($request), $attributes);

        return new BenchmarkResponseData($this->presenter->dataset($dataset->load('cases')), 'Dataset created.');
    }

    public function show(Request $request, Team $team, string $dataset): BenchmarkResponseData
    {
        $validated = $request->validate([
            'direction' => ['nullable', 'string', Rule::in(['en-de', 'de-en'])],
            'split' => ['nullable', 'string', Rule::in(['dev', 'test'])],
            'domain' => ['nullable', 'string', 'max:64'],
            'search' => ['nullable', 'string', 'max:200'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $datasetModel = $this->findDataset($team, $dataset)->load('cases');

        $cases = $datasetModel->cases()
            ->when($validated['direction'] ?? null, function ($query, string $direction): void {
                [$sourceLanguage, $targetLanguage] = explode('-', $direction);
                $query->where('source_language', $sourceLanguage)->where('target_language', $targetLanguage);
            })
            ->when($validated['split'] ?? null, fn ($query, string $split) => $query->where('split', $split))
            ->when($validated['domain'] ?? null, fn ($query, string $domain) => $query->where('domain', $domain))
            ->when($validated['search'] ?? null, function ($query, string $search): void {
                $query->where(function ($inner) use ($search): void {
                    $inner->where('external_id', 'like', "%{$search}%")->orWhere('source_text', 'like', "%{$search}%");
                });
            })
            ->orderBy('id')
            ->paginate(50);

        return new BenchmarkResponseData([
            'dataset' => $this->presenter->dataset($datasetModel),
            'cases' => collect($cases->items())->map(fn (BenchmarkCase $case): array => $this->presenter->case($case))->values()->all(),
            'pagination' => [
                'current_page' => $cases->currentPage(),
                'last_page' => $cases->lastPage(),
                'per_page' => $cases->perPage(),
                'total' => $cases->total(),
            ],
        ]);
    }

    public function import(ImportBenchmarkDatasetRequest $request, Team $team): BenchmarkResponseData
    {
        $dataset = $this->datasets->importNew(
            $team,
            $this->user($request),
            $request->importContent(),
            (string) $request->importFormat(),
            $request->datasetAttributes(),
        );

        return new BenchmarkResponseData(
            $this->presenter->dataset($dataset->load('cases')),
            sprintf('Imported %d case(s).', $dataset->cases->count()),
        );
    }

    public function importInto(ImportBenchmarkDatasetRequest $request, Team $team, string $dataset): BenchmarkResponseData
    {
        $outcome = $this->datasets->importInto(
            $this->findDataset($team, $dataset),
            $this->user($request),
            $request->importContent(),
            (string) $request->importFormat(),
        );

        return new BenchmarkResponseData(
            $this->presenter->dataset($outcome['dataset']->load('cases')),
            sprintf('Imported %d case(s). Dataset is now version %d.', $outcome['added'], $outcome['dataset']->version),
        );
    }

    public function storeCase(StoreBenchmarkCaseRequest $request, Team $team, string $dataset): BenchmarkResponseData
    {
        $case = $this->datasets->addCase($this->findDataset($team, $dataset), $this->user($request), $request->validated());

        return new BenchmarkResponseData($this->presenter->case($case), 'Case added.');
    }

    public function verifyReference(VerifyBenchmarkReferenceRequest $request, Team $team, string $dataset, string $case, string $reference): BenchmarkResponseData
    {
        $caseModel = $this->findCase($team, $dataset, $case);
        $verified = $this->datasets->verifyReference(
            $caseModel,
            $reference,
            (string) $request->validated('expected_text'),
            $this->user($request),
        );

        return (new BenchmarkResponseData($this->presenter->case($verified), 'Reference marked as human-verified.'))->withStatus(200);
    }

    public function storeReference(StoreBenchmarkReferenceRequest $request, Team $team, string $dataset, string $case): BenchmarkResponseData
    {
        $updated = $this->datasets->addReference(
            $this->findCase($team, $dataset, $case),
            (string) $request->validated('text'),
            $this->user($request),
        );

        return new BenchmarkResponseData(
            $this->presenter->case($updated),
            'Reference added. It awaits human verification and the dataset version was increased.',
        );
    }

    public function updateReference(UpdateBenchmarkReferenceRequest $request, Team $team, string $dataset, string $case, string $reference): BenchmarkResponseData
    {
        $outcome = $this->datasets->editReference(
            $this->findCase($team, $dataset, $case),
            $reference,
            (string) $request->validated('text'),
            (string) $request->validated('expected_text'),
            $this->user($request),
        );

        return new BenchmarkResponseData(
            $this->presenter->case($outcome['case']),
            $outcome['changed']
                ? 'Reference updated. It now awaits human verification and the dataset version was increased.'
                : 'Reference unchanged.',
        );
    }

    public function destroyReference(DeleteBenchmarkReferenceRequest $request, Team $team, string $dataset, string $case, string $reference): BenchmarkResponseData
    {
        $updated = $this->datasets->removeReference(
            $this->findCase($team, $dataset, $case),
            $reference,
            (string) $request->validated('expected_text'),
            $this->user($request),
        );

        return new BenchmarkResponseData($this->presenter->case($updated), 'Reference removed. The dataset version was increased.');
    }

    private function findCase(Team $team, string $dataset, string $case): BenchmarkCase
    {
        return $this->findDataset($team, $dataset)->cases()->where('public_id', $case)->firstOrFail();
    }

    private function findDataset(Team $team, string $publicId): BenchmarkDataset
    {
        return BenchmarkDataset::query()
            ->where('team_id', $team->id)
            ->where('public_id', $publicId)
            ->firstOrFail();
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}

<?php

namespace App\Modules\Benchmarks\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Team;
use App\Models\User;
use App\Modules\Benchmarks\Data\BenchmarkResponseData;
use App\Modules\Benchmarks\Models\BenchmarkRun;
use App\Modules\Benchmarks\Requests\StoreBenchmarkReviewRequest;
use App\Modules\Benchmarks\Services\BenchmarkPresenter;
use App\Modules\Benchmarks\Services\BenchmarkReviewService;

class ApiBenchmarkReviewController extends Controller
{
    public function store(
        StoreBenchmarkReviewRequest $request,
        Team $team,
        string $run,
        string $result,
        BenchmarkReviewService $reviews,
        BenchmarkPresenter $presenter,
    ): BenchmarkResponseData {
        /** @var User $user */
        $user = $request->user();

        $runModel = BenchmarkRun::query()
            ->where('team_id', $team->id)
            ->where('public_id', $run)
            ->firstOrFail();

        $resultModel = $runModel->results()->where('public_id', $result)->firstOrFail();

        /** @var array{decision: string, notes?: string|null, preference_only?: bool, approve_reference?: bool, reference_text?: string|null} $review */
        $review = $request->validated();
        $reviewed = $reviews->store($resultModel, $user, $review);

        $reviews = $reviewed->human_reviews;
        $latestReview = $reviews === [] ? null : $reviews[count($reviews) - 1];

        $message = $latestReview !== null && $latestReview['approved_reference'] !== null
            ? 'Review saved and reference approved. The dataset version was updated; this run keeps its original snapshot.'
            : 'Review saved.';

        return new BenchmarkResponseData($presenter->result($reviewed), $message);
    }
}

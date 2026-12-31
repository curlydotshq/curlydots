<?php

namespace App\Modules\Benchmarks\Services;

use App\Models\User;
use App\Modules\Benchmarks\Enums\BenchmarkVerdict;
use App\Modules\Benchmarks\Models\BenchmarkResult;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Human reviews are appended, never edited. A model output only becomes a
 * reference through an explicit approval attached to an "acceptable" decision.
 */
class BenchmarkReviewService
{
    public function __construct(private readonly BenchmarkDatasetService $datasets) {}

    /**
     * @param  array{decision: string, notes?: string|null, preference_only?: bool, approve_reference?: bool, reference_text?: string|null}  $review
     */
    public function store(BenchmarkResult $result, User $user, array $review): BenchmarkResult
    {
        return DB::transaction(function () use ($result, $user, $review): BenchmarkResult {
            $result = BenchmarkResult::query()->whereKey($result->id)->lockForUpdate()->with('run')->firstOrFail();

            if ($result->final_translation === null) {
                throw ValidationException::withMessages([
                    'decision' => 'This case has no candidate translation to review.',
                ]);
            }

            $decision = BenchmarkVerdict::from($review['decision']);
            $approveReference = (bool) ($review['approve_reference'] ?? false);
            $approvedReference = null;

            if ($approveReference) {
                if ($decision !== BenchmarkVerdict::Acceptable) {
                    throw ValidationException::withMessages([
                        'approve_reference' => 'Only translations reviewed as acceptable can be approved as references.',
                    ]);
                }

                $case = $result->benchmarkCase()->with('dataset')->first();

                if ($case === null || $case->dataset->team_id !== $result->run->team_id) {
                    throw ValidationException::withMessages([
                        'approve_reference' => 'The source case no longer exists in the dataset.',
                    ]);
                }

                $referenceText = trim((string) ($review['reference_text'] ?? ''));

                $approvedReference = $this->datasets->approveAlternative(
                    $case,
                    $referenceText !== '' ? $referenceText : trim($result->final_translation),
                    $user,
                    $result,
                );
            }

            $result->human_reviews = [...$result->human_reviews, [
                'id' => (string) Str::uuid(),
                'decision' => $decision->value,
                'preference_only' => (bool) ($review['preference_only'] ?? false),
                'notes' => isset($review['notes']) && trim($review['notes']) !== '' ? trim($review['notes']) : null,
                'reviewer_id' => $user->public_id,
                'reviewer_name' => $user->name,
                'created_at' => now()->toIso8601String(),
                'approved_reference' => $approvedReference,
            ]];
            $result->human_verdict = $decision->value;
            $result->reviewed_by_user_id = $user->id;
            $result->reviewed_at = now();
            $result->save();

            return $result;
        });
    }
}

<?php

namespace App\Modules\Translations\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use App\Modules\Translations\Data\PaginationMetaData;
use App\Modules\Translations\Data\TranslationQuestionResponseData;
use App\Modules\Translations\Data\TranslationQuestionsIndexResponseData;
use App\Modules\Translations\Enums\TranslationQuestionStatus;
use App\Modules\Translations\Services\ProjectTranslationQuestionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class ApiProjectTranslationQuestionsController extends Controller
{
    public function __construct(private ProjectTranslationQuestionService $questions) {}

    public function index(Request $request, Team $team, string $project): TranslationQuestionsIndexResponseData
    {
        $projectModel = $this->project($team, $project, 'view');
        $data = $request->validate([
            'status' => ['sometimes', Rule::in([TranslationQuestionStatus::Open->value, TranslationQuestionStatus::Answered->value, TranslationQuestionStatus::Dismissed->value])],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $questions = $this->questions->list(
            $projectModel,
            TranslationQuestionStatus::from($data['status'] ?? TranslationQuestionStatus::Open->value),
            (int) ($data['page'] ?? 1),
        );

        return new TranslationQuestionsIndexResponseData(
            data: $questions->items(),
            meta: new PaginationMetaData(
                current_page: $questions->currentPage(),
                last_page: $questions->lastPage(),
                per_page: $questions->perPage(),
                total: $questions->total(),
            ),
        );
    }

    public function count(Team $team, string $project): JsonResponse
    {
        return response()->json(['data' => ['open' => $this->questions->openCount($this->project($team, $project, 'view'))]]);
    }

    public function answer(Request $request, Team $team, string $project, string $question): TranslationQuestionResponseData
    {
        $projectModel = $this->project($team, $project, 'update');
        $data = $request->validate(ProjectTranslationQuestionService::answerRules());
        /** @var User $user */
        $user = $request->user();

        return new TranslationQuestionResponseData(
            data: $this->questions->answer($projectModel, $question, $data['answer'], $data['key_ids'], $data['excluded_key_ids'] ?? [], $user, 'web'),
        );
    }

    public function dismiss(Team $team, string $project, string $question): TranslationQuestionResponseData
    {
        return new TranslationQuestionResponseData(
            data: $this->questions->dismiss($this->project($team, $project, 'update'), $question),
        );
    }

    public function undo(Request $request, Team $team, string $project, string $question): TranslationQuestionResponseData
    {
        $projectModel = $this->project($team, $project, 'update');
        /** @var User $user */
        $user = $request->user();

        return new TranslationQuestionResponseData(data: $this->questions->undo($projectModel, $question, $user, 'web'));
    }

    private function project(Team $team, string $slug, string $ability): Project
    {
        $project = Project::query()->where('slug', $slug)->where('team_id', $team->id)->firstOrFail();
        Gate::authorize($ability, $project);

        return $project;
    }
}

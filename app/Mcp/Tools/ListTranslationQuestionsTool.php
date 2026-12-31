<?php

namespace App\Mcp\Tools;

use App\Models\Project;
use App\Modules\Translations\Data\TranslationQuestionData;
use App\Modules\Translations\Enums\TranslationQuestionStatus;
use App\Modules\Translations\Services\ProjectTranslationQuestionService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Name('list_translation_questions')]
#[Description('List open questions about ambiguous source texts, with suggested answers, code context and current translations of the keys each one covers. affected_translations is how many AI translations an answer renews. Questions are optional: every key already has a best-guess translation. With status answered, list earlier answers and what they changed.')]
class ListTranslationQuestionsTool extends ProjectTool
{
    public function __construct(private ProjectTranslationQuestionService $questions) {}

    protected function execute(Request $request, Project $project): array
    {
        $request->validate([
            'page' => 'sometimes|integer|min:1',
            'status' => ['sometimes', Rule::in([TranslationQuestionStatus::Open->value, TranslationQuestionStatus::Answered->value])],
        ]);
        $page = $this->questions->list($project, TranslationQuestionStatus::from($request->string('status', TranslationQuestionStatus::Open->value)->value()), $request->integer('page', 1));

        return [
            'data' => array_map(static fn (TranslationQuestionData $question): array => $question->toArray(), $page->items()),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(), 'per_page' => $page->perPage()],
        ];
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return parent::schema($schema) + [
            'status' => $schema->string()->enum(['open', 'answered'])->default('open'),
            'page' => $schema->integer()->min(1)->default(1),
        ];
    }
}

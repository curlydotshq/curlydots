<?php

namespace App\Mcp\Tools;

use App\Models\Project;
use App\Models\User;
use App\Modules\Translations\Services\ProjectTranslationQuestionService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive]
#[Name('answer_translation_question')]
#[Description('Answer a question from list_translation_questions, dismiss it, or undo an answer given through MCP. Answer only when the code or the user settles the meaning; never guess, leave the question open instead. An answer renews the AI translations of the keys you name in a later batch run, which costs AI usage; affected_translations is their number if you name every key. Languages in kept_languages have translations people wrote, which stay unchanged. The answer is stored under your user as given by a coding agent. Undoing restores the earlier texts without AI, renews texts that have none, and returns the question, open again under a new ID.')]
class AnswerTranslationQuestionTool extends ProjectTool
{
    protected const ABILITY = 'mcp:write';

    public function __construct(private ProjectTranslationQuestionService $questions) {}

    protected function execute(Request $request, Project $project): array
    {
        $rules = ProjectTranslationQuestionService::answerRules();
        $answers = ! $request->boolean('dismiss') && ! $request->boolean('undo');
        $data = $request->validate([
            ...$rules,
            'question_id' => 'required|uuid',
            'dismiss' => 'sometimes|boolean',
            'undo' => ['sometimes', 'boolean', Rule::prohibitedIf($request->boolean('undo') && $request->boolean('dismiss'))],
            'answer' => [Rule::requiredIf($answers), Rule::prohibitedIf(! $answers), ...array_slice($rules['answer'], 1)],
            'key_ids' => [Rule::requiredIf($answers), ...array_slice($rules['key_ids'], 1)],
        ]);

        if ($request->boolean('dismiss')) {
            return $this->questions->dismiss($project, $data['question_id'])->toArray();
        }

        /** @var User $user */
        $user = $request->user();

        if ($request->boolean('undo')) {
            return $this->questions->undo($project, $data['question_id'], $user, 'mcp')->toArray();
        }

        return $this->questions->answer($project, $data['question_id'], $data['answer'], $data['key_ids'], $data['excluded_key_ids'] ?? [], $user, 'mcp')->toArray();
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return parent::schema($schema) + [
            'question_id' => $schema->string()->description('UUID of the question.')->required(),
            'answer' => $schema->string()->max(500)->description('A suggested answer, or your own words for what the text means.'),
            'key_ids' => $schema->array()->items($schema->string())->description('UUIDs of the covered keys this answer fits. Required for an answer. Name every key of the question here or in excluded_key_ids.'),
            'excluded_key_ids' => $schema->array()->items($schema->string())->description('UUIDs of covered keys this answer does not fit.'),
            'dismiss' => $schema->boolean()->default(false)->description('Dismiss the question instead of answering it.'),
            'undo' => $schema->boolean()->default(false)->description('Take back an answer given through MCP. A person\'s answer can only be undone on the Questions page.'),
        ];
    }
}

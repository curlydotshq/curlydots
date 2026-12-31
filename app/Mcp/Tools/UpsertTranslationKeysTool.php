<?php

namespace App\Mcp\Tools;

use App\Models\Project;
use App\Modules\Translations\Services\ProjectTranslationService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[IsIdempotent]
#[Name('upsert_translation_keys')]
#[Description('Create or update keys and default-language values. Changing default-language text also revises its existing translations, including manual ones, staying close to their wording. Omitted context is preserved. By default, queue this and missing translations now; otherwise the scheduled run picks them up.')]
class UpsertTranslationKeysTool extends ProjectTool
{
    protected const ABILITY = 'mcp:write';

    public function __construct(private ProjectTranslationService $translations) {}

    protected function execute(Request $request, Project $project): array
    {
        $data = $request->validate([
            'keys' => 'required|array|list|min:1|max:100',
            'keys.*' => 'array:key,value,context',
            'keys.*.key' => 'required|string|max:255|distinct:strict',
            'keys.*.value' => 'required|string|max:10000',
            'keys.*.context' => 'sometimes|string|max:10000',
            'translate' => 'sometimes|boolean',
        ]);

        return ['keys' => $this->translations->upsert($project, $data['keys'], $request->boolean('translate', true))];
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return parent::schema($schema) + [
            'keys' => $schema->array()->min(1)->max(100)->items($schema->object([
                'key' => $schema->string()->required(),
                'value' => $schema->string()->max(10000)->description('Default-language text.')->required(),
                'context' => $schema->string()->max(10000),
            ]))->required(),
            'translate' => $schema->boolean()->default(true),
        ];
    }
}

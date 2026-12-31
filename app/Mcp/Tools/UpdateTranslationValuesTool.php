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
#[Name('update_translation_values')]
#[Description('Set manual translations atomically. Use latest_version from get_translation_key as expected_version, or 0 for a missing value.')]
class UpdateTranslationValuesTool extends TranslationKeyTool
{
    protected const ABILITY = 'mcp:write';

    protected function execute(Request $request, Project $project): array
    {
        $key = $this->resolveKey($request, $project);
        $data = $request->validate(ProjectTranslationService::valueRules());

        return $this->translations->updateValues($key, $data['translations'])->toArray();
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return parent::schema($schema) + [
            'translations' => $schema->array()->min(1)->items($schema->object([
                'language_code' => $schema->string()->required(),
                'value' => $schema->string()->max(10000)->required(),
                'expected_version' => $schema->integer()->min(0)->required(),
                'reasoning' => $schema->string()->max(10000),
            ]))->required(),
        ];
    }
}

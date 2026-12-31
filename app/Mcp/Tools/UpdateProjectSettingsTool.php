<?php

namespace App\Mcp\Tools;

use App\Models\Project;
use App\Modules\Projects\Services\ProjectSettingsService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive]
#[Name('update_project_settings')]
#[Description('Patch settings. Target languages replace the list and newly added targets queue translation. Per-language rules merge by language, use an empty string to clear a rule.')]
class UpdateProjectSettingsTool extends ProjectTool
{
    protected const ABILITY = 'mcp:write';

    public function __construct(private ProjectSettingsService $settings) {}

    protected function execute(Request $request, Project $project): array
    {
        $changes = $request->validate([
            'default_language' => 'sometimes|required|string|max:191',
            'translated_languages' => 'sometimes|required|array|list|min:1',
            'translated_languages.*' => 'required|string|max:191',
            'translation_rules' => 'sometimes|required|string|max:10000',
            'translation_context' => 'sometimes|required|string|max:10000',
            'target_language_rules' => 'sometimes|array',
            'target_language_rules.*' => 'string|max:10000',
            'cdn_output_format' => 'sometimes|in:json,yaml',
        ]);
        if ($changes === []) {
            throw ValidationException::withMessages(['settings' => 'Provide at least one setting.']);
        }

        return $this->settings->update($project, $changes, partial: true)->only(
            'default_language',
            'translated_languages',
            'target_language_rules',
            'translation_rules',
            'translation_context',
            'cdn_output_format',
        )->toArray();
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return parent::schema($schema) + [
            'default_language' => $schema->string(),
            'translated_languages' => $schema->array()->items($schema->string())->min(1)->unique(),
            'translation_rules' => $schema->string()->max(10000)->description('Global translation instructions.'),
            'translation_context' => $schema->string()->max(10000)->description('Background shared by all translations.'),
            'target_language_rules' => $schema->object()->description('Map from target language tags or tokens to instructions.'),
            'cdn_output_format' => $schema->string()->enum(['json', 'yaml']),
        ];
    }
}

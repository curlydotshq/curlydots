<?php

namespace App\Mcp\Tools;

use App\Models\Project;
use App\Modules\Projects\Services\ProjectSettingsService;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Name('get_project_settings')]
#[Description('Read languages, translation rules, context and CDN output format.')]
class GetProjectSettingsTool extends ProjectTool
{
    public function __construct(private ProjectSettingsService $settings) {}

    protected function execute(Request $request, Project $project): array
    {
        return $this->settings->getForProject($project)->only(
            'default_language',
            'translated_languages',
            'target_language_rules',
            'translation_rules',
            'translation_context',
            'cdn_output_format',
        )->toArray();
    }
}

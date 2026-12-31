<?php

namespace App\Mcp\Tools;

use App\Models\Project;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Name('get_translation_key')]
#[Description('Read a key by name or UUID, including context, values, latest versions and history.')]
class GetTranslationKeyTool extends TranslationKeyTool
{
    protected function execute(Request $request, Project $project): array
    {
        return $this->translations->show($this->resolveKey($request, $project))->toArray();
    }
}

<?php

namespace App\Mcp\Tools;

use App\Models\Project;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive]
#[Name('delete_translation_key')]
#[Description('Permanently delete a translation key along with all its translations, history, and QA findings, and refresh affected CDN exports. If the key still exists in the repository, the next sync or CLI upload will recreate it.')]
class DeleteTranslationKeyTool extends TranslationKeyTool
{
    protected const ABILITY = 'mcp:write';

    protected function execute(Request $request, Project $project): array
    {
        return $this->translations->deleteKey($this->resolveKey($request, $project));
    }
}

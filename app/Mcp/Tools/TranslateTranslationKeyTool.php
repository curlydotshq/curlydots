<?php

namespace App\Mcp\Tools;

use App\Models\Project;
use App\Modules\Translations\Services\ProjectTranslationService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[IsOpenWorld]
#[Name('translate_translation_key')]
#[Description('Queue AI batch translation for a translation key. Defaults to missing target languages only; set mode to overwrite_ai to also retranslate existing AI translations while keeping manual edits untouched.')]
class TranslateTranslationKeyTool extends TranslationKeyTool
{
    protected const ABILITY = 'mcp:write';

    protected function execute(Request $request, Project $project): array
    {
        $key = $this->resolveKey($request, $project);
        $data = $request->validate(ProjectTranslationService::translateOptionRules());

        /** @var list<string>|null $languages */
        $languages = $data['languages'] ?? null;
        $mode = (string) ($data['mode'] ?? ProjectTranslationService::TRANSLATE_MODE_MISSING_ONLY);

        return [
            'key_id' => $key->public_id,
            'key' => $key->key,
            ...$this->translations->translateKeys($project, collect([$key]), $languages, $mode),
        ];
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return parent::schema($schema) + [
            'languages' => $schema->array()->items($schema->string())->description('Target language tags or tokens to translate. Omit to translate all configured target languages.'),
            'mode' => $schema->string()->enum(ProjectTranslationService::TRANSLATE_MODES)->default(ProjectTranslationService::TRANSLATE_MODE_MISSING_ONLY)->description('missing_only translates only missing target languages; overwrite_ai also retranslates existing AI translations without overwriting manual edits.'),
        ];
    }
}

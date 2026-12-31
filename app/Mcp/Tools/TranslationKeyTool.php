<?php

namespace App\Mcp\Tools;

use App\Models\Project;
use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Services\ProjectTranslationService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;

abstract class TranslationKeyTool extends ProjectTool
{
    public function __construct(protected ProjectTranslationService $translations) {}

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return parent::schema($schema) + [
            'key' => $schema->string()->description('Exact key name, or supply key_id instead.'),
            'key_id' => $schema->string()->description('Public UUID of the key.'),
        ];
    }

    protected function resolveKey(Request $request, Project $project): TranslationKey
    {
        $data = $request->validate([
            'key' => 'required_without:key_id|string|max:255|prohibits:key_id',
            'key_id' => 'required_without:key|uuid',
        ]);

        return $this->translations->key($project, $data['key_id'] ?? null, $data['key'] ?? null);
    }
}

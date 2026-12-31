<?php

namespace App\Mcp\Tools;

use App\Models\Project;
use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Models\TranslationValue;
use App\Modules\Translations\Services\ProjectTranslationService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Name('search_translations')]
#[Description('Search key names and current values. Filter by language, or find keys missing that language or any configured target.')]
class SearchTranslationsTool extends ProjectTool
{
    public function __construct(private ProjectTranslationService $translations) {}

    protected function execute(Request $request, Project $project): array
    {
        $data = $request->validate([
            'query' => 'sometimes|string|max:200',
            'language' => 'sometimes|required|string|max:191',
            'missing_only' => 'sometimes|boolean',
            'page' => 'sometimes|integer|min:1',
            'per_page' => 'sometimes|integer|min:1|max:100',
        ]);
        $page = $this->translations->search(
            project: $project,
            query: $data['query'] ?? '',
            perPage: $request->integer('per_page', 15),
            page: $request->integer('page', 1),
            language: $data['language'] ?? null,
            missingOnly: $request->boolean('missing_only'),
        );

        return [
            'data' => $page->getCollection()->map(static fn (TranslationKey $key): array => [
                'id' => $key->public_id, 'key' => $key->key, 'context' => $key->context,
                'translations' => $key->translationValues->map(static fn (TranslationValue $value): array => [
                    'language_code' => $value->language_code, 'value' => $value->translation_value, 'latest_version' => $value->version,
                ])->all(),
            ])->all(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(), 'per_page' => $page->perPage()],
        ];
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return parent::schema($schema) + [
            'query' => $schema->string()->max(200),
            'language' => $schema->string()->description('Configured language tag or token.'),
            'missing_only' => $schema->boolean()->default(false),
            'page' => $schema->integer()->min(1)->default(1),
            'per_page' => $schema->integer()->min(1)->max(100)->default(15),
        ];
    }
}

<?php

namespace App\Modules\Projects\Data;

use App\Models\Project;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\DataCollection;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class ProjectData extends Data
{
    public function __construct(
        public string $id,
        public string $name,
        public string $slug,
        public string $created_at,
    ) {}

    public static function fromModel(Project $project): self
    {
        return new self(
            id: $project->public_id,
            name: $project->name,
            slug: $project->slug,
            created_at: $project->created_at->toIso8601String(),
        );
    }

    /**
     * @param  iterable<Project>  $projects
     * @return DataCollection<int, self>
     */
    public static function collect(mixed $projects, ?string $into = null): DataCollection
    {
        $items = [];
        foreach ($projects as $project) {
            $items[] = self::fromModel($project);
        }

        return new DataCollection(self::class, $items);
    }
}

<?php

namespace App\Modules\Translations\Data;

use Spatie\LaravelData\Resource;

class ProjectReferenceData extends Resource
{
    /** @param list<string> $target_languages */
    public function __construct(
        public string $id,
        public string $name,
        public string $slug,
        public ?string $default_language,
        /** @var list<string> */
        public array $target_languages,
    ) {}
}

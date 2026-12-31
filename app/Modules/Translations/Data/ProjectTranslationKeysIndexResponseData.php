<?php

namespace App\Modules\Translations\Data;

use Spatie\LaravelData\Resource;

class ProjectTranslationKeysIndexResponseData extends Resource
{
    /** @var array<int, TranslationKeyData> */
    public array $data;

    /**
     * @param  array<int, TranslationKeyData>  $data
     */
    public function __construct(
        array $data,
        public PaginationMetaData $meta,
        public TranslationKeysFiltersData $filters,
        public ProjectReferenceData $project,
        public TranslationQaCountsData $qa,
        public ?string $ai_paused_reason = null,
    ) {
        $this->data = $data;
    }
}

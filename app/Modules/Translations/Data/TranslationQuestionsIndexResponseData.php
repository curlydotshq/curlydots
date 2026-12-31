<?php

namespace App\Modules\Translations\Data;

use Spatie\LaravelData\Resource;

class TranslationQuestionsIndexResponseData extends Resource
{
    /** @var array<int, TranslationQuestionData> */
    public array $data;

    /**
     * @param  array<int, TranslationQuestionData>  $data
     */
    public function __construct(
        array $data,
        public PaginationMetaData $meta,
    ) {
        $this->data = $data;
    }
}

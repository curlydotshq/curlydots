<?php

namespace App\Modules\Projects\Data;

use Spatie\LaravelData\Resource;

class ProjectSettingsUpdateResponseData extends Resource
{
    public function __construct(
        public ProjectSettingsData $data,
        public ProjectReferenceData $project,
        public ProjectOutputTransformerTemplatesData $output_transformer_templates,
        public string $message,
    ) {}
}

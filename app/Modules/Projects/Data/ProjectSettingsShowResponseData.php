<?php

namespace App\Modules\Projects\Data;

use Spatie\LaravelData\Resource;

class ProjectSettingsShowResponseData extends Resource
{
    public function __construct(
        public ProjectSettingsData $data,
        public ProjectReferenceData $project,
        public ProjectOutputTransformerTemplatesData $output_transformer_templates,
    ) {}
}

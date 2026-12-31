<?php

namespace App\Modules\Projects\Data;

use Spatie\LaravelData\Resource;

class ProjectsIndexResponseData extends Resource
{
    /** @var array<int, ProjectData> */
    public array $data;

    /**
     * @param array<int, ProjectData> $data
     */
    public function __construct(array $data)
    {
        $this->data = $data;
    }
}

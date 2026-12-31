<?php

namespace App\Modules\Teams\Data;

use Spatie\LaravelData\Resource;

class TeamMemberRemoveResponseData extends Resource
{
    /** @var array{member_id: string} */
    public array $data;

    /** @param array{member_id: string} $data */
    public function __construct(array $data, public string $message)
    {
        $this->data = $data;
    }
}

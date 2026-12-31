<?php

namespace App\Modules\Auth\Data;

use Spatie\LaravelData\Resource;

class ConnectedAccountsData extends Resource
{
    /**
     * @param  list<string>  $providers
     */
    public function __construct(
        /** @var string[] */
        public array $providers,
    ) {}
}

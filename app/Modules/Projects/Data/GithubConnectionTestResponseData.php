<?php

namespace App\Modules\Projects\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class GithubConnectionTestResponseData extends Data
{
    /** @var list<GithubConnectionCheckData> */
    public array $checks;

    /**
     * @param  list<GithubConnectionCheckData>  $checks
     */
    public function __construct(
        public bool $ok,
        public string $mode,
        public string $summary,
        public ?string $token_type,
        public ?string $token_expires_at,
        array $checks,
    ) {
        $this->checks = $checks;
    }
}

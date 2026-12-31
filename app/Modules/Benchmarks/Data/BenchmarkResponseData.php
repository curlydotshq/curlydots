<?php

namespace App\Modules\Benchmarks\Data;

use Illuminate\Http\Request;
use Spatie\LaravelData\Resource;

/**
 * POST responses default to 201 Created; action endpoints that create nothing
 * (cancel, verify) override it with 200.
 */
class BenchmarkResponseData extends Resource
{
    protected ?int $responseStatus = null;

    /**
     * @param  array<int|string, mixed>  $data
     */
    public function __construct(
        /** @var array<int|string, mixed> */
        public array $data,
        public ?string $message = null,
    ) {}

    public function withStatus(int $status): static
    {
        $this->responseStatus = $status;

        return $this;
    }

    protected function calculateResponseStatus(Request $request): int
    {
        return $this->responseStatus ?? parent::calculateResponseStatus($request);
    }
}

<?php

namespace App\Modules\Billing\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

class SourceKeyLimitReachedException extends RuntimeException
{
    public function __construct(
        public readonly int $limit,
        public readonly int $used,
        public readonly int $requested,
    ) {
        parent::__construct(sprintf(
            'This upload adds %d new source keys, but the Free plan allows %s per team and %s are in use. Upgrade to the Cloud plan in the team billing settings for unlimited keys.',
            $requested,
            number_format($limit),
            number_format($used),
        ));
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'limit' => $this->limit,
            'used' => $this->used,
            'requested' => $this->requested,
        ], 402);
    }
}

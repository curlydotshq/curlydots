<?php

namespace App\Modules\Translations\Data;

use Spatie\LaravelData\Resource;

class TranslationSyncRunData extends Resource
{
    public function __construct(
        public string $run_id,
        public string $status,
        public int $imported_keys_count,
        public int $queued_batches_count,
    ) {}
}

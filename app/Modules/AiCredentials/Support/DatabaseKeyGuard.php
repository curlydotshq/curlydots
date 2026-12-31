<?php

namespace App\Modules\AiCredentials\Support;

use App\Modules\AiCredentials\Exceptions\ProviderKeyInQueryException;
use Illuminate\Database\Connection;
use WeakMap;

/**
 * Stops every query that carries a provider key this process decrypted or received,
 * whatever code built it: Eloquent, the query builder or raw SQL. Stored keys are
 * ciphertext and never match. Filters closer to the source (response IDs, error
 * codes, translations) keep work running; this is the net under all of them.
 */
class DatabaseKeyGuard
{
    /** @var WeakMap<Connection, true> */
    private WeakMap $guarded;

    public function __construct(private readonly SecretRedactor $redactor)
    {
        $this->guarded = new WeakMap;
    }

    public function guard(Connection $connection): void
    {
        if (isset($this->guarded[$connection])) {
            return;
        }

        $this->guarded[$connection] = true;

        $connection->beforeExecuting(function (string $query, array $bindings): void {
            if (! $this->redactor->knowsSecrets()) {
                return;
            }

            if ($this->redactor->containsKnownSecret($query)) {
                throw new ProviderKeyInQueryException;
            }

            foreach ($bindings as $binding) {
                if (is_string($binding) && $this->redactor->containsKnownSecret($binding)) {
                    throw new ProviderKeyInQueryException;
                }
            }
        });
    }
}

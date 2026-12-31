<?php

namespace App\Modules\AiCredentials\Services;

use App\Enums\ExternalServiceMode;
use App\Modules\AiCredentials\Exceptions\KeyVaultUnavailableException;
use App\Modules\AiCredentials\Models\TeamAiProviderKey;
use Throwable;

/**
 * Decides whether this deployment may hold team keys at all. Bringing your own key
 * is off unless it is enabled, and in production also unless every guarantee is
 * met: sealing with a matched key pair, a separated worker role on a queue of its
 * own, live provider verification, stored keys that are all sealed, session cookies
 * that travel over HTTPS only, and the operator's attestations for what the
 * application cannot see from inside. One failed check switches the feature off;
 * nothing falls back to a weaker mode.
 *
 * Hybrid post-quantum TLS is optional and off by default. Where an operator
 * switches it on, for provider requests or for browser connections, everything it
 * needs becomes a check here as well.
 */
class KeyDeployment
{
    public const ROLE_WEB = 'web';

    public const ROLE_WORKER = 'worker';

    public const ATTESTATIONS = [
        'isolated-workers' => 'Only the dedicated worker deployment consumes the worker queue and mounts the sealing private key.',
        'https-only-ingress' => 'The edge and ingress serve the application over HTTPS only, set X-Forwarded-Proto themselves, and the origin accepts traffic from them only.',
        'no-body-capture' => 'Edge, ingress and monitoring may log routine metadata such as User-Agent. Never record request bodies, raw header dumps, cookies, Authorization or key-bearing headers on the key endpoint.',
        'restore-tested' => 'ai-credentials:verify-stored passed against a restored backup with the key material from the secret store.',
    ];

    /** Needed only where keys are accepted from post-quantum browser connections alone. */
    public const HYBRID_INBOUND_ATTESTATIONS = [
        'hybrid-tls-to-origin' => 'Every hop from the edge to the application negotiates a hybrid post-quantum group, and the origin accepts traffic from the edge only.',
    ];

    private const MINIMUM_EDGE_SECRET_LENGTH = 32;

    private const STORED_KEYS_CHECK = 'Stored keys';

    /**
     * What opening stored keys needs from the process itself. Verifying a restored
     * backup needs exactly this: it accepts no request, sends nothing and writes
     * nothing, and its result is what the restore-tested attestation is based on.
     */
    private const KEY_MATERIAL_CHECKS = ['Enabled', 'Master key', 'Debug mode', 'Process role', 'Sealing public key', 'Sealing private key'];

    public function __construct(
        private readonly MasterKeyRing $keys,
        private readonly ProviderTransport $transport,
    ) {}

    /**
     * The queue for jobs that may need a team's key, or null for the default queue.
     * Where workers are separated, only they consume it.
     */
    public static function workerQueue(): ?string
    {
        $queue = trim((string) config('ai_credentials.worker.queue'));

        return $queue === '' ? null : $queue;
    }

    /**
     * Whether the value names exactly one queue. Horizon splits a queue setting at
     * commas, so "default,ai-keys" would make a key worker run every other job too.
     */
    public static function isSingleQueueName(string $queue): bool
    {
        return preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.:\-]*\z/', $queue) === 1;
    }

    /**
     * Whether the value is one queue name that no other job uses: not the default
     * queue, the benchmark queue or a queue connection's own queue. The deployment
     * check and config/horizon.php both ask here, so a key worker never gets a
     * supervisor for a queue the check refuses.
     */
    public static function isDedicatedQueue(string $queue): bool
    {
        return self::isSingleQueueName($queue) && ! in_array(strtolower($queue), self::queuesOfOtherJobs(), true);
    }

    /**
     * @return list<string>
     */
    private static function queuesOfOtherJobs(): array
    {
        // config/horizon.php asks while configuration files are still being loaded,
        // before config/queue.php has been read.
        $connections = config('queue.connections') ?? (require config_path('queue.php'))['connections'];

        return array_values(array_map(strtolower(...), array_filter([
            'default',
            config('benchmarks.queue'),
            ...array_column((array) $connections, 'queue'),
        ], is_string(...))));
    }

    public function role(): string
    {
        return strtolower(trim((string) config('ai_credentials.process_role', self::ROLE_WEB)));
    }

    /**
     * Production always needs the guarantees; elsewhere they can be switched off.
     */
    public function requiresGuarantees(): bool
    {
        return app()->isProduction() || (bool) config('ai_credentials.require_deployment_guarantees', true);
    }

    /**
     * Whether teams can store keys here. Every check must pass.
     */
    public function canStoreKeys(): bool
    {
        return $this->failures() === [];
    }

    /**
     * Whether this process may decrypt team keys: every check passes, and where the
     * guarantees are required the process is a worker.
     */
    public function canUseKeys(): bool
    {
        return $this->canStoreKeys() && ($this->role() === self::ROLE_WORKER || (! config('ai_credentials.vault.enabled') && ! $this->requiresGuarantees()));
    }

    /**
     * Whether this process may rewrite stored keys (ai-credentials:reencrypt). It
     * needs everything canUseKeys() needs except healthy stored keys, because
     * repairing those is what the command is for.
     */
    public function canMaintainKeys(): bool
    {
        if (config('ai_credentials.vault.enabled')) {
            return false;
        }

        $failed = array_filter($this->checks(), static fn (array $check): bool => ! $check['ok'] && $check['name'] !== self::STORED_KEYS_CHECK);

        return $failed === [] && (! $this->requiresGuarantees() || $this->role() === self::ROLE_WORKER);
    }

    /**
     * Whether this process may open stored keys only to count how many open
     * (ai-credentials:verify-stored). Where the guarantees are required it must be
     * a worker with a matched sealing key pair. It needs no attestation, queue or
     * provider: the restore drill runs it before restore-tested can be attested.
     */
    public function canVerifyStoredKeys(): bool
    {
        if (config('ai_credentials.vault.enabled')) {
            return false;
        }

        $failed = array_filter($this->checks(), static fn (array $check): bool => ! $check['ok'] && in_array($check['name'], self::KEY_MATERIAL_CHECKS, true));

        return $failed === [] && (! $this->requiresGuarantees() || $this->role() === self::ROLE_WORKER);
    }

    /**
     * @return list<string> what keeps team keys switched off; never contains key material
     */
    public function failures(): array
    {
        return array_values(array_map(
            static fn (array $check): string => $check['name'].': '.$check['detail'],
            array_filter($this->checks(), static fn (array $check): bool => ! $check['ok']),
        ));
    }

    /**
     * @return list<array{name: string, ok: bool, detail: string}>
     */
    public function checks(): array
    {
        $remote = (bool) config('ai_credentials.vault.enabled');
        $checks = [
            $this->check('Enabled', (bool) config('ai_credentials.enabled', false), 'AI_CREDENTIALS_ENABLED is on.', 'AI_CREDENTIALS_ENABLED is off.'),
        ];
        if ($remote) {
            $pin = (string) config('ai_credentials.vault.public_key');
            $key = openssl_pkey_get_public("-----BEGIN PUBLIC KEY-----\n".chunk_split($pin, 64, "\n").'-----END PUBLIC KEY-----');
            $details = $key ? openssl_pkey_get_details($key) : false;
            $checks[] = $this->check('Vault public key', $details && $details['type'] === OPENSSL_KEYTYPE_RSA && $details['bits'] >= 3072, 'Configured.', 'Set a base64 DER RSA public key (3072 bits or more).');
            $checks[] = $this->workerQueueCheck();
            $checks[] = $this->check('Asynchronous vault queue', in_array(config('queue.connections.'.config('queue.default').'.driver'), ['redis', 'database'], true), 'Configured.', 'Use Redis or database queue workers.');
            $checks[] = $this->guarded('Vault isolation', function (): array {
                if ($this->keys->isConfigured() || $this->keys->holdsSealingPrivateKey()) {
                    return [false, 'Remove local credential secrets before enabling the private vault.'];
                }
                if ($this->role() === self::ROLE_WORKER) {
                    app(PrivateVaultClient::class)->options();
                } elseif ($this->role() !== self::ROLE_WEB || config('ai_credentials.vault.key') || config('ai_credentials.vault.cert')) {
                    return [false, 'Only isolated workers may have a vault client identity.'];
                }

                return [true, 'Private vault role configured.'];
            });
            $checks[] = $this->check(self::STORED_KEYS_CHECK, ! TeamAiProviderKey::query()->whereNotNull('encrypted_key')->exists(), 'Only credential references are stored.', 'Remove local keys before switching to the vault.');
        } else {
            $checks[] = $this->guarded('Master key', fn (): array => $this->keys->isConfigured()
                ? [true, 'Configured ('.$this->keys->current()['id'].').']
                : [false, 'Not configured.']);
        }

        if (! $this->requiresGuarantees()) {
            return $checks;
        }

        $role = $this->role();

        $checks[] = $this->check('Debug mode', ! config('app.debug'), 'APP_DEBUG is off.', 'APP_DEBUG is on; error pages and dumps could show request data.');
        $checks[] = $this->check('Process role', in_array($role, [self::ROLE_WEB, self::ROLE_WORKER], true), "This process is a {$role}.", 'AI_CREDENTIALS_PROCESS_ROLE must be web or worker.');
        if (! $remote) {
            $checks[] = $this->guarded('Sealing public key', fn (): array => ($public = $this->keys->sealingPublicKey()) === null
                ? [false, 'Not configured; every process with the master key could decrypt stored keys.']
                : [true, 'Configured ('.$public['id'].').']);

            $checks[] = $role === self::ROLE_WORKER
                ? $this->guarded('Sealing private key', fn (): array => $this->keys->sealingKeysMatch()
                    ? [true, 'Belongs to the sealing public key.']
                    : [false, 'Missing, or it does not belong to the configured sealing public key.'])
                : $this->guarded('Sealing private key', fn (): array => $this->keys->holdsSealingPrivateKey()
                    ? [false, 'Present in a web process. Only workers may hold it.']
                    : [true, 'Not in this process, as required for a web process.']);

            $checks[] = $this->workerQueueCheck();
            $checks[] = $this->storedKeysCheck($role);
        }

        if ($role !== self::ROLE_WORKER) {
            $checks[] = $this->check(
                'Session cookies',
                config('session.secure') === true,
                'Browsers send the session over HTTPS only.',
                'SESSION_SECURE_COOKIE must be on; otherwise a browser would also send its session, and a key with it, over plain HTTP.',
            );
        }
        $checks[] = $this->check(
            'External services',
            ! ExternalServiceMode::current()->usesMocks(),
            'Keys are verified with the real providers.',
            'External services run in mock mode, which accepts any key as valid. Team keys need EXTERNAL_SERVICES_MODE=live.',
        );
        if ($remote && $this->transport->requiresPostQuantum()) {
            $checks[] = $this->check('Outbound hybrid TLS', false, '', 'The vault does not attest provider TLS groups.');
        } elseif ($this->transport->requiresPostQuantum()) {
            $checks[] = $this->check('Outbound hybrid TLS', $this->transport->supportsPostQuantum(), $this->transport->tlsLibrary().' supports '.ProviderTransport::POST_QUANTUM_GROUP.'; team keys are sent only over it.', $this->transport->tlsLibrary().' cannot negotiate '.ProviderTransport::POST_QUANTUM_GROUP.'; OpenSSL 3.5 or newer is needed behind PHP curl, or switch AI_CREDENTIALS_REQUIRE_PQ_OUTBOUND off.');
        }

        $attestations = self::ATTESTATIONS;
        if ($remote) {
            $attestations['isolated-workers'] = 'Only dedicated AI workers consume this queue and can connect to the vault. Only the vault holds decryption keys and database access to credentials.';
            $attestations['restore-tested'] = 'The vault verify-stored command passed against a restored vault database with separately backed up key material.';
        }

        if ((bool) config('ai_credentials.transport.require_post_quantum_inbound', false)) {
            $checks[] = $this->guarded('Edge secret', fn (): array => strlen((string) $this->keys->edgeSecret()) >= self::MINIMUM_EDGE_SECRET_LENGTH
                ? [true, 'Configured.']
                : [false, 'AI_CREDENTIALS_EDGE_SECRET must hold at least '.self::MINIMUM_EDGE_SECRET_LENGTH.' characters; without it the key exchange header cannot be trusted.']);
            $attestations += self::HYBRID_INBOUND_ATTESTATIONS;
        }

        $attested = $this->attested();

        foreach ($attestations as $name => $meaning) {
            $checks[] = $this->check("Attested: {$name}", in_array($name, $attested, true), $meaning, "Not listed in AI_CREDENTIALS_ATTESTATIONS. {$meaning}");
        }

        return $checks;
    }

    /**
     * The queue must be one queue that nothing else uses: a key worker that also
     * consumed the application's or the benchmarks' queue would run their jobs in
     * the process that holds the sealing private key.
     *
     * @return array{name: string, ok: bool, detail: string}
     */
    private function workerQueueCheck(): array
    {
        $queue = (string) self::workerQueue();

        return match (true) {
            $queue === '' => $this->check('Worker queue', false, '', 'AI_CREDENTIALS_WORKER_QUEUE must name a queue of its own.'),
            ! self::isSingleQueueName($queue) => $this->check('Worker queue', false, '', 'AI_CREDENTIALS_WORKER_QUEUE must be one queue name made of letters, digits, ".", ":", "_" and "-", not a list.'),
            ! self::isDedicatedQueue($queue) => $this->check('Worker queue', false, '', "AI_CREDENTIALS_WORKER_QUEUE names [{$queue}], which other jobs use. It must be a queue of its own."),
            default => $this->check('Worker queue', true, "Jobs that need team keys run on [{$queue}].", ''),
        };
    }

    /**
     * Every stored key must be sealed and encrypted under a master key this process
     * knows; a worker must also hold the private key each one is sealed to. One
     * key stored without sealing would be readable by every process with the
     * master key, so it switches the feature off until ai-credentials:reencrypt,
     * run on a worker, has sealed it.
     *
     * @return array{name: string, ok: bool, detail: string}
     */
    private function storedKeysCheck(string $role): array
    {
        try {
            $headers = TeamAiProviderKey::query()->toBase()
                ->selectRaw('substr(encrypted_key, 1, '.TeamKeyCipher::HEADER_LENGTH.') as header')
                ->distinct()
                ->pluck('header');

            foreach ($headers as $header) {
                $ids = TeamKeyCipher::keyIds((string) $header);

                $problem = match (true) {
                    $ids === null => 'A stored key has an unknown format.',
                    $ids['sealing'] === null => 'A stored key is not sealed. Run ai-credentials:reencrypt on a worker.',
                    $this->keys->find($ids['master']) === null => 'A stored key was encrypted with a master key that is not configured.',
                    $role === self::ROLE_WORKER && $this->keys->findSealingKeyPair($ids['sealing']) === null => 'A stored key is sealed to a private key this worker does not hold.',
                    default => null,
                };

                if ($problem !== null) {
                    return $this->check(self::STORED_KEYS_CHECK, false, '', $problem);
                }
            }
        } catch (KeyVaultUnavailableException $exception) {
            return $this->check(self::STORED_KEYS_CHECK, false, '', $exception->getMessage());
        } catch (Throwable) {
            return $this->check(self::STORED_KEYS_CHECK, false, '', 'The stored keys could not be inspected.');
        }

        return $this->check(self::STORED_KEYS_CHECK, true, 'Every stored key is sealed and uses key material this process knows.', '');
    }

    /**
     * @return list<string>
     */
    private function attested(): array
    {
        return preg_split('/[\s,]+/', strtolower((string) config('ai_credentials.attestations')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /**
     * @return array{name: string, ok: bool, detail: string}
     */
    private function check(string $name, bool $ok, string $passed, string $failed): array
    {
        return ['name' => $name, 'ok' => $ok, 'detail' => $ok ? $passed : $failed];
    }

    /**
     * @param  callable(): array{0: bool, 1: string}  $inspect
     * @return array{name: string, ok: bool, detail: string}
     */
    private function guarded(string $name, callable $inspect): array
    {
        try {
            [$ok, $detail] = $inspect();
        } catch (KeyVaultUnavailableException $exception) {
            [$ok, $detail] = [false, $exception->getMessage()];
        }

        return ['name' => $name, 'ok' => $ok, 'detail' => $detail];
    }
}

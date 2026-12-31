<?php

return [
    /*
    | Teams can bring their own AI provider key only when this is switched on. It is
    | off by default: a deployment has to opt in, and in production it must also meet
    | every deployment guarantee below (php artisan ai-credentials:check).
    */
    'enabled' => (bool) env('AI_CREDENTIALS_ENABLED', false),

    'vault' => [
        'enabled' => (bool) env('AI_CREDENTIALS_VAULT_ENABLED', false),
        'public_key' => env('AI_CREDENTIALS_VAULT_PUBLIC_KEY'),
        'url' => env('AI_CREDENTIALS_VAULT_URL'),
        'ca' => env('AI_CREDENTIALS_VAULT_CA'),
        'cert' => env('AI_CREDENTIALS_VAULT_CERT'),
        'key' => env('AI_CREDENTIALS_VAULT_KEY'),
    ],

    /*
    | With the guarantees required, team keys are stored and used only when sealing,
    | separated workers on a queue of their own, live provider verification and the
    | attestations below are all in place. Production always requires them, whatever
    | this says. Switch it off for local development and tests only.
    */
    'require_deployment_guarantees' => (bool) env('AI_CREDENTIALS_REQUIRE_DEPLOYMENT_GUARANTEES', true),

    /*
    | What this process is allowed to do with team keys. "web" stores keys and must
    | not hold the sealing private key. "worker" is the only role that decrypts them;
    | give it to the isolated queue workers and to nothing else.
    */
    'process_role' => env('AI_CREDENTIALS_PROCESS_ROLE', 'web'),

    /*
    | Guarantees the application cannot observe from inside. An operator lists each
    | one after checking it (comma separated):
    |   isolated-workers        only the dedicated worker deployment consumes the
    |                           worker queue and mounts the sealing private key
    |   https-only-ingress      the edge and ingress serve the application over HTTPS
    |                           only, set X-Forwarded-Proto themselves, and the origin
    |                           accepts traffic from them only
    |   no-body-capture         edge, ingress and monitoring may log routine metadata
    |                           such as User-Agent. Never capture the key endpoint’s
    |                           body, raw headers, cookies, auth or key-bearing fields
    |   restore-tested          ai-credentials:verify-stored passed against a restored
    |                           backup with the key material from the secret store
    | Needed only with AI_CREDENTIALS_REQUIRE_PQ_INBOUND switched on:
    |   hybrid-tls-to-origin    every hop from the edge to this application, including
    |                           internal proxies, negotiates a hybrid post-quantum
    |                           group, and the origin accepts traffic from the edge only
    */
    'attestations' => env('AI_CREDENTIALS_ATTESTATIONS'),

    /*
    | Master key that encrypts team-owned AI provider keys: 32 random bytes, base64
    | encoded (php artisan ai-credentials:generate-keys). It is deliberately not
    | APP_KEY. Without it, teams cannot store keys at all.
    |
    | Prefer the *_FILE variants (a mounted secret file): the value then never sits
    | in the process environment or in the cached config file.
    */
    'master_key' => env('AI_CREDENTIALS_MASTER_KEY'),
    'master_key_file' => env('AI_CREDENTIALS_MASTER_KEY_FILE'),

    /*
    | Former master keys, comma or newline separated, still accepted for decryption
    | until ai-credentials:reencrypt has rewritten every stored key.
    */
    'previous_master_keys' => env('AI_CREDENTIALS_PREVIOUS_MASTER_KEYS'),
    'previous_master_keys_file' => env('AI_CREDENTIALS_PREVIOUS_MASTER_KEYS_FILE'),

    /*
    | Second layer that separates storing from using. Every stored key is sealed to
    | the public key, and only a process that holds the matching private key (a
    | worker) can decrypt. Web processes get the public key only. Each stored key
    | records which sealing key it was sealed to; former private keys stay listed
    | until ai-credentials:reencrypt, run on a worker, has resealed every stored key.
    */
    'sealing' => [
        'public_key' => env('AI_CREDENTIALS_SEALING_PUBLIC_KEY'),
        'private_key' => env('AI_CREDENTIALS_SEALING_PRIVATE_KEY'),
        'private_key_file' => env('AI_CREDENTIALS_SEALING_PRIVATE_KEY_FILE'),
        'previous_private_keys' => env('AI_CREDENTIALS_PREVIOUS_SEALING_PRIVATE_KEYS'),
        'previous_private_keys_file' => env('AI_CREDENTIALS_PREVIOUS_SEALING_PRIVATE_KEYS_FILE'),
    ],

    'worker' => [
        /*
        | The queue for jobs that may need a team's key (translation and batch
        | polling jobs). With the deployment guarantees required it must be one
        | queue name, not a list, that no other job uses, consumed only by the
        | isolated workers.
        */
        'queue' => env('AI_CREDENTIALS_WORKER_QUEUE'),

        /*
        | Optional signed wake endpoint on a hibernating ai-worker environment.
        | When both wake_url and wake_secret (32+ chars) are configured, dispatching
        | to the worker queue wakes the worker immediately and ai-worker:keep-awake
        | keeps it awake until the queue drains.
        */
        'wake_url' => env('AI_WORKER_WAKE_URL'),
        'wake_secret' => env('AI_WORKER_WAKE_SECRET'),
        'wake_timeout_seconds' => (int) env('AI_WORKER_WAKE_TIMEOUT_SECONDS', 5),
        'wake_cooldown_seconds' => (int) env('AI_WORKER_WAKE_COOLDOWN_SECONDS', 15),
        'keep_awake_interval_seconds' => (int) env('AI_WORKER_KEEP_AWAKE_INTERVAL_SECONDS', 90),
        'keep_awake_retry_seconds' => (int) env('AI_WORKER_KEEP_AWAKE_RETRY_SECONDS', 15),
        'keep_awake_lookahead_seconds' => (int) env('AI_WORKER_KEEP_AWAKE_LOOKAHEAD_SECONDS', 90),
    ],

    /*
    | From the browser, a key is accepted over HTTPS only wherever the deployment
    | guarantees are required. Behind a TLS-terminating proxy the application learns
    | that from X-Forwarded-Proto, so list the proxy in TRUSTED_PROXIES
    | (config/trustedproxy.php) and switch SESSION_SECURE_COOKIE on.
    |
    | To its provider, a team's key always travels over HTTPS with certificate and host
    | verification, to the provider's own host only, and never follows a redirect. Hybrid
    | post-quantum TLS on top of that is optional and off by default, in both
    | directions. Once switched on it is enforced: everything it needs becomes a
    | deployment guarantee, and a connection without it is refused.
    */
    'transport' => [
        /*
        | When enabled, requests that carry a team's key to its provider must negotiate
        | TLS 1.3 with the hybrid post-quantum group X25519MLKEM768 and fail otherwise.
        | This needs OpenSSL 3.5 or newer behind PHP's curl (ai-credentials:check).
        */
        'require_post_quantum_outbound' => (bool) env('AI_CREDENTIALS_REQUIRE_PQ_OUTBOUND', false),

        /*
        | When enabled, a team key is only accepted from a browser connection whose TLS
        | key exchange group, reported by the edge in the header below, is a hybrid
        | post-quantum group. Cloudflare: a request header transform rule that sets the
        | header to cf.tls_client_key_exchange_group. nginx: $ssl_curve. It also needs
        | the edge secret below and the hybrid-tls-to-origin attestation.
        */
        'require_post_quantum_inbound' => (bool) env('AI_CREDENTIALS_REQUIRE_PQ_INBOUND', false),
        'inbound_key_exchange_header' => env('AI_CREDENTIALS_INBOUND_KEX_HEADER', 'X-TLS-Key-Exchange-Group'),

        /*
        | Proof that a request came through the edge: the edge overwrites the header
        | below with this secret on every request. Without a matching value the key
        | exchange header is ignored, because anyone could have sent it.
        */
        'edge_secret' => env('AI_CREDENTIALS_EDGE_SECRET'),
        'edge_secret_file' => env('AI_CREDENTIALS_EDGE_SECRET_FILE'),
        'edge_secret_header' => env('AI_CREDENTIALS_EDGE_SECRET_HEADER', 'X-Edge-Authentication'),
    ],

    'verification' => [
        'timeout_seconds' => (int) env('AI_CREDENTIALS_VERIFICATION_TIMEOUT_SECONDS', 10),
        'retries' => 3,
        'retry_delay_milliseconds' => (int) env('AI_CREDENTIALS_VERIFICATION_RETRY_DELAY_MS', 250),
    ],
];

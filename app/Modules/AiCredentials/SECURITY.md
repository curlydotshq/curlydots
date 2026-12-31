# Team AI provider keys: threat model and deployment requirements

A team can store its own OpenAI, Anthropic or Gemini API key. That key can spend the
customer's money, so this module treats a leak as the worst incident the product can
have. This file says what is protected, how, what proves it, and what is not.

The feature is **off by default** (`AI_CREDENTIALS_ENABLED`). In production it also
stays off until every deployment guarantee below is met; `php artisan
ai-credentials:check` lists what is missing and exits non-zero.

## Scope: post-quantum protection

- **At rest: post-quantum safe.** Stored keys are protected by AES-256-GCM and
  HKDF-SHA256 only. Symmetric primitives at 256 bits hold against known quantum attacks.
- **In transit: classical TLS by default.** Hybrid post-quantum TLS is deferred. It is
  optional and off by default in both directions, also in production. A team's key
  travels over HTTPS only: from the browser the application refuses a key that did not
  arrive over HTTPS, and to the provider it verifies certificate and host. Someone who
  records that traffic today and breaks classical key exchange later can read the key.
  The mitigation is to rotate the key at the provider.
- **Opt-in hybrid TLS is enforced once switched on.**
  `AI_CREDENTIALS_REQUIRE_PQ_OUTBOUND=true` restricts provider requests to TLS 1.3 with
  `X25519MLKEM768`; a connection without it fails, and the deployment check then needs
  OpenSSL 3.5 or newer behind PHP curl. `AI_CREDENTIALS_REQUIRE_PQ_INBOUND=true` accepts
  a key only when the edge reports a hybrid group; the deployment check then needs an
  edge secret of at least 32 characters and the `hybrid-tls-to-origin` attestation.
- The sealed-box layer is classical X25519. It separates processes from each other; it
  is not what protects stored data.

## What the application guarantees

1. The key is write-only. No API response, page, MCP tool, export or admin view returns
   it or its ciphertext. People see the provider, the last four characters and a status.
2. The key is stored only as ciphertext that a database or backup thief cannot open.
3. In production only a worker process can decrypt it; web processes can store but not
   read. A sealed key is never rewritten without sealing, by any code path.
4. The plaintext leaves the process only in the auth header of a request to the chosen
   provider's own host, over HTTPS with verified certificates, never following a
   redirect.
5. A team's key is used only for that team. A request or batch that was authorized for
   one stored key is sent and polled with that key only. When the key is replaced or
   removed, the batch is given up and its translations are requested again as new work,
   with the team's current credentials and a fresh spending and plan check.
6. In production a key is accepted from the browser over HTTPS only, and the page sends
   it with redirects refused, so no answer can make the browser send it elsewhere.
7. A team with a stored key never falls back to the platform key silently: not when the
   key is rejected, not when it cannot be decrypted, and not when the team's plan no
   longer includes it. A team that returns to the platform key by removing its key
   passes the spending check for that very request.
8. No database query carries a key this process decrypted or received.

The key and the content sent with it go to the chosen provider only. Verification of a
new key calls that provider's `/models` endpoint and nothing else. In mock mode nothing
is verified, so a deployment with the guarantees required refuses to store keys there.

The owner's model picker needs the provider's `/models` list for the stored key. The web
process queues `FetchTeamAiModelsJob` for the key worker and reads model names from the
cache, so it still never opens a key. With the private vault, the vault has to allow
`GET /models`; an older vault answers 403 and the picker reports that the list could not
be loaded.

## Attackers and what stops them

| Attacker | Stopped by | Remaining risk |
|---|---|---|
| Reads the database, a dump or a backup | AES-256-GCM per record, key derived with HKDF-SHA256 from a 256-bit master key that is not in the database; team and provider are authenticated, so a row copied to another team does not decrypt | None without the master key. Keep backups and the master key in different places |
| Records traffic today, decrypts with a quantum computer later | Storage is quantum-safe. Transit is not by default; opt-in hybrid TLS closes it per direction | Keys sent while hybrid TLS is off. With inbound hybrid TLS on, hops between edge and application are attested by the operator, not measured |
| Compromises a web process | Web processes hold the master key and the sealing public key only. Stored keys are sealed to the worker's key; the web role refuses to decrypt, to re-encrypt and to verify stored keys even if it obtains the private key; the cipher refuses to write an unsealed key or to remove a sealing | Keys submitted while the attacker is present pass through that process in plaintext |
| Compromises a worker process or its host | Nothing. It must decrypt to call the provider | Every stored key. Mitigations are isolation, a small worker surface, and provider-side spending limits |
| Team member, admin or superadmin using the product | Write-only API; only the owner, in a browser session, can store or remove; personal access tokens are refused whatever their abilities | An owner can replace the key with their own |
| Holder of a leaked personal access token or MCP client | `RequireBrowserSession` on store and remove; MCP tools expose nothing about keys | Can read provider, last four characters and status |
| Reads logs, Slack alerts, failed jobs, Horizon | See leak paths below | Text shaped unlike a provider key that this process never decrypted is not recognized |
| Operator with shell on a worker and the key material | Nothing in the application | Restrict access; consider a KMS or HSM so the master key never leaves it |
| Malicious or compromised provider, or a tampered response | Redirects are never followed; a team key is refused for any host but the provider's; provider-supplied result URLs are not requested with the key; provider-chosen IDs are checked for keys before they are stored; a query that carries the key is not run | The provider itself always holds the key |
| Network attacker between browser and application | A key is refused unless the request arrived over HTTPS (directly, or `X-Forwarded-Proto` from a proxy in `TRUSTED_PROXIES`); session cookies are HTTPS-only, so a browser sends no authenticated plain-HTTP request; the page withholds the form on a connection the server did not see as HTTPS and refuses redirects when it submits | A key typed into a page that was itself served over plain HTTP is already exposed when the server refuses it; HSTS at the edge prevents that, and the refusal tells the owner to revoke the key. The proxy's header is trusted, see `https-only-ingress` |
| Misconfigured deployment | One failed check switches the feature off: a queue list, a shared queue, mock services, a stored key without sealing, session cookies that may travel over HTTP, a missing attestation. A key worker with a shared or malformed queue gets no Horizon supervisor | Attestations are the operator's word. See "What is not protected" |

## Leak paths and how each is closed

| Path | Closed by | Proof (tests) |
|---|---|---|
| API responses, frontend state | Model hides the ciphertext and has no decrypting cast; response data has no key field | `KeyLeakTest`, `TeamAiProviderKeyApiTest` |
| Request input, raw body, PHP superglobals, validation errors, flashed session | `ShieldProviderKey` runs before every other middleware and moves the key into a `SecretString`; the validator never receives it; a key in the URL is refused | `KeyLeakTest` "the key is out of the request…", "a key sent in the URL…" |
| Dumps, `var_export`, serialization, queue payloads, cache | `SecretString` and `AiProviderCredentials` keep the value outside the object and throw on serialize and clone | `SecretStringTest`, `KeyLeakTest` |
| Stack traces | `zend.exception_ignore_args=1` | `KeyLeakTest` |
| Logs on every channel, including Slack attachments, on-demand channels and the emergency logger | `RedactingLogManager` redacts every record before any handler sees it and the formatted output again; it is the log manager, so no channel can opt out. It knows decrypted team keys, the platform's keys and key shapes | `KeyLeakTest` "every configured log channel…", "the Slack channel…", "the emergency logger…", "the platform keys are redacted…" |
| `failed_jobs`, Horizon | Exception chains are redacted before failed-job listeners run | `KeyLeakTest`, `TeamKeyPipelineLeakTest` |
| Provider errors that echo the key | Redaction of known keys and of key and auth-header shapes | `TeamKeyPipelineLeakTest` |
| A provider response that contains the key ending up as a translation | `AiTranslationResultWriter` discards it | `TeamKeyPipelineLeakTest` "a translation that contains the team key…" |
| Provider-chosen IDs (response, request, batch and file IDs) stored in the ledger or the batch table, or placed in a URL | Two layers. The pipeline (`AiUsageFieldFilter` and the batch gateways, PR #20) keeps an ID only when it has the provider's format and `AiSecretDetector` finds no key in it; this module binds the detector to `SecretRedactor`, which knows decrypted team keys. Under that, `DatabaseKeyGuard` refuses every query that carries a known key | `KeyLeakTest` "no query can carry a key…", "the usage ledger never stores…", "the detector…"; `TeamKeyPipelineLeakTest` "a provider that echoes the key as its response ID…", "…as the batch ID…" |
| Any other write of the key to the database | `DatabaseKeyGuard` inspects the SQL and bindings of every query on every connection while the process knows a key. It throws; the query does not run | `KeyLeakTest` "no query can carry a key…" (Eloquent, query builder, mass update, raw SQL, base64 and URL-encoded forms) |
| Redirects and provider-supplied URLs | `ProviderTransport`: no redirects, host allowlist | `TeamKeyPipelineLeakTest` |
| Plain HTTP from the browser | `InboundTransport::isEncrypted()` wherever the guarantees are required; `Session cookies` deployment check | `TeamAiProviderKeyApiTest` "where the guarantees are required, a key is accepted over HTTPS only" (forwarded header from an untrusted address included), `KeyDeploymentTest` "a ready production deployment accepts no key over plain HTTP…" |
| A redirect answer to the key submission (307 or 308 resend the body) | The page submits with `redirect: "error"` | `frontend/tests/aiProviderKey.test.mjs`: against a 307 and a 308 the save fails and the redirect target receives nothing |
| Wrong key for a batch after rotation | Each batch stores the key version; poll and submit resolve only that version | `TeamKeyPipelineLeakTest` "a batch whose key was replaced…" |
| Platform key spent without a decision after a key removal | `AiTranslationClient` asks the spend gate for the credentials it sends with. The price check for those credentials is the pipeline's (`AiTranslationPriceGuard`, PR #20) | `TeamKeyPipelineLeakTest` "a team that removes its key…" |
| Platform key used for a team whose plan lost the entitlement | The resolver throws `plan_required` for a stored key without entitlement; it never returns platform credentials | `TeamKeyEntitlementTest`, `TeamKeyPipelineLeakTest` "a team whose plan no longer includes…" |
| A batch submitted on the team's key after the plan stopped including it | Submitting asks for the team's credentials as new work first, then for the pinned key | `TeamKeyPipelineLeakTest` "a batch is not submitted on a key the team's plan stopped including…" |
| Other jobs running in the process that holds the sealing private key | `config/horizon.php` and the deployment check share one rule (`KeyDeployment::isDedicatedQueue`): a shared or malformed queue gives the key worker no supervisor | `KeyDeploymentTest` "jobs that may need a team key run on the worker queue…" |
| Sealing removed by a maintenance command | `reencrypt` needs a process that passes every check but stored-key health; `verify-stored` needs a worker with the matched sealing key pair; the cipher refuses to re-encrypt a sealed key without a sealing public key | `KeyDeploymentTest` "the maintenance commands refuse…", `AiCredentialCommandsTest` "a sealed key is never rewritten…" |
| Key generation output in CI or deploy logs | `ai-credentials:generate-keys` writes owner-only files and prints no key material | `AiCredentialCommandsTest` |
| Packages that record requests, jobs or exceptions | A test fails when one is installed | `KeyLeakTest` |
| MCP tools | They expose nothing about keys | `KeyLeakTest` |

## What changes when a team replaces or removes its key

- The old ciphertext is deleted at once.
- Batches submitted with the old key are given up without another provider request: the
  application no longer has that key, and the new one may belong to another account.
  Their translations are requested again as standard requests with the team's current
  credentials, after a fresh spending check when those are the platform's. The batch may
  still finish at the provider on the old account; the customer can cancel it there.
- A late rejection of the old key never marks the new key rejected.

## Plans on the hosted version

`TeamKeyEntitlement::allows($team)` decides whether a team's plan includes using its own
key. It is asked when a key is stored, before new work starts on a stored key, and again
right before a batch is submitted.

- Self-hosted (billing disabled): every team is allowed.
- Hosted (billing enabled): the billing module binds the implementation that knows the
  plan and the payment state. Until it does, the default refuses every team, so a
  missing binding switches hosted team keys off.
- A team that loses the entitlement keeps its stored key. The key is not decrypted, the
  team's AI requests stop with `plan_required`, and nothing runs on the platform's key
  in their place. The owner can remove the key at any time; from then on the team uses
  the platform's key under the usual spending check.
- A batch the provider already accepted is still polled and collected, so work the
  customer's provider has been paid for is not thrown away. Nothing new is submitted.
- Requests on a team's key are recorded with cost and billed amount 0. Nothing is
  debited per use.

## Deployment guarantees (required in production)

Checked by the application on every store and every decrypt:

- `AI_CREDENTIALS_ENABLED=true`, a valid master key, `APP_DEBUG=false`.
- A sealing public key. Web role: no sealing private key in the process. Worker role: a
  private key that belongs to the configured public key.
- `AI_CREDENTIALS_WORKER_QUEUE` is one queue name, not a list, and no other job uses it
  (not `default`, not the benchmark queue, not a queue connection's own queue).
  Translation and batch polling jobs run on it; a Horizon started with
  `AI_CREDENTIALS_PROCESS_ROLE=worker` runs only that queue, and nothing at all when
  the setting is missing, malformed or names a queue other jobs use. Every other
  Horizon never runs it.
- Web role: `SESSION_SECURE_COOKIE` is on. The application also has to see HTTPS:
  behind a TLS-terminating proxy, list that proxy in `TRUSTED_PROXIES`. Without it every
  request looks like plain HTTP and every key is refused.
- External services are live. The mock accepts any key as valid.
- Every stored key is sealed and encrypted under a master key the process knows; a
  worker also holds the private key each one is sealed to. One unsealed key switches
  the feature off until `ai-credentials:reencrypt` on a worker has sealed it.
- Only where hybrid TLS is switched on: OpenSSL 3.5 or newer (outbound); an edge secret
  of at least 32 characters and `hybrid-tls-to-origin` (inbound).

Attested by the operator in `AI_CREDENTIALS_ATTESTATIONS`, because the application
cannot see them: `isolated-workers`, `https-only-ingress`, `no-body-capture`,
`restore-tested`. Their meaning is in `config/ai_credentials.php`.
For `no-body-capture`, allow routine access metadata such as User-Agent only.
Exclude request bodies, raw header dumps, cookies, Authorization and key-bearing
headers from edge, ingress and error logs. Check error reporting settings and
probe with synthetic markers before attesting. Never put keys in URLs or metadata.
The application's own error reports (`config/sentry.php`) pass `ErrorEventScrubber`,
which removes keys, request headers, bodies and query strings, and database values.

Run `php artisan ai-credentials:check` in each web and worker deployment before it
takes traffic, for example as an init container. It also connects to each provider with
the options a team's key is sent with, and without a key. `--skip-handshake` is for
offline diagnosis: where the guarantees are required it exits 2 and never reports the
deployment as ready.

## Key rotation and restore

`ai-credentials:reencrypt` rewrites stored keys, so in production it runs on a worker
that passes every check except stored-key health. `ai-credentials:verify-stored` only
counts how many stored keys open, so it needs a worker with the matched sealing key pair
and nothing else: no attestation, queue or provider. That is what lets the first restore
drill run before `restore-tested` is attested.

1. Master key: set the new key, list the old one in
   `AI_CREDENTIALS_PREVIOUS_MASTER_KEYS`, run `ai-credentials:reencrypt`, then
   `ai-credentials:verify-stored`, then drop the old key.
2. Sealing key pair: give workers the new private key and list the old one in
   `AI_CREDENTIALS_PREVIOUS_SEALING_PRIVATE_KEYS`, give every process the new public key,
   run `ai-credentials:reencrypt` on a worker, then `ai-credentials:verify-stored`, then
   drop the old private key. `verify-stored` exits 2 while any stored key still needs
   old key material and 1 when a stored key does not open.
3. Restore drill: restore a backup into an isolated environment, mount the key material
   from the secret store, set `AI_CREDENTIALS_ENABLED=true` and
   `AI_CREDENTIALS_PROCESS_ROLE=worker`, run `ai-credentials:verify-stored`. Only then
   list `restore-tested` in production.

## What is not protected

- A compromised worker, or anyone with the worker's key material and the database.
- Traffic recorded today and decrypted by a quantum computer later, while hybrid TLS is
  off (the default).
- Memory of live processes. PHP cannot reliably wipe strings; `SecretString` zeroes its
  copy, HTTP clients keep theirs until the request ends.
- `php://input` can still be read by code that bypasses the request object. Nothing in
  this application does; body capture at the edge or in monitoring is an attestation.
- The application learns about HTTPS from the proxy in front of it. A proxy that
  forwards plain HTTP as HTTPS, or an origin that others can reach directly while
  `TRUSTED_PROXIES` is `*`, defeats the check; `https-only-ingress` attests neither is so.
- A browser that sends a key over plain HTTP has exposed it before the server answers.
  HSTS at the edge is what prevents the request.
- Attestations are statements, not measurements. Worker isolation, secret mounts,
  disabled body capture and the restore drill need their own evidence from the cluster.
- The production image is not shown to work until `ai-credentials:check` has passed in
  it, in both roles, including the provider handshakes.
- With inbound hybrid TLS on, the report covers the browser-to-edge connection only.
  The page withholds the form until the server has seen a hybrid connection, but a
  browser could still fall back on a later connection; the server then refuses the key
  and tells the owner to revoke it.
- The provider's own handling of the key.

<?php

namespace App\Modules\AiCredentials\Services;

use Illuminate\Http\Request;

/**
 * How a key travels from the browser to the application. HTTPS is always required
 * where the deployment guarantees are. On top of that, an operator may require
 * post-quantum key exchange, which the TLS-terminating edge reports in a request
 * header. Anyone could send that header, so it only counts when the request also
 * carries the secret the edge adds to everything it forwards.
 */
class InboundTransport
{
    private const POST_QUANTUM_GROUPS = ['x25519mlkem768', 'secp256r1mlkem768', 'secp384r1mlkem1024'];

    public function __construct(
        private readonly MasterKeyRing $keys,
        private readonly KeyDeployment $deployment,
    ) {}

    public function requiresPostQuantum(): bool
    {
        return (bool) config('ai_credentials.transport.require_post_quantum_inbound', false);
    }

    /**
     * @return bool|null null when no trustworthy report about the key exchange exists
     */
    public function usedPostQuantum(Request $request): ?bool
    {
        if (! $this->cameThroughEdge($request)) {
            return null;
        }

        $group = $request->headers->get((string) config('ai_credentials.transport.inbound_key_exchange_header', 'X-TLS-Key-Exchange-Group'));

        if (! is_string($group) || trim($group) === '') {
            return null;
        }

        return in_array(strtolower(trim($group)), self::POST_QUANTUM_GROUPS, true);
    }

    /**
     * Whether the request arrived over HTTPS, as far as the application can tell:
     * directly, or by X-Forwarded-Proto from a proxy listed in TRUSTED_PROXIES.
     * Required wherever the deployment guarantees are, whatever is decided about
     * post-quantum key exchange. Local development may use plain HTTP.
     */
    public function isEncrypted(Request $request): bool
    {
        return $request->isSecure() || ! $this->deployment->requiresGuarantees();
    }

    public function accepts(Request $request): bool
    {
        return $this->isEncrypted($request)
            && (! $this->requiresPostQuantum() || $this->usedPostQuantum($request) === true);
    }

    /**
     * Without a configured edge secret nothing proves where a request came from. The
     * report is then believed only where the deployment guarantees are not required
     * (local development); in production it counts as unknown.
     */
    private function cameThroughEdge(Request $request): bool
    {
        $secret = $this->keys->edgeSecret();

        if ($secret === null) {
            return ! $this->deployment->requiresGuarantees();
        }

        $presented = $request->headers->get((string) config('ai_credentials.transport.edge_secret_header', 'X-Edge-Authentication'));

        return is_string($presented) && hash_equals($secret, $presented);
    }
}

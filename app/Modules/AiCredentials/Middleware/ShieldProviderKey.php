<?php

namespace App\Modules\AiCredentials\Middleware;

use App\Modules\AiCredentials\Support\SecretRedactor;
use App\Modules\AiCredentials\Support\SecretString;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Takes a submitted provider key out of the request before anything else runs:
 * before authentication, throttling, validation and every other middleware. From
 * then on the key exists only as a SecretString in the request attributes; the
 * parsed input, the raw body and PHP's own copies no longer hold it, so nothing
 * that inspects the request later (an error page, a request logger, an exception
 * reporter) can find it.
 *
 * A key in the URL is refused: URLs are written to access logs along the way.
 */
class ShieldProviderKey
{
    public const ATTRIBUTE = 'ai_credentials.submitted_key';

    private const FIELD = 'api_key';

    private const PATH = 'api/teams/*/ai-provider-key';

    public function __construct(private readonly SecretRedactor $redactor) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->is(self::PATH)) {
            return $next($request);
        }

        $inUrl = $request->query->all()[self::FIELD] ?? null;
        $submitted = $request->json()->all()[self::FIELD] ?? $request->request->all()[self::FIELD] ?? null;

        foreach ([$inUrl, $submitted] as $value) {
            if (is_string($value)) {
                $this->redactor->remember(trim($value));
            }
        }

        $this->scrub($request);

        if ($inUrl !== null) {
            abort(400, 'The API key was sent in the URL, where it gets written to logs. Nothing was stored. Revoke that key at the provider and submit a new one in Team Settings.');
        }

        if (is_string($submitted) && trim($submitted) !== '') {
            $request->attributes->set(self::ATTRIBUTE, new SecretString(trim($submitted)));
        }

        return $next($request);
    }

    private function scrub(Request $request): void
    {
        $request->query->remove(self::FIELD);
        $request->request->remove(self::FIELD);
        $request->json()->remove(self::FIELD);

        $body = $request->isJson()
            ? (string) json_encode($request->json()->all())
            : http_build_query($request->request->all());

        (function (string $body): void {
            $this->content = $body;
        })->call($request, $body);

        $query = http_build_query($request->query->all());
        $path = strtok((string) $request->server->get('REQUEST_URI', ''), '?') ?: '';

        $request->server->set('QUERY_STRING', $query);
        $request->server->set('REQUEST_URI', $query === '' ? $path : $path.'?'.$query);

        unset($_GET[self::FIELD], $_POST[self::FIELD], $_REQUEST[self::FIELD]);
    }
}

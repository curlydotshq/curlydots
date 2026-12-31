<?php

namespace App\Modules\Contact\Services;

use App\Enums\ExternalServiceMode;
use App\Modules\Contact\Exceptions\EmailDeliveryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sends plain-text email through Cloudflare Email Sending's REST API. A send only
 * counts as delivered when Cloudflare reports success and lists the recipient as
 * delivered or queued; redirects are never followed. In mock mode nothing leaves
 * the application and the log records only that a mock send happened, without
 * any address, subject or text.
 */
class CloudflareEmailClient
{
    /** @var list<int> */
    public const RETRY_BACKOFF_MS = [500, 1500];

    public function send(string $to, string $replyTo, string $subject, string $text): void
    {
        if (ExternalServiceMode::current()->usesMocks()) {
            Log::info('Mock email not sent through Cloudflare.');

            return;
        }

        $accountId = (string) config('services.cloudflare_email.account_id');

        try {
            $response = Http::withToken((string) config('services.cloudflare_email.api_token'))
                ->withoutRedirecting()
                ->acceptJson()
                ->timeout(10)
                ->connectTimeout(5)
                ->retry(self::RETRY_BACKOFF_MS, when: static fn (?Throwable $exception): bool => $exception instanceof ConnectionException
                    || ($exception instanceof RequestException && $exception->response->serverError()))
                ->post("https://api.cloudflare.com/client/v4/accounts/{$accountId}/email/sending/send", [
                    'from' => [
                        'address' => (string) config('mail.from.address'),
                        'name' => (string) config('mail.from.name'),
                    ],
                    'to' => [$to],
                    'reply_to' => $replyTo,
                    'subject' => $subject,
                    'text' => $text,
                ])
                ->throw();
        } catch (RequestException $exception) {
            throw new EmailDeliveryException(sprintf('Cloudflare Email Sending returned HTTP %d.', $exception->response->status()));
        } catch (ConnectionException) {
            throw new EmailDeliveryException('Cloudflare Email Sending could not be reached.');
        }

        if ($response->redirect()) {
            throw new EmailDeliveryException(sprintf('Cloudflare Email Sending redirected with HTTP %d.', $response->status()));
        }

        $accepted = array_map(mb_strtolower(...), array_filter([
            ...(array) $response->json('result.delivered', []),
            ...(array) $response->json('result.queued', []),
        ], is_string(...)));

        if ($response->json('success') !== true || ! in_array(mb_strtolower($to), $accepted, true)) {
            throw new EmailDeliveryException('Cloudflare Email Sending did not deliver or queue the message for the recipient.');
        }
    }
}

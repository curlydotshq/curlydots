<?php

declare(strict_types=1);

namespace App\Modules\AiCredentials\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class AiWorkerWake
{
    public const HEADER_TIMESTAMP = 'X-Wake-Timestamp';

    public const HEADER_SIGNATURE = 'X-Wake-Signature';

    private const MINIMUM_SECRET_LENGTH = 32;

    private ?int $lastAttemptNs = null;

    private bool $lastAttemptSucceeded = false;

    public function isConfigured(): bool
    {
        return $this->wakeUrl() !== null && $this->wakeSecret() !== null;
    }

    /**
     * @return array{X-Wake-Timestamp: string, X-Wake-Signature: string}
     */
    public function signHeaders(int $timestamp, string $secret): array
    {
        $ts = (string) $timestamp;

        return [
            self::HEADER_TIMESTAMP => $ts,
            self::HEADER_SIGNATURE => hash_hmac('sha256', "POST\n/wake\n{$ts}", $secret),
        ];
    }

    public function wake(bool $force = false): bool
    {
        $url = $this->wakeUrl();
        $secret = $this->wakeSecret();

        if ($url === null || $secret === null) {
            return false;
        }

        $cooldownSeconds = max(0, (int) config('ai_credentials.worker.wake_cooldown_seconds', 15));
        if (! $force && $this->lastAttemptNs !== null) {
            $elapsedSeconds = (hrtime(true) - $this->lastAttemptNs) / 1_000_000_000;
            if ($elapsedSeconds < $cooldownSeconds) {
                return $this->lastAttemptSucceeded;
            }
        }

        $timeout = max(1, (int) config('ai_credentials.worker.wake_timeout_seconds', 5));

        try {
            $response = Http::timeout($timeout)
                ->connectTimeout($timeout)
                ->withoutRedirecting()
                ->withHeaders($this->signHeaders(time(), $secret))
                ->post($url);

            $this->lastAttemptNs = hrtime(true);

            if ($response->status() === 204) {
                $this->lastAttemptSucceeded = true;

                return true;
            }

            $this->lastAttemptSucceeded = false;
            Log::warning('AiWorkerWake: unexpected response from wake endpoint.', [
                'status' => $response->status(),
            ]);

            return false;
        } catch (Throwable $exception) {
            $this->lastAttemptNs = hrtime(true);
            $this->lastAttemptSucceeded = false;
            Log::warning('AiWorkerWake: failed to reach wake endpoint.', [
                'error' => $exception->getMessage(),
            ]);

            return false;
        }
    }

    public function wakeIfWorkerQueue(?string $queue, ?int $delaySeconds = null): void
    {
        if (! $this->isConfigured()) {
            return;
        }

        $workerQueue = KeyDeployment::workerQueue();
        if ($workerQueue === null || $queue !== $workerQueue) {
            return;
        }

        $lookahead = max(0, (int) config('ai_credentials.worker.keep_awake_lookahead_seconds', 90));
        if ($delaySeconds !== null && $delaySeconds > $lookahead) {
            return;
        }

        DB::afterCommit(function (): void {
            $this->wake();
        });
    }

    public function hasActiveOrDueWork(?int $lookaheadSeconds = null, ?int $now = null): bool
    {
        $workerQueue = KeyDeployment::workerQueue();
        if ($workerQueue === null) {
            return false;
        }

        $connection = config('queue.connections.database.connection');
        $table = (string) config('queue.connections.database.table', 'jobs');
        $lookahead = max(0, $lookaheadSeconds ?? (int) config('ai_credentials.worker.keep_awake_lookahead_seconds', 90));
        $cutoff = ($now ?? time()) + $lookahead;

        return DB::connection($connection)
            ->table($table)
            ->where('queue', $workerQueue)
            ->where(function ($query) use ($cutoff): void {
                $query->whereNotNull('reserved_at')
                    ->orWhere('available_at', '<=', $cutoff);
            })
            ->exists();
    }

    public function resetCooldown(): void
    {
        $this->lastAttemptNs = null;
        $this->lastAttemptSucceeded = false;
    }

    private function wakeUrl(): ?string
    {
        $url = trim((string) config('ai_credentials.worker.wake_url'));
        if ($url === '') {
            return null;
        }

        $parts = parse_url($url);
        if (! is_array($parts) || empty($parts['host'])) {
            return null;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $allowedSchemes = app()->isProduction() ? ['https'] : ['https', 'http'];
        if (! in_array($scheme, $allowedSchemes, true)) {
            return null;
        }

        if (($parts['path'] ?? '') !== '/wake') {
            return null;
        }

        return $url;
    }

    private function wakeSecret(): ?string
    {
        $secret = trim((string) config('ai_credentials.worker.wake_secret'));

        return strlen($secret) >= self::MINIMUM_SECRET_LENGTH ? $secret : null;
    }
}

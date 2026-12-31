<?php

namespace App\Modules\Benchmarks\Services;

/**
 * Defines a dedicated queue connection for benchmark jobs. It reuses the driver and
 * credentials of the default connection but uses its own queue name and a
 * retry_after above the benchmark job timeout, so long benchmark jobs are not
 * redelivered while still running and normal jobs keep their existing settings.
 */
class BenchmarkQueueConfiguration
{
    private const DRIVERS_WITH_NAMED_QUEUES = ['database', 'redis', 'beanstalkd'];

    /**
     * Benchmark runs make slow, billed model calls, so they only run on persistent
     * asynchronous queues that a separate worker consumes, never inside the HTTP request.
     */
    private const ASYNC_PERSISTENT_DRIVERS = ['database', 'redis', 'beanstalkd', 'sqs'];

    public function register(): void
    {
        $connectionName = $this->connectionName();

        if (config("queue.connections.{$connectionName}") !== null) {
            return;
        }

        $defaultConnection = (string) config('queue.default');

        /** @var array<string, mixed> $baseConnection */
        $baseConnection = config("queue.connections.{$defaultConnection}") ?? ['driver' => 'sync'];
        $driver = (string) ($baseConnection['driver'] ?? 'sync');

        $connection = $baseConnection;

        if (in_array($driver, self::DRIVERS_WITH_NAMED_QUEUES, true)) {
            $connection['queue'] = $this->queueName();
            $connection['retry_after'] = $this->retryAfterSeconds();
        }

        config(["queue.connections.{$connectionName}" => $connection]);
    }

    public function connectionName(): string
    {
        return (string) config('benchmarks.queue_connection', 'benchmarks');
    }

    public function queueName(): string
    {
        return (string) config('benchmarks.queue', 'benchmarks');
    }

    public function jobTimeoutSeconds(): int
    {
        return (int) config('benchmarks.job_timeout_seconds');
    }

    public function retryAfterSeconds(): int
    {
        return (int) config('benchmarks.retry_after_seconds');
    }

    public function driver(): string
    {
        return (string) config("queue.connections.{$this->connectionName()}.driver", 'sync');
    }

    public function supportsAsyncExecution(): bool
    {
        return in_array($this->driver(), self::ASYNC_PERSISTENT_DRIVERS, true);
    }

    public function unsupportedReason(): ?string
    {
        if ($this->supportsAsyncExecution()) {
            return null;
        }

        return sprintf(
            'Benchmark runs need a persistent asynchronous queue (database, redis, beanstalkd or sqs), but the "%s" connection uses the "%s" driver. Configure the queue and start a worker before running benchmarks.',
            $this->connectionName(),
            $this->driver(),
        );
    }

    public function workerCommand(): string
    {
        return sprintf(
            'php artisan queue:work %s --queue=%s --timeout=%d --tries=1',
            $this->connectionName(),
            $this->queueName(),
            $this->jobTimeoutSeconds(),
        );
    }
}

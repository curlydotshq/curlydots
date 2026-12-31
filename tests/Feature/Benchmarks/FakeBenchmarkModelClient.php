<?php

namespace Tests\Feature\Benchmarks;

use App\Modules\Benchmarks\Services\BenchmarkModelClient;
use App\Modules\Benchmarks\Services\BenchmarkModelResponse;
use Closure;
use Prism\Prism\Contracts\Schema;
use RuntimeException;
use Throwable;

/**
 * Records every call and replays queued responses so tests never reach a live provider.
 */
class FakeBenchmarkModelClient extends BenchmarkModelClient
{
    /**
     * @var list<array{provider: string, model: string, system_prompt: string, prompt: string, schema: string, schema_class: string}>
     */
    public array $calls = [];

    /**
     * @param  list<BenchmarkModelResponse|Throwable|Closure(string, string): BenchmarkModelResponse>  $queue
     */
    public function __construct(private array $queue = []) {}

    public function push(BenchmarkModelResponse|Throwable|Closure ...$responses): self
    {
        array_push($this->queue, ...$responses);

        return $this;
    }

    public function generate(string $provider, string $model, string $systemPrompt, string $prompt, Schema $schema): BenchmarkModelResponse
    {
        $this->calls[] = [
            'provider' => $provider,
            'model' => $model,
            'system_prompt' => $systemPrompt,
            'prompt' => $prompt,
            'schema' => $schema->name(),
            'schema_class' => $schema::class,
        ];

        $next = array_shift($this->queue);

        if ($next === null) {
            throw new RuntimeException('No fake model response queued.');
        }

        if ($next instanceof Closure) {
            $next = $next($systemPrompt, $prompt);
        }

        if ($next instanceof Throwable) {
            throw $next;
        }

        return $next;
    }

    public static function translation(string $text, int $promptTokens = 100, int $completionTokens = 20): BenchmarkModelResponse
    {
        return new BenchmarkModelResponse(['translation' => $text, 'notes' => ''], $promptTokens, $completionTokens);
    }

    /**
     * @param  list<array{category: string, severity: string, span: string, explanation: string}>  $errors
     */
    public static function judgment(string $verdict, array $errors = [], int $promptTokens = 300, int $completionTokens = 60): BenchmarkModelResponse
    {
        return new BenchmarkModelResponse(
            ['verdict' => $verdict, 'rationale' => 'Fake judgment.', 'errors' => $errors],
            $promptTokens,
            $completionTokens,
        );
    }

    /**
     * @param  array<mixed>|null  $structured
     */
    public static function raw(?array $structured, int $promptTokens = 300, int $completionTokens = 60): BenchmarkModelResponse
    {
        return new BenchmarkModelResponse($structured, $promptTokens, $completionTokens);
    }
}

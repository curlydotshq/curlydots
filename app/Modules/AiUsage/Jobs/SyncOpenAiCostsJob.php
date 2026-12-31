<?php

namespace App\Modules\AiUsage\Jobs;

use App\Enums\ExternalServiceMode;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;
use UnexpectedValueException;

class SyncOpenAiCostsJob implements ShouldQueue
{
    use Queueable;

    private const DAYS = 7;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 300];

    public function handle(): void
    {
        if (ExternalServiceMode::current()->usesMocks()) {
            return;
        }

        $key = config('ai_usage.openai_admin_key');
        $project = config('ai_usage.openai_project_id');
        if (! is_string($key) || trim($key) === '' || ! is_string($project) || trim($project) === '') {
            $this->fail(new RuntimeException('OpenAI costs require an admin key and dedicated project ID.'));

            return;
        }

        $now = now('UTC');
        $end = $now->copy()->startOfDay();
        $start = $end->copy()->subDays(self::DAYS);
        $query = [
            'start_time' => $start->timestamp,
            'end_time' => $end->timestamp,
            'bucket_width' => '1d',
            'limit' => self::DAYS,
            'project_ids' => $project,
            'group_by' => 'project_id',
        ];

        $rows = [];
        $seen = [];
        do {
            try {
                $response = Http::withToken($key)->acceptJson()->withoutRedirecting()
                    ->connectTimeout(5)->timeout(15)
                    ->get('https://api.openai.com/v1/organization/costs', $query);
            } catch (Throwable) {
                throw new RuntimeException('OpenAI costs request failed.');
            }

            if (! $response->ok()) {
                $error = new RuntimeException('OpenAI costs returned HTTP '.$response->status().'.');
                if ($response->serverError() || in_array($response->status(), [408, 429], true)) {
                    throw $error;
                }

                $this->fail($error);

                return;
            }

            $page = $response->object();
            if (($page->object ?? null) !== 'page' || ! is_array($page->data ?? null) || $page->data === []
                || ! is_bool($page->has_more ?? null)) {
                throw new UnexpectedValueException('Invalid OpenAI costs page.');
            }

            foreach ($page->data as $bucket) {
                $time = $bucket->start_time ?? null;
                if (($bucket->object ?? null) !== 'bucket' || ! is_int($time) || $time % 86400 !== 0
                    || $time < $start->timestamp || $time >= $end->timestamp || isset($rows[$time])
                    || ($bucket->end_time ?? null) !== $time + 86400
                    || ! is_array($bucket->results ?? null) || ! array_is_list($bucket->results)) {
                    throw new UnexpectedValueException('Invalid OpenAI costs daily bucket.');
                }

                $rows[$time] = [
                    'day' => gmdate('Y-m-d', $time),
                    'project_id' => $project,
                    'cost_usd_micros' => $this->dailyMicros($bucket->results, $project),
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            $cursor = $page->next_page ?? null;
            if ($page->has_more && (! is_string($cursor) || trim($cursor) === '' || isset($seen[$cursor]))) {
                throw new UnexpectedValueException('Invalid OpenAI costs cursor.');
            }
            if ($page->has_more) {
                $seen[$cursor] = true;
                $query['page'] = $cursor;
            }
        } while ($page->has_more);

        if ($cursor !== null || count($rows) !== self::DAYS) {
            throw new UnexpectedValueException('Incomplete OpenAI costs window.');
        }

        DB::table('open_ai_daily_costs')->upsert(array_values($rows), ['day', 'project_id'], ['cost_usd_micros', 'updated_at']);
    }

    /** @param list<mixed> $results */
    private function dailyMicros(array $results, string $project): int
    {
        $total = BigDecimal::zero();
        foreach ($results as $result) {
            $value = $result->amount->value ?? null;
            if (($result->object ?? null) !== 'organization.costs.result' || ($result->project_id ?? null) !== $project
                || ($result->amount->currency ?? null) !== 'usd'
                || (! is_int($value) && ! is_float($value)) || ! is_finite($value)) {
                throw new UnexpectedValueException('Invalid OpenAI project cost.');
            }

            $total = $total->plus($value);
        }

        return $total->multipliedBy(1_000_000)->toScale(0, RoundingMode::HalfUp)->toInt();
    }
}

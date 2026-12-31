<?php

namespace Database\Seeders;

use App\Models\Project;
use App\Models\Team;
use App\Modules\AiUsage\Enums\AiCredentialSource;
use App\Modules\AiUsage\Enums\AiProcessingMode;
use App\Modules\AiUsage\Enums\AiUsageFeature;
use App\Modules\AiUsage\Enums\AiUsageStatus;
use App\Modules\AiUsage\Models\AiUsageRecord;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Seeds 60 days of invented AI usage for local development, so the superadmin AI
 * usage report has data before the translation pipeline writes real rows. Runs
 * only in the local environment and only while the ledger is empty, so it never
 * mixes demo rows into real usage. Prices are illustrative, not real list prices.
 */
class AiUsageDemoSeeder extends Seeder
{
    private const DAYS = 60;

    /**
     * USD per million tokens, which equals USD micros per token.
     *
     * @var array<string, array{provider: string, input: float, cached: float, output: float}>
     */
    private const MODELS = [
        'gpt-6.1-terra' => ['provider' => 'openai', 'input' => 1.25, 'cached' => 0.125, 'output' => 10.0],
        'claude-sonnet-5-5' => ['provider' => 'anthropic', 'input' => 3.0, 'cached' => 0.3, 'output' => 15.0],
        'gemini-4-hydrogen' => ['provider' => 'google', 'input' => 0.3, 'cached' => 0.03, 'output' => 2.5],
    ];

    /**
     * Days ago on which the batch API was slow, so most requests fell back to standard.
     */
    private const FALLBACK_DAYS = [3, 4, 17, 38];

    private const ERROR_CODES = ['rate_limited', 'provider_error', 'timeout', 'invalid_response', 'batch_expired'];

    private const LANGUAGES = ['de', 'fr', 'es', 'it', 'ja', 'pt-BR', 'nl'];

    public function run(): void
    {
        if (! app()->environment('local') || AiUsageRecord::query()->exists()) {
            return;
        }

        mt_srand(2026);

        $globex = Team::updateOrCreate(['slug' => 'globex-docs'], ['name' => 'Globex Docs']);
        Project::updateOrCreate(['slug' => 'help-center', 'team_id' => $globex->id], ['name' => 'Help Center']);
        Project::updateOrCreate(['slug' => 'checkout', 'team_id' => $globex->id], ['name' => 'Checkout']);

        /** @var list<array{slug: string, perDay: int, models: list<string>, teamKeyModel: string|null, benchmarks: bool}> $profiles */
        $profiles = [
            ['slug' => 'globex-docs', 'perDay' => 45, 'models' => ['gpt-6.1-terra', 'gpt-6.1-terra', 'gemini-4-hydrogen'], 'teamKeyModel' => null, 'benchmarks' => false],
            ['slug' => 'async-avengers', 'perDay' => 25, 'models' => ['gpt-6.1-terra', 'claude-sonnet-5-5'], 'teamKeyModel' => null, 'benchmarks' => true],
            ['slug' => 'pixel-payload', 'perDay' => 12, 'models' => ['gemini-4-hydrogen'], 'teamKeyModel' => 'claude-sonnet-5-5', 'benchmarks' => false],
        ];

        $rows = [];
        foreach ($profiles as $profile) {
            $team = Team::query()->where('slug', $profile['slug'])->first();
            if ($team === null) {
                continue;
            }
            $projectIds = Project::query()->where('team_id', $team->id)->pluck('id')->all();

            for ($daysAgo = self::DAYS - 1; $daysAgo >= 0; $daysAgo--) {
                $day = Carbon::today()->subDays($daysAgo);
                $growth = 0.5 + 0.5 * (self::DAYS - $daysAgo) / self::DAYS;
                $count = (int) round($profile['perDay'] * $growth * mt_rand(60, 140) / 100);

                for ($i = 0; $i < $count; $i++) {
                    $model = $profile['models'][mt_rand(0, count($profile['models']) - 1)];
                    $rows[] = $this->row($team->id, $projectIds, $day, $model, AiCredentialSource::Platform, AiUsageFeature::Translation, $daysAgo);
                }

                if ($profile['teamKeyModel'] !== null) {
                    for ($i = 0, $teamKeyCount = mt_rand(4, 14); $i < $teamKeyCount; $i++) {
                        $rows[] = $this->row($team->id, $projectIds, $day, $profile['teamKeyModel'], AiCredentialSource::Team, AiUsageFeature::Translation, $daysAgo);
                    }
                }

                if ($profile['benchmarks'] && $daysAgo % 7 === 2) {
                    for ($i = 0; $i < 20; $i++) {
                        $rows[] = $this->row($team->id, [], $day, 'claude-sonnet-5-5', AiCredentialSource::Platform, AiUsageFeature::Benchmark, $daysAgo);
                    }
                }
            }
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            AiUsageRecord::query()->insert($chunk);
        }
    }

    /**
     * @param  list<int>  $projectIds
     * @return array<string, int|string|null>
     */
    private function row(int $teamId, array $projectIds, Carbon $day, string $model, AiCredentialSource $source, AiUsageFeature $feature, int $daysAgo): array
    {
        $rates = self::MODELS[$model];
        $isBenchmark = $feature === AiUsageFeature::Benchmark;
        $batchChance = in_array($daysAgo, self::FALLBACK_DAYS, true) ? 25 : 88;
        $mode = ! $isBenchmark && mt_rand(1, 100) <= $batchChance ? AiProcessingMode::Batch : AiProcessingMode::Standard;
        $failed = mt_rand(1, 1000) <= ($mode === AiProcessingMode::Standard ? 45 : 18);

        $input = mt_rand(800, 6000);
        $cached = (int) ($input * mt_rand(0, 60) / 100);
        $reasoning = $failed ? 0 : mt_rand(0, 900);
        $output = $failed ? 0 : mt_rand(150, 1200) + $reasoning;

        $listPrice = $failed ? 0 : (int) round(($input - $cached) * $rates['input'] + $cached * $rates['cached'] + $output * $rates['output']);
        $isPlatform = $source === AiCredentialSource::Platform;
        $providerCost = ! $isPlatform ? 0 : ($mode === AiProcessingMode::Batch ? intdiv($listPrice, 2) : $listPrice);
        $billed = $isPlatform && ! $isBenchmark ? intdiv($listPrice * (100 + (int) config('ai_usage.markup_percent')), 100) : 0;
        $createdAt = $day->copy()->addSeconds(mt_rand(0, $daysAgo === 0 ? max(0, (int) Carbon::today()->diffInSeconds(now())) : 86_399));

        return [
            'team_id' => $teamId,
            'project_id' => $projectIds === [] ? null : $projectIds[mt_rand(0, count($projectIds) - 1)],
            'translation_key_id' => null,
            'language_code' => self::LANGUAGES[mt_rand(0, count(self::LANGUAGES) - 1)],
            'feature' => $feature->value,
            'provider' => $rates['provider'],
            'model' => $model,
            'processing_mode' => $mode->value,
            'credential_source' => $source->value,
            'status' => ($failed ? AiUsageStatus::Failed : AiUsageStatus::Succeeded)->value,
            'input_tokens' => $input,
            'cached_input_tokens' => $cached,
            'output_tokens' => $output,
            'reasoning_tokens' => $reasoning,
            'list_price_usd_micros' => $listPrice,
            'provider_cost_usd_micros' => $providerCost,
            'billed_usd_micros' => $billed,
            'provider_request_id' => 'req_'.Str::lower(Str::random(20)),
            'error_code' => $failed ? self::ERROR_CODES[mt_rand(0, count(self::ERROR_CODES) - 1)] : null,
            'duration_ms' => $mode === AiProcessingMode::Batch ? mt_rand(60_000, 3_600_000) : mt_rand(800, 9_000),
            'created_at' => $createdAt->toDateTimeString(),
            'updated_at' => $createdAt->toDateTimeString(),
        ];
    }
}

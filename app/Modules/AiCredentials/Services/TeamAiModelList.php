<?php

namespace App\Modules\AiCredentials\Services;

use App\Modules\AiCredentials\Data\TeamAiModelData;
use App\Modules\AiCredentials\Data\TeamAiModelListData;
use App\Modules\AiCredentials\Jobs\FetchTeamAiModelsJob;
use App\Modules\AiCredentials\Models\TeamAiProviderKey;
use App\Modules\AiUsage\Services\AiPriceList;
use Illuminate\Support\Facades\Cache;

/**
 * The models a team can choose from. Only a worker may open the team's key, so the
 * web process queues the provider request and reads the answer from the cache. It is
 * kept per key version: a replacement key may belong to an account with other models.
 */
class TeamAiModelList
{
    private const READY_SECONDS = 3600;

    /** Longer than the job can take; a lost job is then queued again. */
    private const PENDING_SECONDS = 90;

    public function __construct(private readonly AiPriceList $prices) {}

    /**
     * The list, or "pending" while a worker fetches it. A failure is reported once
     * and then forgotten, so asking again tries again.
     */
    public function forKey(TeamAiProviderKey $key): TeamAiModelListData
    {
        if (Cache::add($this->cacheKey($key->version), ['status' => 'pending', 'models' => []], self::PENDING_SECONDS)) {
            FetchTeamAiModelsJob::dispatch($key->team_id, $key->version);
        }

        $list = $this->cached($key->version);

        if ($list['status'] === 'failed') {
            Cache::forget($this->cacheKey($key->version));
        }

        return new TeamAiModelListData($list['status'], array_map(
            fn (array $model): TeamAiModelData => new TeamAiModelData($model['id'], $model['label'], $this->prices->hasPrice($key->provider->value, $model['id'], now())),
            $list['models'],
        ));
    }

    public function offers(TeamAiProviderKey $key, string $model): bool
    {
        return in_array($model, array_column($this->cached($key->version)['models'], 'id'), true);
    }

    /**
     * @param  list<array{id: string, label: string}>  $models
     */
    public function ready(string $version, array $models): void
    {
        Cache::put($this->cacheKey($version), ['status' => 'ready', 'models' => $models], self::READY_SECONDS);
    }

    public function failed(string $version): void
    {
        Cache::put($this->cacheKey($version), ['status' => 'failed', 'models' => []], self::PENDING_SECONDS);
    }

    /**
     * @return array{status: 'pending'|'ready'|'failed', models: list<array{id: string, label: string}>}
     */
    private function cached(string $version): array
    {
        return Cache::get($this->cacheKey($version)) ?? ['status' => 'pending', 'models' => []];
    }

    private function cacheKey(string $version): string
    {
        return "team-ai-models:{$version}";
    }
}

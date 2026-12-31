<?php

namespace Tests\Unit\Modules\Translations\Services;

use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Services\TranslationMicroBatcher;
use Tests\TestCase;

class TranslationMicroBatcherTest extends TestCase
{
    public function test_groups_keys_by_project_and_section_prefix_with_balanced_chunks(): void
    {
        config()->set('ai_translation.micro_batch.enabled', true);
        config()->set('ai_translation.micro_batch.max_keys', 4);
        config()->set('ai_translation.micro_batch.max_source_chars', 2000);
        config()->set('ai_translation.micro_batch.max_single_source_chars', 400);

        $batcher = new TranslationMicroBatcher;
        $items = [
            $this->item(1, 'pricing.title', 'Pricing'),
            $this->item(1, 'pricing.subtitle', 'Simple plans'),
            $this->item(1, 'pricing.free.name', 'Free'),
            $this->item(1, 'pricing.free.cta', 'Start free'),
            $this->item(1, 'pricing.pro.name', 'Pro'),
            $this->item(1, 'nav.home', 'Home'),
            $this->item(1, 'nav.docs', 'Docs'),
            $this->item(2, 'nav.home', 'Home'),
        ];

        $groups = $batcher->group($items);

        $keyGroups = array_map(
            static fn (array $group): array => array_map(static fn (array $entry): string => $entry['key']->project_id.':'.$entry['key']->key, $group),
            $groups,
        );

        // pricing.* has 2 keys (section "pricing"), pricing.free.* has 2 keys, pricing.pro.* has 1 key, nav.* (project 1) has 2 keys, nav.* (project 2) has 1 key
        $this->assertContains(['1:pricing.subtitle', '1:pricing.title'], $keyGroups);
        $this->assertContains(['1:pricing.free.cta', '1:pricing.free.name'], $keyGroups);
        $this->assertContains(['1:pricing.pro.name'], $keyGroups);
        $this->assertContains(['1:nav.docs', '1:nav.home'], $keyGroups);
        $this->assertContains(['2:nav.home'], $keyGroups);
    }

    public function test_balances_chunks_when_section_slightly_exceeds_max_keys(): void
    {
        config()->set('ai_translation.micro_batch.enabled', true);
        config()->set('ai_translation.micro_batch.max_keys', 10);
        config()->set('ai_translation.micro_batch.max_source_chars', 2000);
        config()->set('ai_translation.micro_batch.max_single_source_chars', 400);

        $batcher = new TranslationMicroBatcher;
        $items = [];
        for ($i = 1; $i <= 11; $i++) {
            $items[] = $this->item(1, "nav.item{$i}", "Item {$i}");
        }

        $groups = $batcher->group($items);

        $this->assertCount(2, $groups);
        $this->assertSame([6, 5], array_map('count', $groups));
    }

    public function test_keeps_long_strings_and_non_batchable_items_solo(): void
    {
        config()->set('ai_translation.micro_batch.enabled', true);
        config()->set('ai_translation.micro_batch.max_keys', 10);
        config()->set('ai_translation.micro_batch.max_source_chars', 2000);
        config()->set('ai_translation.micro_batch.max_single_source_chars', 50);

        $batcher = new TranslationMicroBatcher;
        $items = [
            $this->item(1, 'nav.home', 'Home'),
            $this->item(1, 'nav.docs', 'Docs'),
            $this->item(1, 'nav.long', str_repeat('a', 60)),
            $this->item(1, 'nav.revision', 'Settings', batchable: false),
        ];

        $groups = $batcher->group($items);

        $this->assertCount(3, $groups);
        $this->assertCount(2, $groups[0]);
        $this->assertSame(['nav.long'], array_map(static fn (array $e): string => $e['key']->key, $groups[1]));
        $this->assertSame(['nav.revision'], array_map(static fn (array $e): string => $e['key']->key, $groups[2]));
    }

    public function test_respects_max_source_chars_cap(): void
    {
        config()->set('ai_translation.micro_batch.enabled', true);
        config()->set('ai_translation.micro_batch.max_keys', 10);
        config()->set('ai_translation.micro_batch.max_source_chars', 100);
        config()->set('ai_translation.micro_batch.max_single_source_chars', 80);

        $batcher = new TranslationMicroBatcher;
        $items = [
            $this->item(1, 'nav.a', str_repeat('a', 60)),
            $this->item(1, 'nav.b', str_repeat('b', 60)),
            $this->item(1, 'nav.c', str_repeat('c', 30)),
        ];

        $groups = $batcher->group($items);

        $this->assertCount(2, $groups);
        $this->assertCount(1, $groups[0]);
        $this->assertCount(2, $groups[1]);
    }

    public function test_returns_all_solo_when_disabled(): void
    {
        config()->set('ai_translation.micro_batch.enabled', false);

        $batcher = new TranslationMicroBatcher;
        $items = [
            $this->item(1, 'nav.a', 'Home'),
            $this->item(1, 'nav.b', 'Docs'),
        ];

        $groups = $batcher->group($items);

        $this->assertCount(2, $groups);
        $this->assertCount(1, $groups[0]);
        $this->assertCount(1, $groups[1]);
    }

    /**
     * @return array{key: TranslationKey, source_value: string, batchable: bool}
     */
    private function item(int $projectId, string $key, string $sourceValue, bool $batchable = true): array
    {
        $model = new TranslationKey;
        $model->project_id = $projectId;
        $model->key = $key;

        return [
            'key' => $model,
            'source_value' => $sourceValue,
            'batchable' => $batchable,
        ];
    }
}

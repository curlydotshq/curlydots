<?php

use App\Modules\Translations\Models\TranslationKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Redis;

uses(RefreshDatabase::class);

function translationKeyAutotranslateLockRedisKey(TranslationKey $translationKey, string $language): string
{
    return sprintf(
        'translation-key:%s:%s:auto-translate:%s',
        (string) $translationKey->project_id,
        (string) $translationKey->id,
        $language,
    );
}

test('it acquires and releases the autotranslate lock using the configured redis set arguments', function () {
    $translationKey = TranslationKey::factory()->create();
    $language = language_token('fr');
    $lockKey = translationKeyAutotranslateLockRedisKey($translationKey, $language);

    Redis::command('del', [$lockKey]);

    try {
        expect($translationKey->acquireAutotranslateLock($language))->toBeTrue();
        $lockExistsAfterAcquire = (int) Redis::command('exists', [$lockKey]);
        expect($lockExistsAfterAcquire)->toBe(1);
        expect($translationKey->acquireAutotranslateLock($language))->toBeFalse();

        $translationKey->releaseAutotranslateLock($language);

        $lockExistsAfterRelease = (int) Redis::command('exists', [$lockKey]);
        expect($lockExistsAfterRelease)->toBe(0);
    } finally {
        Redis::command('del', [$lockKey]);
    }
});

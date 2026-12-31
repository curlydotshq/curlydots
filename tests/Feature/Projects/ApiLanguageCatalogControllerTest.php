<?php

use App\Models\User;

uses(\Illuminate\Foundation\Testing\RefreshDatabase::class);

test('language catalog endpoint requires authentication', function () {
    $response = $this->getJson('/api/languages');

    $response->assertUnauthorized();
});

test('authenticated user receives curated common language catalog by default', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user, 'sanctum')->getJson('/api/languages');

    $response->assertOk();
    $response->assertJsonStructure([
        'data' => [
            '*' => [
                'tag',
                'name',
                'descriptions',
                'search_text',
            ],
        ],
    ]);
    expect($response->json('meta'))->toBeNull();

    $entries = collect($response->json('data'));
    expect($entries->count())->toBeGreaterThan(20);
    expect($entries->count())->toBeLessThan(200);
    expect($entries->firstWhere('tag', 'en'))->not->toBeNull();
    expect($entries->firstWhere('tag', 'en-GB'))->not->toBeNull();
    expect($entries->firstWhere('tag', 'sl-rozaj'))->toBeNull();
    expect(array_key_exists('type', $entries->first() ?? []))->toBeFalse();
    expect(array_key_exists('is_common', $entries->first() ?? []))->toBeFalse();
    expect(array_key_exists('is_deprecated', $entries->first() ?? []))->toBeFalse();
    expect(array_key_exists('preferred_value', $entries->first() ?? []))->toBeFalse();

    $containsSignLanguage = $entries->contains(static function (array $entry): bool {
        $haystack = mb_strtolower($entry['name'].' '.implode(' ', $entry['descriptions']));
        $tag = mb_strtolower($entry['tag']);

        return preg_match('/\bsign(?:\s+language(?:s)?|\s*writing)?\b/u', $haystack) === 1
            || str_starts_with($tag, 'sgn-')
            || str_contains($tag, '-sgnw');
    });
    expect($containsSignLanguage)->toBeFalse();
});

test('authenticated user can search full catalog server-side and sign languages remain excluded', function () {
    $user = User::factory()->create();

    $searchResponse = $this->actingAs($user, 'sanctum')->getJson('/api/languages?search=indo-portuguese');
    $searchResponse->assertOk();

    $searchEntries = collect($searchResponse->json('data'));
    expect($searchEntries->count())->toBeGreaterThan(0);
    expect($searchEntries->count())->toBeLessThanOrEqual(20);
    expect($searchEntries->firstWhere('tag', 'idb'))->not->toBeNull();

    $portSearchResponse = $this->actingAs($user, 'sanctum')->getJson('/api/languages?search=port');
    $portSearchResponse->assertOk();

    $portEntries = collect($portSearchResponse->json('data'));
    expect($portEntries->count())->toBeLessThanOrEqual(20);
    expect($portEntries->firstWhere('tag', 'pt-ao1990'))->toBeNull();
    expect($portEntries->firstWhere('tag', 'pt-colb1945'))->toBeNull();

    $signSearchResponse = $this->actingAs($user, 'sanctum')->getJson('/api/languages?search=sign%20language');
    $signSearchResponse->assertOk();

    $signEntries = collect($signSearchResponse->json('data'));
    expect($signEntries->contains(static function (array $entry): bool {
        $haystack = mb_strtolower($entry['name'].' '.implode(' ', $entry['descriptions']));
        $tag = mb_strtolower($entry['tag']);

        return preg_match('/\bsign(?:\s+language(?:s)?|\s*writing)?\b/u', $haystack) === 1
            || str_starts_with($tag, 'sgn-')
            || str_contains($tag, '-sgnw');
    }))->toBeFalse();

    $shortSignSearchResponse = $this->actingAs($user, 'sanctum')->getJson('/api/languages?search=sign');
    $shortSignSearchResponse->assertOk();

    $shortSignEntries = collect($shortSignSearchResponse->json('data'));
    expect($shortSignEntries->contains(static function (array $entry): bool {
        $haystack = mb_strtolower($entry['name'].' '.implode(' ', $entry['descriptions']));
        $tag = mb_strtolower($entry['tag']);

        return preg_match('/\bsign(?:\s+language(?:s)?|\s*writing)?\b/u', $haystack) === 1
            || str_starts_with($tag, 'sgn-')
            || str_contains($tag, '-sgnw');
    }))->toBeFalse();

    $explicitLargeLimitResponse = $this->actingAs($user, 'sanctum')->getJson('/api/languages?search=en&limit=200');
    $explicitLargeLimitResponse->assertOk();
    expect(collect($explicitLargeLimitResponse->json('data'))->count())->toBeLessThanOrEqual(20);
});

test('configured common language tags include requested global language coverage', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user, 'sanctum')->getJson('/api/languages');
    $response->assertOk();

    $requiredCommonTags = [
        'en',
        'cmn',
        'hi',
        'es',
        'fr',
        'arb',
        'bn',
        'pt',
        'ru',
        'ur',
        'id',
        'de',
        'ja',
        'sw',
        'mr',
        'te',
        'tr',
        'ta',
        'vi',
        'ko',
        'it',
        'th',
        'gu',
        'fa',
        'pl',
        'ps',
        'kn',
        'ml',
        'su',
        'ha',
        'or',
        'my',
        'hak',
        'uk',
        'bho',
        'fil',
        'yo',
        'mai',
        'uz',
        'sd',
        'am',
        'om',
        'ro',
        'nl',
        'kk',
        'zu',
        'ig',
        'ceb',
        'el',
        'hu',
        'rw',
        'so',
        'ne',
        'si',
        'ctg',
        'km',
        'tk',
        'as',
        'mad',
        'sr',
        'hr',
        'bg',
        'cs',
        'sv',
        'da',
        'no',
        'fi',
        'sk',
        'he',
        'hy',
        'lo',
        'mn',
        'bo',
        'az',
        'ka',
        'tg',
        'lv',
        'lt',
        'et',
        'sl',
        'sq',
        'mk',
        'bs',
        'af',
        'xh',
        'be',
        'ga',
        'cy',
        'is',
        'mt',
        'ht',
        'lb',
        'shn',
        'qu',
        'ay',
        'gn',
        'ti',
        'ug',
        'ny',
        'ku',
    ];

    $commonTagsInResponse = collect($response->json('data'))
        ->pluck('tag')
        ->filter(fn ($tag): bool => is_string($tag))
        ->all();

    $missingTags = array_values(array_diff($requiredCommonTags, $commonTagsInResponse));

    expect($missingTags)->toBe([]);
});

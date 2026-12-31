<?php

use App\Modules\Projects\Services\LanguageTokenService;

test('canonical token uses ordered compact keys and neutral formality as null', function () {
    $service = app(LanguageTokenService::class);

    $token = $service->canonicalToken('en-us', 'neutral');

    expect($token)->toBe('{"l":"en-US","f":null}');
});

test('normalizing accepts both legacy tags and token payloads', function () {
    $service = app(LanguageTokenService::class);

    expect($service->normalizeTokenOrLanguage('de-de'))->toBe('{"l":"de-DE","f":null}');
    expect($service->normalizeTokenOrLanguage('{"f":"informal","l":"fr-fr"}'))->toBe('{"l":"fr-FR","f":"informal"}');
});

test('custom language input is converted to deterministic private use tag', function () {
    $service = app(LanguageTokenService::class);

    $token = $service->fromCustomInput('Klingon', null);

    expect($token)->toBe('{"l":"und-x-Klingon","f":null}');
});

test('custom language input is stored without sanitizing user text', function () {
    $service = app(LanguageTokenService::class);

    $token = $service->fromCustomInput('Klingon (Qo\'noS)', null);

    expect($token)->toBe('{"l":"und-x-Klingon (Qo\'noS)","f":null}');
});

test('normalization no longer validates language tag format', function () {
    $service = app(LanguageTokenService::class);

    $token = $service->normalizeTokenOrLanguage('not a bcp47 tag');

    expect($token)->toBe('{"l":"not a bcp47 tag","f":null}');
});

test('lookup candidates provide decreasing specificity with and without formality', function () {
    $service = app(LanguageTokenService::class);

    $candidates = $service->lookupCandidates('{"l":"en-US","f":"formal"}');

    expect($candidates)->toBe([
        '{"l":"en-US","f":"formal"}',
        '{"l":"en-US","f":null}',
        '{"l":"en","f":"formal"}',
        '{"l":"en","f":null}',
    ]);
});

<?php

use App\Modules\Translations\Services\NounExtractionService;

test('it extracts nouns from text', function () {
    $language = language_token('en-US', 'formal');
    $service = app(NounExtractionService::class);
    $nouns = $service->extract('Show all users', $language);

    expect($nouns)->toContain('user');
    expect($nouns)->toEqual(array_values(array_unique($nouns)));
    expect(collect($nouns)->every(static fn (string $noun): bool => $noun === mb_strtolower($noun)))->toBeTrue();
});

test('it extracts nouns from french text', function () {
    $language = language_token('fr-FR');
    $service = app(NounExtractionService::class);
    $nouns = $service->extract('Curlydots a collabore avec Google sur un projet.', $language);

    expect($nouns)->toContain('google');
    expect($nouns)->toContain('projet');
    expect($nouns)->toEqual(array_values(array_unique($nouns)));
    expect(collect($nouns)->every(static fn (string $noun): bool => $noun === mb_strtolower($noun)))->toBeTrue();
});

test('it extracts nouns from spanish text', function () {
    $language = language_token('es-ES');
    $service = app(NounExtractionService::class);
    $nouns = $service->extract('Curlydots colaboro con Google en un proyecto.', $language);

    expect($nouns)->toContain('curlydots');
    expect($nouns)->toContain('google');
    expect($nouns)->toEqual(array_values(array_unique($nouns)));
    expect(collect($nouns)->every(static fn (string $noun): bool => $noun === mb_strtolower($noun)))->toBeTrue();
});

test('it returns empty array for blank input', function () {
    $language = language_token('en-US', 'formal');
    $service = app(NounExtractionService::class);

    expect($service->extract('', $language))->toBe([]);
});

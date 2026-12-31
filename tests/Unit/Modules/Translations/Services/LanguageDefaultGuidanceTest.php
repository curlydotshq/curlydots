<?php

use App\Modules\Translations\Services\LanguageDefaultGuidance;

test('it returns default guidance for empirically validated target languages', function (string $tag, string $expectedSnippet) {
    $guidance = LanguageDefaultGuidance::forTag($tag);

    expect($guidance)->not->toBeNull()
        ->and($guidance)->toContain($expectedSnippet);
})->with([
    'Romanian' => ['ro-RO', '[2,19]'],
    'Romanian base tag' => ['ro', '[20,*]'],
    'French France' => ['fr-FR', 'U+202F'],
    'French base tag' => ['fr', 'U+00A0'],
    'Hebrew' => ['he-IL', 'יומיים'],
    'Hebrew legacy iw' => ['iw-IL', 'יומיים'],
    'Arabic' => ['ar-SA', 'ملفان'],
    'Polish' => ['pl-PL', 'zapisał(a)'],
    'Czech' => ['cs-CZ', 'uložil(a)'],
    'Slovak' => ['sk-SK', 'uložil(a)'],
    'Russian' => ['ru-RU', 'сохранил(а)'],
    'Ukrainian' => ['uk-UA', 'зберіг(ла)'],
]);

test('it omits default guidance for unaffected languages and Canadian French', function (string $tag) {
    expect(LanguageDefaultGuidance::forTag($tag))->toBeNull();
})->with([
    'English' => ['en-US'],
    'German' => ['de-DE'],
    'Spanish' => ['es-ES'],
    'Canadian French' => ['fr-CA'],
    'Canadian French underscore' => ['fr_CA'],
    'Japanese' => ['ja-JP'],
    'Traditional Chinese' => ['zh-Hant'],
    'Turkish' => ['tr-TR'],
    'Greek' => ['el-GR'],
    'Bulgarian' => ['bg-BG'],
    'Empty' => [''],
]);

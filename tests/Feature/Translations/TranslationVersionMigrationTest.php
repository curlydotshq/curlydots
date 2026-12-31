<?php

use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Models\TranslationValue;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('the version migration preserves colliding manual and AI history and prevents new collisions', function () {
    $migration = require database_path('migrations/2026_12_19_150000_make_translation_versions_unique.php');
    $migration->down();
    $key = TranslationKey::factory()->create();
    $values = TranslationValue::factory()->for($key)->state(['language_code' => 'de']);
    foreach ([[1, false], [1, true], [2, true], [5, false]] as [$version, $ai]) {
        $values->create(['version' => $version, 'is_ai_translation' => $ai]);
    }

    $migration->up();

    expect($key->translationValues()->orderBy('id')->pluck('version')->all())->toBe([1, 2, 3, 5]);
    expect(fn () => $values->create(['version' => 5, 'is_ai_translation' => true]))
        ->toThrow(UniqueConstraintViolationException::class);
});

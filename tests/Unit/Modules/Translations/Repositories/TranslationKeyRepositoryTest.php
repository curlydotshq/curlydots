<?php

use App\Models\Project;
use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Models\TranslationValue;
use App\Modules\Translations\Repositories\TranslationKeyRepository;

uses(\Illuminate\Foundation\Testing\RefreshDatabase::class);

beforeEach(function () {
    $this->repository = new TranslationKeyRepository();
});

test('it updates translation key context', function () {
    $translationKey = TranslationKey::factory()->create([
        'context' => 'Original context',
    ]);

    $result = $this->repository->updateContext($translationKey, 'Updated context');

    expect($result->context)->toBe('Updated context');
    $this->assertDatabaseHas('translation_keys', [
        'id' => $translationKey->id,
        'context' => 'Updated context',
    ]);
});

test('it sets context when previously null', function () {
    $translationKey = TranslationKey::factory()->create([
        'context' => null,
    ]);

    $result = $this->repository->updateContext($translationKey, 'New context');

    expect($result->context)->toBe('New context');
    $this->assertDatabaseHas('translation_keys', [
        'id' => $translationKey->id,
        'context' => 'New context',
    ]);
});

test('it deletes translation key and cascades to values', function () {
    $translationKey = TranslationKey::factory()->create();
    $translationValue = TranslationValue::factory()->create([
        'translation_key_id' => $translationKey->id,
    ]);

    $this->repository->delete($translationKey);

    $this->assertDatabaseMissing('translation_keys', [
        'id' => $translationKey->id,
    ]);
    $this->assertDatabaseMissing('translation_values', [
        'id' => $translationValue->id,
    ]);
});

test('it deletes translation key without values', function () {
    $translationKey = TranslationKey::factory()->create();

    $this->repository->delete($translationKey);

    $this->assertDatabaseMissing('translation_keys', [
        'id' => $translationKey->id,
    ]);
});
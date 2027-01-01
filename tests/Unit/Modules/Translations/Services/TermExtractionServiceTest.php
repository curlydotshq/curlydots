<?php

use App\Models\Project;
use App\Modules\Translations\Services\LocalTermExtractor;
use App\Modules\Translations\Services\TermExtractionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();
    $this->project = Project::factory()->create();
});

test('it analyses each text once', function () {
    $this->partialMock(LocalTermExtractor::class)->shouldReceive('extract')->times(3)
        ->andReturnUsing(static fn (string $text): array => ["lemma of {$text}"]);
    $service = app(TermExtractionService::class);

    $service->extractForProject($this->project, ['a' => 'Save', 'b' => 'Save', 'c' => 'Open'], 'en');
    $terms = $service->extractForProject($this->project, ['x' => 'Open', 'y' => 'Close'], 'en');

    expect($terms)->toBe(['x' => ['lemma of Open'], 'y' => ['lemma of Close']]);
});

test('quill extracts meaningful terms independently of local word lists', function (string $language, string $text, string $term) {
    $rows = app(TermExtractionService::class)->extractMeaningful($this->project, ['k' => $text], language_token($language));
    expect($rows)->toHaveKey('k')->and($rows['k'])->toContain($term);
    Http::assertNothingSent();
})->with([
    ['en-US', 'The users', 'user'],
    ['cs', 'Projekty', 'projekt'],
    ['ar', 'كلمة المرور', 'كلمة المرور'],
    ['hi', 'परियोजना', 'परियोजना'],
    ['ja', 'パスワードを変更', 'パスワード'],
    ['zh-Hans', '修改密码', '密码'],
    ['th', 'ไฟล์', 'ไฟล์'],
    ['zz', 'Project', 'project'],
]);

test('the optional rust pass matches observed forms across chunks and keeps the original keys', function (string $language, string $common, string $base, string $plural, string $different) {
    config()->set('lemmatization.rust_languages', [$language]);
    $texts = ['one' => "$common $base {{count}}"];
    foreach (range(1, 200) as $index) {
        $texts[] = "SKU$index";
    }
    $texts += ['many' => $plural, 'other' => $different];
    $service = app(TermExtractionService::class);
    $actual = $service->extractForProject($this->project, $texts, language_token($language));
    expect($actual['one'])->toBe([$base])
        ->and($actual['many'])->toBe([$base])
        ->and($actual['other'])->toBe([$different])
        ->and($service->extractForProject($this->project, array_reverse($texts, true), language_token($language)))->toBe(array_reverse($actual, true));
    Http::assertNothingSent();
})->with([
    ['cs', 'pro', 'projekt', 'projekty', 'projektor'],
    ['pl', 'dla', 'projekt', 'projekty', 'projektor'],
    ['fi', 'ja', 'projekti', 'projektit', 'projektori'],
    ['da', 'og', 'projekt', 'projekter', 'projektor'],
    ['no', 'og', 'prosjekt', 'prosjekter', 'projektor'],
    ['ru', 'для', 'проект', 'проекты', 'проекторы'],
    ['ro', 'și', 'proiect', 'proiecte', 'proiector'],
    ['tr', 'için', 'proje', 'projeler', 'projektör'],
    ['uk', 'на', 'проєкт', 'проєкти', 'проєктор'],
])->skip(fn () => ! is_executable(base_path('nlp/target/release/curlydots-terms')), 'Build nlp with cargo build --release --locked');

test('missing Quill never falls back to local rules or Rust', function () {
    config()->set('lemmatization.rust_languages', ['*']);
    $service = app(TermExtractionService::class);
    $root = base_path();
    try {
        app()->useStoragePath(storage_path());
        app()->setBasePath(storage_path());
        expect($service->extractMeaningful($this->project, ['The projects'], 'en'))->toBeNull()
            ->and($service->extractMeaningful($this->project, ['Projekty'], 'cs'))->toBeNull();
    } finally {
        app()->setBasePath($root);
    }
    Http::assertNothingSent();
});

test('multilingual matching respects visible phrase boundaries and the source script', function (string $language, string $label, string $visible, string $hidden) {
    config()->set('lemmatization.rust_languages', ['*']);
    $rows = app(TermExtractionService::class)->extractForProject($this->project, [$label, $visible, $hidden], language_token($language));
    expect($rows)->not->toBeNull()
        ->and($rows[0])->toContain($label)
        ->and($rows[1])->toContain($label)
        ->and($rows[2])->not->toContain($label);
    Http::assertNothingSent();
})->with([
    ['vi', 'mật khẩu', '<b>Mật khẩu</b> {{id}}', '<b title="mật khẩu">mật và khẩu</b>'],
    ['cy', 'dull talu', 'Dull talu :name', 'Dull {{type}} talu'],
    ['ar', 'كلمة المرور', 'تغيير كلمة المرور', 'كلمة {{id}} المرور'],
    ['sw', 'barua pepe', 'Barua pepe {{name}}', 'barua <span></span> pepe'],
    ['bo', 'ཤོག་ངོས', 'ཤོག་ངོས།', 'ཤོག་{{type}}་ངོས'],
    ['zh-Hans', '密码', '修改密码', '{{密码}}'],
    ['ja', 'パスワード', 'パスワードを変更', '{{パスワード}}'],
    ['th', 'ไฟล์', 'ไฟล์ {{name}}', '{{ไฟล์}}'],
    ['ko', '비밀번호', '비밀번호 변경', '{{비밀번호}}'],
])->skip(fn () => ! is_executable(base_path('nlp/target/release/curlydots-terms')), 'Build nlp with cargo build --release --locked');

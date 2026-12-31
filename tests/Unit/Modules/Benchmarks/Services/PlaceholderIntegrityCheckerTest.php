<?php

use App\Modules\Benchmarks\Services\PlaceholderIntegrityChecker;

test('it allows expanded plural branches in Laravel trans_choice and ICU messages', function (string $source, string $candidate) {
    $checker = new PlaceholderIntegrityChecker;

    expect($checker->check($source, $candidate))->toBe([]);
})->with([
    'Romanian Laravel trans_choice split [2,19]/[20,*]' => [
        '{0} No files|{1} :count file|[2,*] :count files',
        '{0} Niciun fișier|{1} :count fișier|[2,19] :count fișiere|[20,*] :count de fișiere',
    ],
    'Hebrew Laravel trans_choice with {2} dual omitting :count' => [
        '{0} No days|{1} :count day|[2,*] :count days',
        '{0} אין ימים|{1} :count יום|{2} יומיים|[3,*] :count ימים',
    ],
    'Arabic Laravel trans_choice with {2} dual and 6 buckets' => [
        '{0} No files|{1} :count file|[2,*] :count files',
        '{0} لا توجد ملفات|{1} ملف واحد|{2} ملفان|[3,10] :count ملفات|[11,99] :count ملفًا|[100,*] :count ملف',
    ],
    'Czech Laravel trans_choice split [2,4]/[5,*]' => [
        '{0} No files|{1} :count file|[2,*] :count files',
        '{0} Žádné soubory|{1} :count soubor|[2,4] :count soubory|[5,*] :count souborů',
    ],
    'ICU plural with repeated named placeholder across 4 Polish branches' => [
        '{count, plural, one {{count} file} other {{count} files}}',
        '{count, plural, one {{count} plik} few {{count} pliki} many {{count} plików} other {{count} pliku}}',
    ],
    'ICU plural with Arabic omitting placeholder in one and two branches' => [
        '{count, plural, one {{count} file} other {{count} files}}',
        '{count, plural, zero {لا ملفات} one {ملف واحد} two {ملفان} few {{count} ملفات} many {{count} ملفًا} other {{count} ملف}}',
    ],
]);

test('it still catches dropped, renamed, or invented placeholders in plural messages', function () {
    $checker = new PlaceholderIntegrityChecker;

    $dropped = $checker->check(
        '{0} No files|{1} :count file|[2,*] :count files',
        '{0} Niciun fișier|{1} un fișier|[2,19] fișiere|[20,*] de fișiere',
    );
    expect($dropped)->toHaveCount(1)
        ->and($dropped[0]['explanation'])->toContain(':count');

    $invented = $checker->check(
        '{0} No files|{1} :count file|[2,*] :count files',
        '{0} Niciun fișier|{1} :count fișier|[2,19] :count fișiere {extra}|[20,*] :count de fișiere',
    );
    expect($invented)->toHaveCount(1)
        ->and($invented[0]['explanation'])->toContain('{extra}');

    // Non-plural strings keep strict multiset checking.
    expect($checker->check('{{name}} and {{name}}', '{{name}}'))->toHaveCount(1);
});

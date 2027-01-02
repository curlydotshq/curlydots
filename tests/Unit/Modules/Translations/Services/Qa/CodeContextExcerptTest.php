<?php

use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Services\Qa\CodeContextExcerpt;

function codeExcerpt(?string $context, string $key = 'task.delete'): string
{
    return CodeContextExcerpt::for((new TranslationKey)->forceFill(['key' => $key, 'context' => $context]));
}

test('all stored formats give the same excerpt without line numbers', function (string $context): void {
    expect(codeExcerpt($context))->toBe("File: src/A.vue\nfoo()\n\nt('task.delete')\n\nFile: src/B.vue\nt('task.delete', 2)");
})->with([
    'import' => [json_encode([
        ['filePath' => 'src/A.vue', 'lineNumber' => 3, 'snippet' => "foo()\n\nt('task.delete')", 'snippetStartLine' => 1],
        ['filePath' => 'src/B.vue', 'lineNumber' => 9, 'snippet' => "t('task.delete', 2)"],
    ])],
    'key upload' => ["src/A.vue:3\nfoo()\n\nt('task.delete')\n\nsrc/B.vue:9\nt('task.delete', 2)"],
]);

test('a note is kept as it is', function (): void {
    expect(codeExcerpt('Button in the task menu: deletes at once.'))->toBe('Button in the task menu: deletes at once.');
});

test('missing or unusable context gives nothing', function (?string $context): void {
    expect(codeExcerpt($context))->toBe('');
})->with([null, '', "  \n", '[]', '[{"lineNumber":3}]', '[null,7]']);

test('a location without a snippet is kept', function (): void {
    expect(codeExcerpt('[{"filePath":"src/A.vue","lineNumber":3}]'))->toBe('File: src/A.vue')
        ->and(codeExcerpt('src/A.vue:3'))->toBe('File: src/A.vue');
});

test('long context is cut around the use of the key', function (string $key, string $use): void {
    $snippet = implode("\n", [...array_fill(0, 200, str_repeat('ä', 100)), $use, ...array_fill(0, 200, str_repeat('b', 100))]);
    $context = json_encode(array_map(static fn (int $index): array => ['filePath' => "src/{$index}.ts", 'snippet' => $snippet], range(1, 10)));
    $excerpt = codeExcerpt($context, $key);

    expect(mb_strlen($excerpt))->toBeLessThanOrEqual(CodeContextExcerpt::MAX_LENGTH)->toBeGreaterThan(5000)
        ->and(substr_count($excerpt, $use))->toBe(5)
        ->and($excerpt)->toContain("ä\n{$use}\nb");
})->with([
    'whole key' => ['task.delete', "t('task.delete')"],
    'last part of the key' => ['task.delete', "t('delete')"],
]);

test('one very long line of code is cut around the key', function (string $use): void {
    $excerpt = codeExcerpt("src/a.min.js:1\n".str_repeat('x', 50000).$use.str_repeat('y', 50000));

    expect($excerpt)->toContain($use)->and(mb_strlen($excerpt))->toBe(300 + strlen("File: src/a.min.js\n"));
})->with(['whole key' => "t('task.delete')", 'last part of the key' => "t('delete')"]);

test('a note on one line is only cut to the whole limit', function (): void {
    $note = str_repeat('Shown in the menu. ', 60).'End.';

    expect(codeExcerpt($note))->toBe($note)
        ->and(mb_strlen(codeExcerpt(str_repeat('x', 50000))))->toBeGreaterThan(5900)->toBeLessThanOrEqual(CodeContextExcerpt::MAX_LENGTH);
});

test('a line number without a path is left out', function (): void {
    expect(codeExcerpt("line 12\nt('task.delete')\n\nline 40\nopen()"))->toBe("t('task.delete')\n\nopen()")
        ->and(codeExcerpt(implode("\n\n", array_map(static fn (int $line): string => "line {$line}\n// {$line} t('task.delete')", range(1, 8)))))->toEndWith('(Not shown: 3 more)');
});

test('the excerpt tells when uses are left out', function (): void {
    $context = static fn (int $uses): string => json_encode(array_map(static fn (int $index): array => ['filePath' => "src/{$index}.ts", 'snippet' => "// t('task.delete')"], range(1, $uses)));

    expect(codeExcerpt($context(5)))->not->toContain('Not shown')
        ->and(codeExcerpt($context(7)))->toEndWith("\n\n(Not shown: 2 more)");
});

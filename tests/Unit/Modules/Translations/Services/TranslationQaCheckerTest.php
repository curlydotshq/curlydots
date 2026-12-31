<?php

use App\Modules\Translations\Data\TranslationQaIssue;
use App\Modules\Translations\Services\Qa\TranslationQaChecker;

/**
 * @return list<string> "check severity confidence expected → actual", with "!" for issues worth a paid correction
 */
function qaIssues(string $source, string $target, string $key = 'some.key', string $context = ''): array
{
    return array_map(
        static fn (TranslationQaIssue $issue): string => sprintf(
            '%s%s %s/%s [%s → %s]',
            $issue->isAutoRepairable() ? '!' : '',
            $issue->check->value,
            $issue->severity->value,
            $issue->confidence->value,
            $issue->expected ?? '',
            $issue->actual ?? '',
        ),
        app(TranslationQaChecker::class)->check($source, $target, $key, $context),
    );
}

it('reports a certain discrepancy', function (string $source, string $target, array $expected): void {
    expect(qaIssues($source, $target))->toBe($expected);
})->with([
    'empty' => ['Save', '  ', ['!empty_value error/high [ → ]']],
    'translated name' => ['Hello {name}', 'Hallo {nombre}', ['!changed_variable error/high [{name} → {nombre}]']],
    'name in another script' => ['Hello {name}', 'Привет {имя}', ['!missing_variable error/high [{name} → ]']],
    'other syntax' => ['Hello {{ name }}', 'Hallo {name}', ['!changed_variable error/high [{{ name }} → {name}]']],
    'missing double braces' => ['{{count}} files in {{folder}}', '{{count}} Dateien', ['!missing_variable error/high [{{folder}} → ]']],
    'invented' => ['Welcome back', 'Willkommen zurück, {name}', ['!unexpected_variable error/high [ → {name}]']],
    'template literal' => ['Hi ${user}', 'Hallo ${benutzer}', ['!changed_variable error/high [${user} → ${benutzer}]']],
    'ruby' => ['Hi %{user}', 'Hallo', ['!missing_variable error/high [%{user} → ]']],
    'symfony' => ['Hi %user%', 'Hallo %benutzer%', ['!changed_variable error/high [%user% → %benutzer%]']],
    'positional braces' => ['{} of {}', '{} von', ['!missing_variable error/high [{} → ]']],
    'i18next nesting' => ['See $t(common.terms)', 'Siehe AGB', ['!missing_variable error/high [$t(common.terms) → ]']],
    'printf dropped' => ['%s sent %d files', '%s hat Dateien gesendet', ['!missing_variable error/high [%d → ]']],
    'printf swapped' => ['%s has %d', '%d hat %s', ['!incompatible_format error/high [%s → %d]', '!incompatible_format error/high [%d → %s]']],
    'printf type' => ['Total: %d', 'Summe: %s', ['!incompatible_format error/high [%d → %s]']],
    'objective-c object' => ['Hi %@', 'Hallo %s', ['!incompatible_format error/high [%@ → %s]']],
    'python' => ['%(count)d files', '%(count)s Dateien', ['!incompatible_format error/high [%(count)d → %(count)s]']],
    'unescaped percent' => ['%d%% done', '%d % erledigt', ['!incompatible_format error/high [%% → %]']],
    'icu lost a variable' => ['{count, plural, one {# file of {name}} other {# files of {name}}}', '{count, plural, one {# Datei} other {# Dateien}}', ['!missing_variable error/high [{name} → ]']],
    'icu not closed' => ['{count, plural, one {# file} other {# files}}', '{count, plural, one {# Datei} other {# Dateien}', ['!incompatible_format error/high [{count, plural, …} → ]']],
    'icu without other' => ['{count, plural, one {# file} other {# files}}', '{count, plural, one {# Datei} andere {# Dateien}}', ['!incompatible_format error/high [{count, plural, …} → ]']],
    'icu select key translated' => ['{g, select, male {He} other {They}}', '{g, select, männlich {Er} other {Sie}}', ['!incompatible_format error/high [{g, select: male|other} → {g, select: männlich|other}]']],
    'tag dropped' => ['Read <b>this</b>', 'Lies das', ['!broken_markup error/high [<b> </b> → ]']],
    'tag not closed' => ['Read <b>this</b>', 'Lies <b>das', ['!broken_markup error/high [</b> → ]']],
    'tags crossed' => ['<b><i>x</i></b>', '<b><i>y</b></i>', ['!broken_markup error/high [<b><i></i></b> → <b><i></b></i>]']],
    'numbered tag' => ['Open <0>settings</0>', 'Öffne <1>Einstellungen</1>', ['!broken_markup error/high [<0> </0> → <1> </1>]']],
    'component translated' => ['See <Link>terms</Link>', 'Siehe <Verweis>AGB</Verweis>', ['!broken_markup error/high [<Link> </Link> → <Verweis> </Verweis>]']],
    'attribute lost' => ['<a href="/x" class="btn">Go</a>', '<a href="/x">Los</a>', ['!broken_markup error/high [<a class="btn"> → ]']],
    'url' => ['See https://curlydots.com/pricing.', 'Siehe https://curlydots.com/preise.', ['!changed_link error/high [https://curlydots.com/pricing → https://curlydots.com/preise]']],
    'email' => ['Write to help@curlydots.com', 'Schreib an hilfe@curlydots.com', ['!changed_link error/high [help@curlydots.com → hilfe@curlydots.com]']],
    'line break lost' => ["One\nTwo", 'Eins Zwei', ['!line_breaks warning/high [1 line break → no line breaks]']],
    'written line break lost' => ['One\nTwo', 'Eins Zwei', ['!line_breaks warning/high [1 written \n → no written \n]']],
]);

it('reports an uncertain discrepancy without paying for a correction', function (string $source, string $target, array $expected, string $context = ''): void {
    expect(qaIssues($source, $target, context: $context))->toBe($expected);
})->with([
    'number' => ['Save 20%', 'Spare 25 %', ['changed_number warning/medium [20 → 25]']],
    'number lost' => ['Up to 500 keys', 'Viele Schlüssel', ['changed_number warning/medium [500 → ]']],
    'colon' => ['Hi :name', 'Hallo :Nombre', ['changed_variable error/medium [:name → :Nombre]']],
    'quoted braces' => ["File '{file}' is missing", 'Datei fehlt', ['missing_variable error/medium [{file} → ]']],
    'capitalized note' => ['{Optional} Add a note', '{Freiwillig} Notiz', ['changed_variable error/medium [{Optional} → {Freiwillig}]']],
    'count in one plural variant' => ['1 file|{count} files', '1 Datei|mehrere Dateien', ['missing_variable error/medium [{count} → ]']],
    'precision' => ['%.2f km', '%.1f km', ['incompatible_format warning/medium [%.2f → %.1f]']],
    'only a break tag' => ['One<br>two', 'Eins zwei', ['broken_markup warning/medium [<br> → ]']],
    'relative link' => ['<a href="/terms">Terms</a>', '<a href="/de/agb">AGB</a>', ['changed_link warning/medium [<a href="/terms"> → <a href="/de/agb">]']],
    'double space' => ['One two', 'Eins  zwei', ['whitespace warning/medium [single spaces → several spaces in a row]']],
    'dollar sign or template literal' => ['Costs ${price}', 'Kostet {price}', ['changed_variable error/medium [${price} → {price}]']],
    'edge space is certain but the model cannot restore it' => ['Name: ', 'Name:', ['whitespace warning/high [a space at the end → no space at the end]']],
]);

it('takes the code context as evidence for an ambiguous variable', function (): void {
    expect(qaIssues('Hi :name', 'Hallo', context: "__('greeting', ['name' => \$user->name])"))->toBe(['!missing_variable error/high [:name → ]'])
        ->and(qaIssues('Hi :name', 'Hallo'))->toBe(['missing_variable error/medium [:name → ]']);
});

it('accepts a legitimate translation', function (string $source, string $target, string $key = 'some.key', string $context = ''): void {
    expect(qaIssues($source, $target, $key, $context))->toBe([]);
})->with([
    'reordered' => ['{user} invited {guest}', '{guest} wurde von {user} eingeladen'],
    'spaces in braces' => ['Hi {{ name }}', 'Hallo {{name}}'],
    'repeated variable' => ['{name} is here', '{name} ist da, {name}!'],
    'numbered printf' => ['%s has %d', '%2$d gehören %1$s'],
    'printf glued to a word' => ['%s settings', '%sinställningar'],
    'printf before kanji' => ['Delete %s', '%sを削除'],
    'seconds' => ['%ds ago', 'vor %d s'],
    'percentage' => ['100% sure', '100 % sicher'],
    'percentage before a word' => ['50% discount', '50 % de descuento'],
    'percentage glued to a word' => ['Get 20%', 'Obtén 20 %dto'],
    'escaped percent' => ['%d%% done', '%d %% erledigt'],
    'date pattern' => ['%Y-%m-%d', '%d.%m.%Y'],
    'escaped braces' => ['Type \{name\} here', 'Gib \{Name\} ein'],
    'quoted brace' => ["Use '{' to start", "Beginne mit '{'"],
    'vue-i18n literal' => ["mail{'@'}acme", "post{'@'}acme"],
    'braces around a phrase' => ['Use {curly braces}', 'Nutze {geschweifte Klammern}'],
    'optional ending' => ['Add file{s}', 'Datei{en} hinzufügen'],
    'empty code block' => ['Write function () {}', 'Schreibe function () {}'],
    'laravel capitalization' => ['welcome, :name', ':Name, willkommen'],
    'time and ratio' => ['Meet at 10:30, ratio 3:2', 'Treffen um 10:30, Verhältnis 3:2'],
    'emoji code' => ['Done :tada:', 'Fertig :tada:'],
    'colon without a space' => ['Note: read this', 'Attention :lisez'],
    'price' => ['Pay $5', '5 $ zahlen'],
    'price variable' => ['Costs ${price}', 'Kostet {price} $'],
    'more plural categories' => ['{n, plural, one {# file} other {# files}}', '{n, plural, one {# файл} few {# файла} many {# файлов} other {# файла}}'],
    'icu branch without the number' => ['{n, plural, one {# <b>file</b>} other {# <b>files</b>}}', '{n, plural, =1 {ein <b>Datei</b>} one {# <b>Datei</b>} other {# <b>Dateien</b>}}'],
    'laravel selectors' => ['{0} No files|{1} One file|[2,*] :count files', '{0} Keine|{1} Eine|[2,4] :count Dateien|[5,*] :count Dateien'],
    'singular key without count' => ['{{count}} file', 'Eine Datei', 'files_one'],
    'singular key with count' => ['One file', '{{count}} файл', 'files_one'],
    'comparison signs' => ['a < b and b > c', 'a < b und b > c'],
    'heart' => ['We <3 you', 'Wir <3 dich'],
    'note in angle brackets' => ['Enter <your name>', 'Gib <deinen Namen> ein'],
    'moved tags' => ['<b>New</b>: <i>beta</i>', '<i>Beta</i>: <b>neu</b>'],
    'break tag style' => ['One<br>two', 'Eins<br />zwei'],
    'translated title' => ['<a href="/x" title="Open">Go</a>', '<a title="Öffnen" href="/x">Los</a>'],
    'language in a url' => ['https://curlydots.com/en/docs', 'https://curlydots.com/de/docs/'],
    'url before a full stop' => ['See https://curlydots.com', '参照https://curlydots.com。'],
    'markdown link' => ['[Docs](https://curlydots.com/docs)', '[Doku](https://curlydots.com/docs).'],
    'sample email' => ['name@example.com', 'nombre@ejemplo.com'],
    'line endings' => ["One\r\nTwo", "Eins\nZwei"],
    'file path' => ['Open C:\new', 'Öffne den Ordner C:\neu'],
    'markup formatting' => ["<ul>\n<li>a</li>\n</ul>", '<ul><li>b</li></ul>'],
    'full-width punctuation' => ['Name: ', '名前：'],
    'separators' => ['1,234.50 of 10,000', '1.234,50 von 10 000'],
    'no separators' => ['1,000 keys', '1000 Schlüssel'],
    'indian grouping' => ['100,000 keys', '1,00,000 keys!'],
    'date order' => ['12/31/2026', '31.12.2026'],
    'number word' => ['3 steps', 'drei Schritte'],
    'digit for a word' => ['Two steps', '2 Schritte'],
    'ordinal' => ['1st place', '1. Platz'],
    'arabic digits' => ['Page 25', 'صفحة ٢٥'],
    'ten thousands' => ['20,000 keys', '2万キー'],
    'twelve hours' => ['Opens at 3 PM', 'Öffnet um 15 Uhr'],
    'entity' => ['It&#39;s here', 'Es ist da'],
    'blank source' => [' ', 'x'],
]);

it('identifies the same discrepancy across wordings and different ones apart', function (): void {
    $fingerprint = static fn (string $source, string $target): string => app(TranslationQaChecker::class)->check($source, $target)[0]->fingerprint();

    expect($fingerprint('Hello {name}', 'Hallo'))->toBe($fingerprint('Hi there {name}', 'Guten Tag'))
        ->and($fingerprint('Hello {name}', 'Hallo'))->not->toBe($fingerprint('Hello {user}', 'Hallo'));
});

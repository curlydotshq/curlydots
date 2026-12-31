<?php

use App\Modules\Translations\Services\LocalTermExtractor;
use Symfony\Component\Process\Process;

test('it finds the meaningful words in their base form', function (string $language, string $text, array $terms): void {
    expect((new LocalTermExtractor)->extract($text, $language))->toBe($terms);
})->with([
    'english plurals' => ['en-US', 'Show all users and their categories', ['category', 'show', 'user']],
    'english plurals ending in -es' => ['en', 'Boxes, searches, caches, approaches, statuses, databases', ['approach', 'box', 'cache', 'database', 'search', 'status']],
    'english irregular plurals' => ['en', 'People, children, indices, cookies', ['child', 'cookie', 'index', 'person']],
    'english apostrophes' => ['en', "The user's team and the users’ teams don't match", ['match', 'team', 'user']],
    'acronyms and product names' => ['en', 'URLs, APIs, HTTPS, SMS and macOS', ['api', 'https', 'macos', 'sms', 'url']],
    'acronym plurals in any language' => ['de', 'SKUs, CPUs und PDFs', ['cpu', 'pdf', 'sku']],
    'function words behind a plural' => ['en', 'Others', []],
    'verbs that are function words' => ['en', 'You do not have access. All done', ['access']],
    'single letters' => ['en', 'Plan B', ['plan']],
    'english plurals ending in -oes' => ['en', 'heroes echoes shoes', ['echo', 'hero', 'shoe']],
    'german gender forms' => ['de', 'Benutzer:innen, Kund*innen', ['benutzer', 'kund']],
    'german' => ['de-DE', 'Die Einstellungen und Möglichkeiten für alle Benutzer', ['benutzer', 'einstellung', 'möglichkeit']],
    'french' => ['fr', 'L’utilisateur et les utilisateurs des tableaux', ['tableau', 'utilisateur']],
    'spanish' => ['es-ES', 'Los usuarios y sus traducciones', ['traducción', 'usuario']],
    'portuguese' => ['pt-BR', 'Usuários e traduções', ['tradução', 'usuário']],
    'italian elision' => ['it', "L'utente e l'account", ['account', 'utente']],
    'language without rules' => ['cs', 'Všichni uživatelé: 25', ['uživatelé', 'všichni']],
    'custom language' => ['und-x-klingon', 'nuqneH users', ['nuqneh', 'users']],
    'chinese' => ['zh-Hans', '保存用户设置', ['保存', '用户', '设置']],
    'japanese' => ['ja', 'ユーザーの設定を保存しました', ['ユーザー', '保存', '設定']],
    'decomposed characters' => ['fr', "Donne\u{0301}es", ['donnée']],
    'nothing meaningful' => ['en', '25 % of the', []],
]);

test('it does not merge different words', function (string $language, string $text, array $terms): void {
    expect((new LocalTermExtractor)->extract($text, $language))->toBe($terms);
})->with([
    'words that only look plural' => ['en', 'access address analysis bus canvas focus lens news status', ['access', 'address', 'analysis', 'bus', 'canvas', 'focus', 'lens', 'news', 'status']],
    'words with another meaning in singular' => ['en', 'goods means customs leaves data date media medium', ['customs', 'data', 'date', 'goods', 'leaves', 'means', 'media', 'medium']],
    'words sharing a stem' => ['en', 'organ organization universe university count account', ['account', 'count', 'organ', 'organization', 'universe', 'university']],
    'verbs near nouns' => ['en', 'serves rates beta dice', ['beta', 'dice', 'rate', 'serve']],
    'german adjectives' => ['de', 'jung jungen', ['jung', 'jungen']],
    'english words with their own meaning in plural' => ['en', 'proceeds proceed physics cors', ['cors', 'physics', 'proceed', 'proceeds']],
    'french words ending in -s' => ['fr', 'repos repo tiers tier fils fil pays pay', ['fil', 'fils', 'pay', 'pays', 'repo', 'repos', 'tier', 'tiers']],
    'spanish weekdays' => ['es', 'martes marte lunes jueves viernes', ['jueves', 'lunes', 'marte', 'martes', 'viernes']],
    'french course and court' => ['fr', 'cours cour accès processus', ['accès', 'cour', 'cours', 'processus']],
]);

test('it never turns placeholders, markup or addresses into terms', function (string $text, array $terms): void {
    expect((new LocalTermExtractor)->extract($text, 'en'))->toBe($terms);
})->with([
    'braces' => ['{name} sent {{ total }} invoices to ${team} and #{owner}', ['invoice', 'sent']],
    'laravel' => ['Invoice :number for :Customer', ['invoice']],
    'printf' => ['%s of %1$d invoices, %(size)s, %.2f, %@', ['invoice']],
    'percent sign in text' => ['100% secure, 50% discount', ['discount', 'secure']],
    'symfony' => ['Invoice %invoice_number%', ['invoice']],
    'i18next and vue references' => ['Invoice $t(common.save) @:menu.title @.lower:menu.open @:(menu.close)', ['invoice']],
    'markup' => ['<a href="/billing" title="Plan">Invoice</a><br/>&nbsp;paid &amp; sent', ['invoice', 'paid', 'sent']],
    'addresses' => ['Mail billing@example.com or see https://example.com/plans?tab=:id', ['mail', 'see']],
    'plural message' => ['{count, plural, =0 {No invoices} one {# invoice for {customer}} other {# invoices, {days, plural, one {day} other {days}} left}}', ['day', 'invoice', 'left']],
    'escaped markup' => ['&lt;strong&gt;Invoice&lt;/strong&gt;', ['invoice']],
    'code variables' => ['Invoice $number <%= customer %>', ['invoice']],
    'address without scheme' => ['Visit www.example.com', ['visit']],
    'only a placeholder' => ['{user}', []],
]);

test('it finds placeholders next to text without spaces', function (string $text, array $terms): void {
    expect((new LocalTermExtractor)->extract($text, 'zh-Hans'))->toBe($terms);
})->with([
    'laravel' => ['欢迎:name回来', ['回来', '欢迎']],
    'url' => ['保存https://example.com/plans用户', ['保存', '用户']],
    'email' => ['保存support@example.com用户', ['保存', '用户']],
    'printf' => ['保存%ld用户', ['保存', '用户']],
    'vue reference' => ['保存@:menu.title用户', ['保存', '用户']],
]);

test('it does not cut words with accented letters', function (string $language, string $text, array $terms): void {
    expect((new LocalTermExtractor)->extract($text, $language))->toBe($terms);
})->with([
    'after a colon' => ['fr', 'Options :détails', ['détail', 'option']],
    'after a dollar sign' => ['de', '$größe', ['größe']],
    'in an email address' => ['de', 'Mail jürgen@example.com info@müller.de', ['mail']],
]);

test('it survives deeply nested messages with little stack and memory', function (string $jit): void {
    $script = 'require $argv[1]; (new App\Modules\Translations\Services\LocalTermExtractor)'
        .'->extract(str_repeat("{a,select,b{", 833).str_repeat("}}", 833)." users", "en"); echo "done";';
    $process = new Process([
        PHP_BINARY, '-d', "pcre.jit={$jit}", '-d', 'memory_limit=128M', '-d', 'zend.max_allowed_stack_size=1M',
        '-r', $script, base_path('vendor/autoload.php'),
    ]);
    $process->run();

    expect($process->getOutput())->toBe('done');
})->with(['with JIT' => '1', 'without JIT' => '0']);

test('it handles broken input', function (string $text, array $terms): void {
    expect((new LocalTermExtractor)->extract($text, 'en'))->toBe($terms);
})->with([
    'invalid utf-8' => ["Broken \xff users", ['broken', 'user']],
    'unclosed message' => ['{count, plural, one {invoice', ['count', 'invoice', 'one', 'plural']],
    'blank' => [" \n", []],
]);

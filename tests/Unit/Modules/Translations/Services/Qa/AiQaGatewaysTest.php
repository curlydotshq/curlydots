<?php

use App\Modules\AiUsage\Data\AiProviderCredentials;
use App\Modules\AiUsage\Enums\AiCredentialSource;
use App\Modules\Translations\Enums\TranslationQaCheck;
use App\Modules\Translations\Enums\TranslationQaConfidence;
use App\Modules\Translations\Exceptions\AiProviderRequestException;
use App\Modules\Translations\Services\Qa\AnthropicHaikuQaGateway;
use App\Modules\Translations\Services\Qa\GeminiDecisionsQaGateway;
use App\Modules\Translations\Services\Qa\OpenAiDecisionsQaGateway;
use Illuminate\Support\Facades\Http;

test('openai decisions gateway asks about glossary apart from the shared input and about meaning both ways, and reports what a judge decides from a low threshold', function () {
    Http::fake([
        'https://api.openai.com/v1/decisions' => Http::sequence()
            ->push([
                'model' => 'gpt-6-luna',
                'answers' => [
                    ['type' => 'predicate', 'name' => '10_meaning_mismatch', 'probability' => 0.95],
                    ['type' => 'predicate', 'name' => '10_terminology_0', 'probability' => 0.50],
                    ['type' => 'predicate', 'name' => '11_meaning_mismatch', 'probability' => 0.49],
                    ['type' => 'refusal', 'name' => '11_terminology_0'],
                ],
                'usage' => [
                    'input_tokens' => 200,
                    'output_tokens' => 0,
                    'input_tokens_details' => ['cached_tokens' => 30, 'cache_write_tokens' => 10],
                ],
            ], 200, ['x-request-id' => 'req_123'])
            ->push([
                'model' => 'gpt-6-luna',
                'answers' => [
                    ['type' => 'predicate', 'name' => '10_meaning_in_input', 'probability' => 0.60],
                    ['type' => 'predicate', 'name' => '10_untranslated', 'probability' => 0.84],
                    ['type' => 'predicate', 'name' => '10_tone_mismatch', 'probability' => 0.49],
                    ['type' => 'predicate', 'name' => '11_meaning_in_input', 'probability' => 0.51],
                    ['type' => 'predicate', 'name' => '11_untranslated', 'probability' => 0.12],
                    ['type' => 'predicate', 'name' => '11_tone_mismatch', 'probability' => 0.52],
                ],
                'usage' => [
                    'input_tokens' => 40,
                    'output_tokens' => 0,
                    'input_tokens_details' => ['cached_tokens' => 10, 'cache_write_tokens' => 0],
                ],
            ], 200, ['x-request-id' => 'req_124']),
    ]);

    $credentials = new AiProviderCredentials('openai', AiCredentialSource::Platform, 'sk-test', model: 'gpt-6-luna');
    $result = app(OpenAiDecisionsQaGateway::class)->evaluate(
        $credentials,
        [[
            'id' => '10',
            'key' => 'workspace.delete',
            'source' => 'Delete workspace',
            'target' => 'Bereich öffnen',
            'glossary_terms' => [['term' => 'workspace', 'translations' => ['Arbeitsbereich', 'Workspace'], 'meaning' => 'Shared area of a team']],
        ], [
            'id' => '11',
            'key' => 'member.add',
            'source' => 'Add member',
            'target' => 'Person hinzufügen',
            'glossary_terms' => [['term' => 'member', 'translations' => ['Mitglied'], 'meaning' => null]],
        ]],
        [
            'source_language' => 'English (en, formality: neutral)',
            'target_language' => 'German (de, formality: informal)',
            'source_language_name' => 'English',
            'target_language_name' => 'German',
            'project_context' => 'Team app',
            'language_rules' => 'Use du.',
        ],
        30,
    );

    expect($result['findings'])->toHaveCount(4);
    expect($result['findings'][0]['check'])->toBe(TranslationQaCheck::MeaningMismatch);
    expect($result['findings'][0]['confidence'])->toBe(TranslationQaConfidence::High);
    expect($result['findings'][1]['check'])->toBe(TranslationQaCheck::TerminologyInconsistency);
    expect($result['findings'][1]['expected'])->toBe('Arbeitsbereich / Workspace');
    expect($result['findings'][1]['glossary_index'])->toBe(0);
    expect($result['findings'][1]['confidence'])->toBe(TranslationQaConfidence::Medium);
    expect([$result['findings'][2]['id'], $result['findings'][2]['check']])->toBe(['11', TranslationQaCheck::MeaningMismatch]);
    expect([$result['findings'][3]['id'], $result['findings'][3]['check']])->toBe(['11', TranslationQaCheck::ToneMismatch]);
    expect($result['usage']->inputTokens)->toBe(240);
    expect($result['usage']->cachedInputTokens)->toBe(40);
    expect($result['usage']->cacheWriteInputTokens)->toBe(10);
    expect($result['usage']->outputTokens)->toBe(0);
    expect($result['provider_request_id'])->toBe('req_123');

    [$aboutTexts, $aboutInput] = Http::recorded()->map(fn (array $exchange): array => $exchange[0]->data())->all();
    $questions = array_column($aboutTexts['questions'], 'instructions', 'name');
    $texts = "**English:** Delete workspace\n\n**German:** Bereich öffnen\n\n";
    expect($aboutTexts['input'])->not->toContain('workspace');
    expect(array_keys($questions))->toBe(['10_meaning_mismatch', '10_terminology_0', '11_meaning_mismatch', '11_terminology_0']);
    expect($questions['10_meaning_mismatch'])->toStartWith("**App:** Team app\n\n**Key:** `workspace.delete` (shows where the app uses the text)\n\n{$texts}Would someone");
    expect($questions['10_terminology_0'])->toStartWith("{$texts}**Glossary:** workspace → Arbeitsbereich or Workspace\n\n**Meaning of \"workspace\":** Shared area of a team\n\nDoes the German text");
    expect($questions['11_terminology_0'])->toContain('**Glossary:** member → Mitglied')->not->toContain('**Meaning of');
    expect(json_decode($aboutInput['input'], true)['items'][0]['target'])->toBe('Bereich öffnen');
    expect($aboutInput['questions'][0]['instructions'])->toStartWith("Key 'workspace.delete'. Source (English): \"Delete workspace\". Translation (German): \"Bereich öffnen\". Would someone");
    expect(array_column($aboutInput['questions'], 'name'))->toBe(['10_meaning_in_input', '10_untranslated', '10_tone_mismatch', '11_meaning_in_input', '11_untranslated', '11_tone_mismatch']);
});

test('gemini decisions gateway asks the same questions in two requests and reports suspicions with their glossary term', function () {
    Http::fake([
        'https://generativelanguage.googleapis.com/v1beta/decisions' => Http::sequence()
            ->push([
                'answers' => [
                    '20_meaning_mismatch' => ['type' => 'noul', 'noul' => 0.15, 'confidence' => 0.85],
                    '20_terminology_0' => ['type' => 'noul', 'noul' => 0.20, 'confidence' => 0.80],
                    '20_terminology_1' => ['type' => 'noul', 'noul' => 0.55, 'confidence' => 0.55],
                ],
                'usage' => ['total_input_tokens' => 180, 'cached_input_tokens' => 20],
            ])
            ->push([
                'answers' => [
                    '20_meaning_in_input' => ['type' => 'noul', 'noul' => 0.51, 'confidence' => 0.51],
                    '20_untranslated' => ['type' => 'noul', 'noul' => 0.84, 'confidence' => 0.84],
                ],
                'usage' => ['total_input_tokens' => 40],
            ]),
    ]);

    $credentials = new AiProviderCredentials('gemini', AiCredentialSource::Platform, 'gem-test', model: 'gemini-decision-2');
    $result = app(GeminiDecisionsQaGateway::class)->evaluate(
        $credentials,
        [[
            'id' => '20',
            'key' => 'auth.logout',
            'source' => 'Log out of account',
            'target' => 'Konto löschen',
            'glossary_terms' => [
                ['term' => 'account', 'translations' => ['Benutzerkonto'], 'meaning' => null],
                ['term' => 'log out', 'translations' => ['abmelden', 'ausloggen'], 'meaning' => null],
            ],
        ]],
        [
            'source_language' => 'English (en)',
            'target_language' => 'German (de)',
            'source_language_name' => 'English',
            'target_language_name' => 'German',
            'project_context' => '',
            'language_rules' => '',
        ],
        30,
    );

    expect($result['findings'])->toBe([
        ['id' => '20', 'check' => TranslationQaCheck::TerminologyInconsistency, 'confidence' => TranslationQaConfidence::Medium, 'expected' => 'abmelden / ausloggen', 'glossary_index' => 1],
        ['id' => '20', 'check' => TranslationQaCheck::MeaningMismatch, 'confidence' => TranslationQaConfidence::Medium, 'expected' => null],
    ]);
    expect($result['usage']->inputTokens)->toBe(220);
    expect($result['usage']->cachedInputTokens)->toBe(20);

    [$aboutTexts, $aboutInput] = Http::recorded()->map(fn (array $exchange): array => $exchange[0]->data())->all();
    expect(array_keys($aboutTexts['questions']))->toBe(['20_meaning_mismatch', '20_terminology_0', '20_terminology_1']);
    expect($aboutTexts['questions']['20_meaning_mismatch']['type'])->toBe('noul');
    expect($aboutTexts['questions']['20_meaning_mismatch']['instructions'])->toContain("**English:** Log out of account\n\n**German:** Konto löschen");
    expect($aboutTexts['input'][0]['text'])->not->toContain('Konto');
    expect(array_keys($aboutInput['questions']))->toBe(['20_meaning_in_input', '20_untranslated']);
    expect(json_decode($aboutInput['input'][0]['text'], true)['items'][0]['target'])->toBe('Konto löschen');
});

test('anthropic haiku gateway tells which glossary term a finding is about and drops one it cannot assign', function () {
    $finding = static fn (string $id, string $check, ?int $glossaryIndex = null): array => ['id' => $id, 'check' => $check, 'glossary_index' => $glossaryIndex];
    Http::fake([
        'https://api.anthropic.com/v1/messages' => Http::response([
            'id' => 'msg_456',
            'content' => [[
                'type' => 'text',
                'text' => json_encode(['findings' => [
                    $finding('30', 'tone_mismatch', 0),
                    $finding('30', 'terminology_inconsistency', 1),
                    $finding('30', 'terminology_inconsistency', 1),
                    $finding('30', 'terminology_inconsistency', 2),
                    $finding('30', 'terminology_inconsistency'),
                    $finding('31', 'meaning_mismatch'),
                ]], JSON_THROW_ON_ERROR),
            ]],
            'usage' => ['input_tokens' => 310, 'output_tokens' => 45],
        ], 200, ['request-id' => 'req_anth_456']),
    ]);

    $credentials = new AiProviderCredentials('anthropic', AiCredentialSource::Platform, 'sk-ant-test', model: 'claude-haiku-5-5');
    $result = app(AnthropicHaikuQaGateway::class)->evaluate(
        $credentials,
        [[
            'id' => '30',
            'key' => 'greeting',
            'source' => 'Welcome back to your workspace',
            'target' => 'Willkommen zurück in Ihrem Bereich',
            'glossary_terms' => [
                ['term' => 'welcome', 'translations' => ['Hallo'], 'meaning' => null],
                ['term' => 'workspace', 'translations' => ['Arbeitsbereich', 'Workspace'], 'meaning' => 'Shared area of a team'],
            ],
        ]],
        [
            'source_language' => 'English (en)',
            'target_language' => 'German (de)',
            'source_language_name' => 'English',
            'target_language_name' => 'German',
            'project_context' => '',
            'language_rules' => 'Always use informal du.',
        ],
        30,
    );

    expect($result['findings'])->toBe([
        ['id' => '30', 'check' => TranslationQaCheck::ToneMismatch, 'confidence' => TranslationQaConfidence::High, 'expected' => null],
        ['id' => '30', 'check' => TranslationQaCheck::TerminologyInconsistency, 'confidence' => TranslationQaConfidence::High, 'expected' => 'Arbeitsbereich / Workspace', 'glossary_index' => 1],
    ]);
    expect($result['usage']->inputTokens)->toBe(310);
    expect($result['usage']->outputTokens)->toBe(45);
    expect($result['provider_request_id'])->toBe('req_anth_456');
    Http::assertSent(fn ($request): bool => str_contains($request['messages'][0]['content'][0]['text'], '{"index":1,"term":"workspace","translations":["Arbeitsbereich","Workspace"],"meaning":"Shared area of a team"}'));
});

test('texts do not count as checked when a decisions api leaves out an answer', function (string $gateway, string $provider, array $answers): void {
    Http::fake(['*' => Http::response(['answers' => $answers])]);
    $check = fn () => app($gateway)->evaluate(new AiProviderCredentials($provider, AiCredentialSource::Platform, 'test-key'), [
        ['id' => '10', 'key' => 'a', 'source' => 'Open', 'target' => 'Öffnen', 'glossary_terms' => []],
        ['id' => '11', 'key' => 'b', 'source' => 'Close', 'target' => 'Öffnen', 'glossary_terms' => []],
    ], ['source_language' => 'en', 'target_language' => 'de', 'source_language_name' => 'English', 'target_language_name' => 'German', 'project_context' => null, 'language_rules' => null], 10);

    expect($check)->toThrow(AiProviderRequestException::class);
})->with([
    'openai' => [OpenAiDecisionsQaGateway::class, 'openai', [['type' => 'predicate', 'name' => '10_meaning_mismatch', 'probability' => 0.1]]],
    'gemini' => [GeminiDecisionsQaGateway::class, 'gemini', ['10_meaning_mismatch' => ['type' => 'noul', 'noul' => 0.1]]],
]);

test('anthropic haiku gateway sends the code and what each wording means, and expects the wording that is not used', function (): void {
    Http::fake(['https://api.anthropic.com/v1/messages' => Http::response([
        'content' => [['type' => 'text', 'text' => json_encode(['findings' => [['id' => '10', 'check' => 'terminology_inconsistency', 'glossary_index' => 0]]])]],
        'stop_reason' => 'end_turn',
        'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
    ])]);
    $result = app(AnthropicHaikuQaGateway::class)->evaluate(
        new AiProviderCredentials('anthropic', AiCredentialSource::Platform, 'sk-ant-test', model: 'claude-haiku-5-5'),
        [[
            'id' => '10',
            'key' => 'chat.delete',
            'source' => 'Delete message',
            'target' => 'Hinweis löschen',
            'glossary_terms' => [['term' => 'message', 'translations' => ['Nachricht', 'Hinweis'], 'meaning' => 'Text a user sends', 'meanings' => ['Text a user sends', 'Notice'], 'used' => ['Hinweis']]],
            'code_context' => 'File: src/Chat.vue',
        ]],
        ['source_language' => 'English', 'target_language' => 'German', 'source_language_name' => 'English', 'target_language_name' => 'German', 'project_context' => null, 'language_rules' => null],
        30,
    );

    expect($result['findings'])->toHaveCount(1)->and($result['findings'][0]['expected'])->toBe('Nachricht');
    $sent = Http::recorded()[0][0]['messages'][0]['content'][0]['text'];
    expect($sent)->toContain('Chat.vue')->toContain('"meanings":["Text a user sends","Notice"],"used":["Hinweis"]');
});

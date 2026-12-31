<?php

use App\Modules\Projects\Services\LanguageTokenService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind a different classes or traits.
|
*/

pest()->extend(TestCase::class);

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function something()
{
    // ..
}

function language_token(string $tag, ?string $formality = null): string
{
    return app(LanguageTokenService::class)->canonicalToken($tag, $formality);
}

/**
 * Configures fresh keys for team AI provider keys. With $sealed, stored keys also get
 * the sealed layer; $canDecrypt false makes this process a web pod that holds only
 * the public half.
 *
 * @return array{master: string, public: string|null, private: string|null}
 */
function useAiCredentialKeys(bool $sealed = false, bool $canDecrypt = true): array
{
    $keyPair = $sealed ? sodium_crypto_box_keypair() : null;
    $keys = [
        'master' => base64_encode(random_bytes(32)),
        'public' => $keyPair === null ? null : base64_encode(sodium_crypto_box_publickey($keyPair)),
        'private' => $keyPair === null ? null : base64_encode($keyPair),
    ];

    config([
        'ai_credentials.enabled' => true,
        'ai_credentials.require_deployment_guarantees' => false,
        'ai_credentials.process_role' => 'web',
        'ai_credentials.attestations' => null,
        'ai_credentials.worker.queue' => null,
        'ai_credentials.sealing.previous_private_keys' => null,
        'ai_credentials.sealing.previous_private_keys_file' => null,
        'ai_credentials.transport.edge_secret' => null,
        'ai_credentials.transport.edge_secret_file' => null,
        'ai_credentials.master_key' => $keys['master'],
        'ai_credentials.master_key_file' => null,
        'ai_credentials.previous_master_keys' => null,
        'ai_credentials.previous_master_keys_file' => null,
        'ai_credentials.sealing.public_key' => $keys['public'],
        'ai_credentials.sealing.private_key' => $canDecrypt ? $keys['private'] : null,
        'ai_credentials.sealing.private_key_file' => null,
    ]);

    return $keys;
}

function keyLeakLogContents(string $path): string
{
    return is_file($path) ? (string) file_get_contents($path) : '';
}

/**
 * Every row of every table, as one string, to search for a key that must not be there.
 */
function keyLeakWholeDatabase(): string
{
    return collect(Schema::getTableListing(schemaQualified: false))
        ->map(fn (string $table): string => $table.': '.DB::table($table)->get()->toJson())
        ->implode("\n");
}

/**
 * Sends the public withdrawal or cancellation form and, when it matched a
 * contract, confirms it through the emailed link as the customer would. Returns
 * the confirmation's answer, or for a declaration that got no link, its stored
 * result as support sees it, so tests can check both the same way.
 *
 * @param  array<string, mixed>  $form
 */
function declareAndConfirm(string $type, array $form): Illuminate\Testing\TestResponse
{
    Illuminate\Support\Str::createRandomStringsUsing(fn (): string => 'confirm-token');
    $intake = test()->postJson('/api/contracts/'.$type, $form);
    Illuminate\Support\Str::createRandomStringsNormally();

    $declaration = App\Modules\Billing\Models\BillingContractDeclaration::query()->latest('id')->first();

    if ($intake->status() !== 201 || $declaration === null) {
        return $intake;
    }

    if ($declaration->outcome !== App\Modules\Billing\Enums\ContractDeclarationOutcome::AwaitingVerification) {
        return Illuminate\Testing\TestResponse::fromBaseResponse(response()->json(App\Modules\Billing\Data\ContractDeclarationReceiptData::fromModel($declaration)->toArray(), 201));
    }

    return test()->postJson('/api/contracts/confirm', ['declaration' => $declaration->id, 'token' => 'confirm-token']);
}

/**
 * A provider's answer when it stops at the output cap partway through the JSON, in
 * that provider's own format: 1,000 input tokens (OpenAI: 200 of them cached) and
 * 4,000 output tokens, 3,900 of them reasoning. $echo lands in the ID and the text.
 *
 * @return array<string, mixed>
 */
function truncatedProviderResponse(string $provider, string $echo = ''): array
{
    $text = '{"translated_value":"Bon'.$echo;

    return match ($provider) {
        'openai' => [
            'id' => 'resp_'.($echo ?: 'cut1'),
            'model' => 'gpt-6.1-terra',
            'status' => 'incomplete',
            'incomplete_details' => ['reason' => 'max_output_tokens'],
            'output' => [
                ['type' => 'reasoning', 'id' => 'rs_1', 'summary' => []],
                ['type' => 'message', 'id' => 'msg_1', 'status' => 'incomplete', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => $text]]],
            ],
            'usage' => [
                'input_tokens' => 1000,
                'input_tokens_details' => ['cached_tokens' => 200],
                'output_tokens' => 4000,
                'output_tokens_details' => ['reasoning_tokens' => 3900],
            ],
        ],
        'anthropic' => [
            'id' => 'msg_'.($echo ?: 'cut1'),
            'type' => 'message',
            'role' => 'assistant',
            'model' => 'claude-sonnet-5-5',
            'content' => [['type' => 'text', 'text' => $text]],
            'stop_reason' => 'max_tokens',
            'usage' => ['input_tokens' => 1000, 'output_tokens' => 4000, 'output_tokens_details' => ['thinking_tokens' => 3900]],
        ],
        'gemini' => [
            'responseId' => 'gem_'.($echo ?: 'cut1'),
            'modelVersion' => 'gemini-3.5-flash-lite',
            'candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => $text]]], 'finishReason' => 'MAX_TOKENS']],
            'usageMetadata' => ['promptTokenCount' => 1000, 'candidatesTokenCount' => 100, 'thoughtsTokenCount' => 3900, 'totalTokenCount' => 5000],
        ],
    };
}

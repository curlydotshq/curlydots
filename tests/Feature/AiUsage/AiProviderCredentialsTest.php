<?php

use App\Modules\AiUsage\Data\AiProviderCredentials;
use App\Modules\AiUsage\Enums\AiCredentialSource;
use Symfony\Component\VarDumper\Cloner\VarCloner;
use Symfony\Component\VarDumper\Dumper\CliDumper;

const CANARY_KEY = 'sk-canary-4f1d9c';

it('never exposes the key through serialization, dumps, json or strings', function () {
    $credentials = new AiProviderCredentials('openai', AiCredentialSource::Team, CANARY_KEY, teamId: 7);

    expect(fn () => serialize($credentials))->toThrow(LogicException::class)
        ->and(print_r($credentials, true))->not->toContain(CANARY_KEY)
        ->and(var_export((array) json_decode((string) json_encode($credentials), true), true))->not->toContain(CANARY_KEY)
        ->and((string) $credentials)->not->toContain(CANARY_KEY)
        ->and(var_export($credentials, true))->not->toContain(CANARY_KEY)
        ->and(var_export((array) $credentials, true))->not->toContain(CANARY_KEY)
        ->and(var_export(get_object_vars($credentials), true))->not->toContain(CANARY_KEY)
        ->and(dumpedWithVarDumper($credentials))->toContain('openai')->not->toContain(CANARY_KEY)
        ->and(fn () => clone $credentials)->toThrow(LogicException::class)
        ->and($credentials->apiKey())->toBe(CANARY_KEY)
        ->and($credentials->providerConfig()['api_key'])->toBe(CANARY_KEY);

    ob_start();
    var_dump($credentials);
    dumpReflectedProperties($credentials);
    expect((string) ob_get_clean())->not->toContain(CANARY_KEY);
});

function dumpReflectedProperties(object $object): void
{
    foreach ((new ReflectionObject($object))->getProperties() as $property) {
        if (! $property->isStatic()) {
            var_dump($property->getValue($object));
        }
    }
}

function dumpedWithVarDumper(object $object): string
{
    $output = fopen('php://memory', 'r+');
    (new CliDumper($output))
        ->dump((new VarCloner)->cloneVar($object));
    rewind($output);

    return (string) stream_get_contents($output);
}

it('sends team keys with official provider settings instead of the platform overrides', function () {
    config()->set('prism.providers.openai', [
        'url' => 'https://proxy.platform.example/v1',
        'api_key' => 'sk-platform',
        'organization' => 'org-platform',
        'project' => 'proj-platform',
    ]);

    $team = new AiProviderCredentials('openai', AiCredentialSource::Team, CANARY_KEY, teamId: 7);
    $platform = new AiProviderCredentials('openai', AiCredentialSource::Platform, 'sk-platform');

    expect($team->providerConfig())->toBe([
        'url' => 'https://api.openai.com/v1',
        'organization' => null,
        'project' => null,
        'api_key' => CANARY_KEY,
    ])->and($platform->providerConfig())->toMatchArray([
        'url' => 'https://proxy.platform.example/v1',
        'organization' => 'org-platform',
        'api_key' => 'sk-platform',
    ]);
});

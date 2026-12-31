<?php

use App\Modules\AiCredentials\Support\SecretString;
use Symfony\Component\VarDumper\Cloner\VarCloner;
use Symfony\Component\VarDumper\Dumper\CliDumper;

const SECRET_STRING_CANARY = 'sk-proj-CANARYa1b2c3d4e5f6g7h8i9j0k1l2m3n4o5p6';

test('reveal is the only way to read the secret', function () {
    $secret = new SecretString(SECRET_STRING_CANARY);

    expect($secret->reveal())->toBe(SECRET_STRING_CANARY);
});

test('no dump, cast or encoding of the object shows the secret', function (Closure $render) {
    $secret = new SecretString(SECRET_STRING_CANARY);

    expect($render($secret))->not->toContain('CANARY');
})->with([
    'string cast' => [fn (SecretString $secret) => (string) $secret],
    'string interpolation' => [fn (SecretString $secret) => "Bearer {$secret}"],
    'json_encode' => [fn (SecretString $secret) => json_encode(['key' => $secret])],
    'var_dump' => [function (SecretString $secret) {
        ob_start();
        var_dump($secret);

        return ob_get_clean();
    }],
    'print_r' => [fn (SecretString $secret) => print_r($secret, true)],
    'var_export' => [fn (SecretString $secret) => var_export($secret, true)],
    'array cast' => [fn (SecretString $secret) => print_r((array) $secret, true)],
    'get_object_vars' => [fn (SecretString $secret) => print_r(get_object_vars($secret), true)],
    'dump() and dd()' => [fn (SecretString $secret) => (new CliDumper)->dump((new VarCloner)->cloneVar($secret), true)],
    'dump() of an array holding it' => [fn (SecretString $secret) => (new CliDumper)->dump((new VarCloner)->cloneVar(['credentials' => $secret]), true)],
]);

test('it cannot be serialized, so it cannot enter a queue payload or a cache', function () {
    expect(fn () => serialize(new SecretString(SECRET_STRING_CANARY)))->toThrow(LogicException::class);
    expect(fn () => serialize(['nested' => new SecretString(SECRET_STRING_CANARY)]))->toThrow(LogicException::class);
});

test('it cannot be cloned', function () {
    $secret = new SecretString(SECRET_STRING_CANARY);

    expect(fn () => clone $secret)->toThrow(LogicException::class);
});

test('the constructor argument does not appear in a stack trace', function () {
    $trace = '';

    try {
        (function (SecretString $secret) {
            throw new RuntimeException('boom');
        })(new SecretString(SECRET_STRING_CANARY));
    } catch (RuntimeException $exception) {
        $trace = $exception->getTraceAsString().print_r($exception->getTrace(), true);
    }

    expect($trace)->not->toContain('CANARY');
});

test('the hint is the last four characters, and empty for values too short to hint at safely', function () {
    expect((new SecretString(SECRET_STRING_CANARY))->hint())->toBe('o5p6');
    expect((new SecretString('short-secret'))->hint())->toBe('');
});

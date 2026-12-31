<?php

test('api preflight allows the configured frontend origin', function () {
    config()->set('cors.allowed_origins', ['https://app.curlydots.com']);

    $response = $this->withHeaders([
        'Origin' => 'https://app.curlydots.com',
        'Access-Control-Request-Method' => 'GET',
    ])->options('/api/user');

    $response->assertNoContent();
    expect($response->headers->get('Access-Control-Allow-Origin'))->toBe('https://app.curlydots.com');
    expect($response->headers->get('Access-Control-Allow-Credentials'))->toBe('true');
});

test('api preflight does not allow unknown origins', function () {
    config()->set('cors.allowed_origins', ['https://app.curlydots.com']);
    $origin = 'https://evil.example.com';

    $response = $this->withHeaders([
        'Origin' => $origin,
        'Access-Control-Request-Method' => 'GET',
    ])->options('/api/user');

    $response->assertNoContent();
    expect($response->headers->get('Access-Control-Allow-Origin'))->not->toBe($origin);
});

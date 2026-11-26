<?php

use Illuminate\Support\Facades\Http;

pest()->group('infra');

function appBaseUrl(): string
{
    return 'http://127.0.0.1:'.(getenv('PORT') ?: '8080');
}

function tunnelBaseUrl(): string
{
    return 'http://127.0.0.1:8081';
}

test('webhook route is served by the webhook pool', function () {
    $response = Http::timeout(5)
        ->withBody('{}', 'application/json')
        ->post(appBaseUrl().'/webhooks/pixelforge/dev');

    expect($response->header('X-Pool'))->toBe('webhook');
});

test('webhook body over 256kb is rejected by nginx', function () {
    $response = Http::timeout(5)
        ->withBody(str_repeat('a', 262145), 'application/json')
        ->post(appBaseUrl().'/webhooks/pixelforge/dev');

    expect($response->status())->toBe(413);
});

test('tunnel server block refuses non webhook paths', function () {
    $root = Http::timeout(5)->get(tunnelBaseUrl().'/');
    $webhook = Http::timeout(5)
        ->withBody('{}', 'application/json')
        ->post(tunnelBaseUrl().'/webhooks/pixelforge/dev');

    expect($root->status())->toBe(404)
        ->and($root->header('X-Pool'))->toBe('')
        ->and($webhook->header('X-Pool'))->toBe('webhook');
});

test('webhook path through index.php path info is not served by the web pool', function () {
    $response = Http::timeout(5)
        ->withBody('{}', 'application/json')
        ->post(appBaseUrl().'/index.php/webhooks/pixelforge/prod');

    expect($response->status())->toBe(404)
        ->and($response->header('X-Pool'))->toBe('');
});

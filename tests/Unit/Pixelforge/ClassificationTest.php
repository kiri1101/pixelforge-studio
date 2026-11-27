<?php

use App\Generations\Generation;
use App\Pixelforge\FakeTransport;
use App\Pixelforge\PixelforgeClient;
use App\Pixelforge\ResponseKind;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

uses(TestCase::class, DatabaseMigrations::class);

covers(PixelforgeClient::class);

beforeEach(function () {
    Redis::connection('pixelforge')->flushdb();
    config(['pixelforge.labels.dev.key' => 'pf_test_fake_key']);
    $this->generation = Generation::factory()->create(['api_key_label' => 'dev']);
});

test('synthetic_fixtures_map_to_their_kind', function (string $fixture, int $status, ResponseKind $kind, ?int $retryAfter) {
    config(['pixelforge.fake' => true]);
    app(FakeTransport::class)->script($fixture);

    $response = app(PixelforgeClient::class)->create($this->generation);

    expect($response->kind)->toBe($kind);
    expect($response->httpStatus)->toBe($status);
    expect($response->retryAfter)->toBe($retryAfter);
    expect($response->rateLimitLimit)->toBe(60);
    expect($response->rateLimitRemaining)->toBe(42);
    expect($response->replayed)->toBeFalse();
})->with([
    'unauthorized' => ['create_401', 401, ResponseKind::Unauthorized, null],
    'idempotency key reused' => ['create_409', 409, ResponseKind::SuspectedBug, null],
    'validation failed' => ['create_422', 422, ResponseKind::SuspectedBug, null],
    'daily limit' => ['create_429_daily', 429, ResponseKind::DailyLimit, 3600],
]);

test('connection_failures_and_timeouts_are_uncertain', function (string $message) {
    config(['pixelforge.fake' => false]);
    Http::fake(fn () => throw new ConnectException($message, new Request('POST', 'https://pixelforge.example.test/v1/generations')));

    $response = app(PixelforgeClient::class)->create($this->generation);

    expect($response->kind)->toBe(ResponseKind::Uncertain);
    expect($response->httpStatus)->toBe(0);
    expect($response->body)->toBeNull();
    expect($response->retryAfter)->toBeNull();
    expect($response->replayed)->toBeFalse();
})->with([
    'connection refused' => 'cURL error 7: Failed to connect to pixelforge.example.test port 443',
    'timeout' => 'cURL error 28: Operation timed out after 10001 milliseconds',
]);

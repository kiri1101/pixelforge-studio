<?php

use App\Generations\FailureCode;
use App\Generations\Generation;
use App\Generations\Status;
use App\Generations\Transition;
use App\Generations\TransitionRequest;
use App\Generations\TransitionService;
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

covers(PixelforgeClient::class, TransitionService::class);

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

function errorFixture(string $name): array
{
    $fixture = json_decode((string) file_get_contents(base_path("tests/Fixtures/pixelforge/{$name}.json")), true, 512, JSON_THROW_ON_ERROR);
    $headers = [];
    foreach ($fixture['headers'] as $header => $value) {
        $headers[$header] = is_array($value) ? $value[0] : $value;
    }

    return [$fixture['status'], $headers, $fixture['body']];
}

test('error_type_and_param_never_change_the_classification', function (string $fixture, ResponseKind $kind) {
    config(['pixelforge.fake' => false, 'pixelforge.base_url' => 'https://pixelforge.example.test']);
    [$status, $headers, $body] = errorFixture($fixture);
    $stripped = $body;
    unset($stripped['error']['type'], $stripped['error']['param'], $stripped['error']['errors']);
    $client = app(PixelforgeClient::class);

    Http::fake(['*' => Http::sequence()->push(json_encode($body), $status, $headers)->push(json_encode($stripped), $status, $headers)]);
    $real = $client->create($this->generation);

    Redis::connection('pixelforge')->flushdb();
    $bare = $client->create($this->generation);

    expect($real->kind)->toBe($kind);
    expect($bare->kind)->toBe($kind);
})->with([
    'unauthorized' => ['create_401', ResponseKind::Unauthorized],
    'idempotency key reused' => ['create_409', ResponseKind::SuspectedBug],
    'validation failed' => ['create_422', ResponseKind::SuspectedBug],
    'daily limit' => ['create_429_daily', ResponseKind::DailyLimit],
    'content policy' => ['create_400_policy', ResponseKind::PolicyRefusal],
    'overloaded' => ['create_503', ResponseKind::TemporaryRefusal],
    'concurrency limit' => ['create_429_concurrency', ResponseKind::TemporaryRefusal],
]);

test('provider_error_code_and_message_are_read_from_the_real_shape', function (string $fixture, string $code, string $message) {
    [, , $body] = errorFixture($fixture);
    $row = Generation::factory()->create(['status' => Status::Processing]);

    app(TransitionService::class)->apply($row->id, new TransitionRequest(Status::Failed, Transition::T11, ['id' => 'gen_err', 'status' => 'failed', 'error' => $body['error']], FailureCode::ProviderInternal, [], 'system'));

    $fresh = Generation::query()->findOrFail($row->id);
    expect($fresh->provider_error_code)->toBe($code);
    expect($fresh->provider_error_message)->toBe($message);
})->with([
    'unauthorized' => ['create_401', 'invalid_api_key', 'Synthetic: the API key is not valid.'],
    'idempotency key reused' => ['create_409', 'idempotency_key_reused', 'Synthetic: this Idempotency-Key was used with different parameters.'],
    'validation failed' => ['create_422', 'validation_failed', 'Synthetic: the size is invalid.'],
    'daily limit' => ['create_429_daily', 'daily_limit_exceeded', 'Synthetic: the daily limit has been reached.'],
    'content policy' => ['create_400_policy', 'content_policy_violation', 'Your prompt was rejected by our content policy. You were not charged.'],
    'overloaded' => ['create_503', 'overloaded', 'Pixelforge is temporarily overloaded. Nothing was created; please retry shortly.'],
    'concurrency limit' => ['create_429_concurrency', 'concurrency_limit_exceeded', 'You already have 3 generations queued or processing. Wait for one to finish, then retry.'],
]);

test('recorded_fixtures_map_to_their_kind', function (string $fixture, string $call, int $status, ResponseKind $kind, ?int $retryAfter, ?int $limit, ?int $remaining, bool $replayed) {
    config(['pixelforge.fake' => true]);
    app(FakeTransport::class)->script($fixture);
    $client = app(PixelforgeClient::class);

    $response = match ($call) {
        'create' => $client->create($this->generation),
        'get' => $client->get('dev', errorFixture($fixture)[2]['id']),
        'list' => $client->list('dev'),
        'usage' => $client->usage('dev', '2026-11-29', '2026-11-29'),
        'pricing' => $client->pricing(),
    };

    expect($response->kind)->toBe($kind);
    expect($response->httpStatus)->toBe($status);
    expect($response->retryAfter)->toBe($retryAfter);
    expect($response->rateLimitLimit)->toBe($limit);
    expect($response->rateLimitRemaining)->toBe($remaining);
    expect($response->replayed)->toBe($replayed);
})->with([
    'accepted' => ['create_202', 'create', 202, ResponseKind::Accepted, null, 60, 59, false],
    'accepted replayed' => ['create_202_replayed', 'create', 202, ResponseKind::Accepted, null, 60, 58, true],
    'content policy' => ['create_400_policy', 'create', 400, ResponseKind::PolicyRefusal, null, 60, 55, false],
    'concurrency limit' => ['create_429_concurrency', 'create', 429, ResponseKind::TemporaryRefusal, 5, 60, 45, false],
    'overloaded' => ['create_503', 'create', 503, ResponseKind::TemporaryRefusal, 2, 60, 54, false],
    'get succeeded' => ['get_succeeded', 'get', 200, ResponseKind::Found, null, 60, 51, false],
    'list page' => ['list_page', 'list', 200, ResponseKind::Found, null, 60, 44, false],
    'usage' => ['usage', 'usage', 200, ResponseKind::Found, null, 60, 43, false],
    'pricing' => ['pricing', 'pricing', 200, ResponseKind::Found, null, null, null, false],
]);

test('a_missing_fixture_is_an_error_not_a_default', function () {
    config(['pixelforge.fake' => true]);
    app(FakeTransport::class)->script('no_such_fixture');

    expect(fn () => app(PixelforgeClient::class)->create($this->generation))
        ->toThrow(RuntimeException::class, 'Pixelforge fixture [no_such_fixture] does not exist.');
});

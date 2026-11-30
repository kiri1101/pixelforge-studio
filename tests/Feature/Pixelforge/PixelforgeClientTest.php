<?php

use App\Generations\Generation;
use App\Pixelforge\BudgetRefused;
use App\Pixelforge\PixelforgeClient;
use App\Pixelforge\ProviderResponse;
use App\Pixelforge\RequestBudget;
use App\Pixelforge\ResponseKind;
use Carbon\CarbonImmutable;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;

uses(DatabaseMigrations::class);

covers(PixelforgeClient::class);

function sorted(string $json): array
{
    $sort = function (mixed $value) use (&$sort) {
        if (! is_array($value)) {
            return $value;
        }
        $value = array_map($sort, $value);
        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    };

    return $sort(json_decode($json, true));
}

beforeEach(function () {
    Redis::connection('pixelforge')->flushdb();
    config([
        'pixelforge.fake' => false,
        'pixelforge.base_url' => 'https://pixelforge.example.test',
        'pixelforge.labels.dev.key' => 'pf_test_fake_key',
    ]);
    $this->generation = Generation::factory()->create([
        'api_key_label' => 'dev',
        'prompt' => 'A lighthouse at dawn',
        'size' => '1536x1024',
        'quality' => 'high',
        'reference_images' => ['https://img.example.test/a.png'],
    ]);
    $this->accepted = fn (array $headers = []) => Http::response('{"id":"gen_fake1","status":"queued","rates":{"output_tokens":40.00}}', 202, ['X-RateLimit-Limit' => '60', 'X-RateLimit-Remaining' => '41', ...$headers]);
});

test('create_sends_the_contract_request', function () {
    Http::fake(['*' => ($this->accepted)()]);

    $response = app(PixelforgeClient::class)->create($this->generation);

    Http::assertSent(function (Request $request) {
        expect($request->url())->toBe('https://pixelforge.example.test/v1/generations');
        expect($request->method())->toBe('POST');
        expect($request->header('Authorization'))->toBe(['Bearer pf_test_fake_key']);
        expect($request->header('Idempotency-Key'))->toBe([$this->generation->id]);
        expect($request->data())->toBe([
            'prompt' => 'A lighthouse at dawn',
            'size' => '1536x1024',
            'quality' => 'high',
            'reference_images' => ['https://img.example.test/a.png'],
            'metadata' => ['local_id' => $this->generation->id],
        ]);

        return true;
    });
    expect($response->kind)->toBe(ResponseKind::Accepted);
    expect($response->body)->toBe(['id' => 'gen_fake1', 'status' => 'queued', 'rates' => ['output_tokens' => '40.00']]);
    expect($response->replayed)->toBeFalse();
    expect($response->rateLimitRemaining)->toBe(41);
});

test('create_omits_empty_reference_images', function () {
    $this->generation->update(['reference_images' => []]);
    Http::fake(['*' => ($this->accepted)()]);

    app(PixelforgeClient::class)->create($this->generation);

    Http::assertSent(fn (Request $request) => ! array_key_exists('reference_images', $request->data()));
});

test('idempotent_replay_is_flagged', function () {
    Http::fake(['*' => ($this->accepted)(['Idempotent-Replayed' => 'True'])]);

    $response = app(PixelforgeClient::class)->create($this->generation);

    expect($response->kind)->toBe(ResponseKind::Accepted);
    expect($response->replayed)->toBeTrue();
});

test('retry_after_and_status_classes', function (int $status, array $headers, string $body, ResponseKind $kind, ?int $retryAfter) {
    Http::fake(['*' => Http::response($body, $status, $headers)]);

    $response = app(PixelforgeClient::class)->create($this->generation);

    expect($response->kind)->toBe($kind);
    expect($response->retryAfter)->toBe($retryAfter);
})->with([
    '503 overloaded' => [503, ['Retry-After' => '7'], '{"error":{"type":"api_error","code":"overloaded","message":"Pixelforge is temporarily overloaded."}}', ResponseKind::TemporaryRefusal, 7],
    '429 rate' => [429, ['Retry-After' => '12'], '{"error":{"type":"rate_limit_error","code":"rate_limit_exceeded","message":"Too many requests."}}', ResponseKind::TemporaryRefusal, 12],
    '429 concurrency' => [429, ['Retry-After' => '5'], '{"error":{"type":"rate_limit_error","code":"concurrency_limit_exceeded","message":"Too many generations in flight."}}', ResponseKind::TemporaryRefusal, 5],
    '400 policy' => [400, [], '{"error":{"type":"invalid_request_error","code":"content_policy_violation","message":"Rejected by content policy."}}', ResponseKind::PolicyRefusal, null],
    '500 other' => [500, [], '{"error":{"type":"api_error","code":"internal_error","message":"Something went wrong."}}', ResponseKind::Uncertain, null],
    '502 other' => [502, [], 'Bad Gateway', ResponseKind::Uncertain, null],
    '503 with an http-date retry' => [503, ['Retry-After' => 'Wed, 21 Oct 2026 07:28:00 GMT'], '{}', ResponseKind::TemporaryRefusal, null],
    'zero retry' => [503, ['Retry-After' => '0'], '{}', ResponseKind::TemporaryRefusal, 0],
    'minus one retry' => [503, ['Retry-After' => '-1'], '{}', ResponseKind::TemporaryRefusal, null],
    'negative retry' => [503, ['Retry-After' => '-5'], '{}', ResponseKind::TemporaryRefusal, null],
    '404 on create' => [404, [], '{}', ResponseKind::Uncertain, null],
    'unexpected 200 on create' => [200, [], '{}', ResponseKind::Uncertain, null],
]);

test('reads_use_the_label_key_and_reconcile_purpose', function () {
    Http::fake(['*' => Http::response('{"id":"gen_fake1"}', 200)]);
    $budget = new RequestBudget;
    $budget->record('dev', new ProviderResponse(ResponseKind::Found, 200, null, null, 60, 4, false));
    $client = app(PixelforgeClient::class);

    $get = $client->get('dev', 'gen_fake1');
    $list = $client->list('dev', 25, 'cur_fake');
    $usage = $client->usage('dev', '2026-11-01', '2026-11-27');

    expect([$get->kind, $list->kind, $usage->kind])->toBe([ResponseKind::Found, ResponseKind::Found, ResponseKind::Found]);
    $urls = [];
    Http::assertSent(function (Request $request) use (&$urls) {
        expect($request->method())->toBe('GET');
        expect($request->header('Authorization'))->toBe(['Bearer pf_test_fake_key']);
        $urls[] = $request->url();

        return true;
    });
    expect($urls)->toBe([
        'https://pixelforge.example.test/v1/generations/gen_fake1',
        'https://pixelforge.example.test/v1/generations?limit=25&cursor=cur_fake',
        'https://pixelforge.example.test/v1/usage?start=2026-11-01&end=2026-11-27',
    ]);
});

test('list_without_a_cursor_sends_only_the_limit', function () {
    Http::fake(['*' => Http::response('{"data":[]}', 200)]);

    app(PixelforgeClient::class)->list('dev');

    Http::assertSent(fn (Request $request) => $request->url() === 'https://pixelforge.example.test/v1/generations?limit=100');
});

test('get_404_is_not_found', function () {
    Http::fake(['*' => Http::response('{"error":{"type":"invalid_request_error","code":"not_found","message":"No such generation."}}', 404)]);

    expect(app(PixelforgeClient::class)->get('dev', 'gen_missing')->kind)->toBe(ResponseKind::NotFound);
});

test('evidence_is_redacted_and_written_outside_the_http_call', function () {
    Http::fake(function (Request $request) {
        expect(DB::transactionLevel())->toBe(0);
        expect(DB::table('audit_events')->where('type', 'provider.request')->count())->toBe(1);
        expect(DB::table('audit_events')->where('type', 'provider.response')->count())->toBe(0);

        return Http::response('{"id":"gen_fake1","image_url":"https://img.example.test/p.png?sig=SECRETSIG","note":"whsec_fakefake"}', 202, ['X-RateLimit-Remaining' => '40', 'Set-Cookie' => 'a=b']);
    });

    app(PixelforgeClient::class)->create($this->generation);

    $rows = DB::table('audit_events')->orderBy('id')->get();
    expect($rows->pluck('type')->all())->toBe(['provider.request', 'provider.response']);
    expect($rows->pluck('generation_id')->unique()->all())->toBe([$this->generation->id]);
    $dump = $rows->pluck('payload')->implode('');
    expect($dump)->not->toContain('pf_test_fake_key');
    expect($dump)->not->toContain('Bearer');
    expect($dump)->not->toContain('SECRETSIG');
    expect($dump)->not->toContain('whsec_fakefake');
    expect($dump)->not->toContain('a=b');
    expect(sorted($rows[0]->payload))->toBe([
        'body' => [
            'metadata' => ['local_id' => $this->generation->id],
            'prompt' => 'A lighthouse at dawn',
            'quality' => 'high',
            'reference_images' => ['https://img.example.test/a.png'],
            'size' => '1536x1024',
        ],
        'label' => 'dev',
        'method' => 'POST',
        'path' => '/v1/generations',
        'purpose' => 'submit',
        'query' => [],
    ]);
    expect(sorted($rows[1]->payload))->toBe([
        'body' => ['id' => 'gen_fake1', 'image_url' => 'https://img.example.test/p.png', 'note' => '[redacted]'],
        'headers' => ['ratelimit_remaining' => 40, 'replayed' => false],
        'kind' => 'accepted',
        'label' => 'dev',
        'status' => 202,
    ]);
});

test('transport_failure_still_leaves_request_and_response_evidence', function () {
    Http::fake(fn () => throw new ConnectException('cURL error 28: timed out', new GuzzleHttp\Psr7\Request('POST', 'https://pixelforge.example.test/v1/generations')));

    app(PixelforgeClient::class)->create($this->generation);

    $rows = DB::table('audit_events')->orderBy('id')->get();
    expect($rows->pluck('type')->all())->toBe(['provider.request', 'provider.response']);
    expect(sorted($rows[1]->payload))->toBe(['body' => null, 'headers' => ['replayed' => false], 'kind' => 'uncertain', 'label' => 'dev', 'status' => 0]);
});

test('the_response_headers_feed_the_budget', function () {
    Http::fake(['*' => Http::response('{"id":"gen_fake1"}', 202, ['X-RateLimit-Limit' => '30', 'X-RateLimit-Remaining' => '5'])]);
    $budget = new RequestBudget;

    app(PixelforgeClient::class)->create($this->generation);

    expect($budget->acquire('dev', 'submit'))->toBeFalse();
    expect($budget->acquire('dev', 'reconcile'))->toBeTrue();
});

test('create_is_refused_without_a_call_when_the_budget_is_spent', function () {
    CarbonImmutable::setTestNow('2026-11-27T12:00:00Z');
    Http::fake(['*' => ($this->accepted)()]);
    $budget = new RequestBudget;
    $budget->record('dev', new ProviderResponse(ResponseKind::Found, 200, null, null, 60, 5, false));

    try {
        app(PixelforgeClient::class)->create($this->generation);
        $this->fail('Expected BudgetRefused.');
    } catch (BudgetRefused $e) {
        expect($e->label)->toBe('dev');
        expect($e->purpose)->toBe('submit');
        expect($e->retryAfterSeconds)->toBe(60);
    }

    Http::assertNothingSent();
    expect(DB::table('audit_events')->count())->toBe(0);
});

test('pricing_needs_no_key_budget_or_evidence', function () {
    Http::fake(['*' => Http::response('{"characters_per_text_token":4,"text_token_variance":0.15}', 200)]);

    $response = app(PixelforgeClient::class)->pricing();

    Http::assertSent(function (Request $request) {
        expect($request->url())->toBe('https://pixelforge.example.test/v1/pricing');
        expect($request->hasHeader('Authorization'))->toBeFalse();

        return true;
    });
    expect($response->kind)->toBe(ResponseKind::Found);
    expect($response->body)->toBe(['characters_per_text_token' => 4, 'text_token_variance' => '0.15']);
    expect(Redis::connection('pixelforge')->dbsize())->toBe(0);
    expect(DB::table('audit_events')->count())->toBe(0);
});

test('list_evidence_records_the_query', function () {
    Http::fake(['*' => Http::response('{"data":[]}', 200)]);

    app(PixelforgeClient::class)->list('dev', 25, 'cur_fake');

    $request = sorted(DB::table('audit_events')->where('type', 'provider.request')->value('payload'));
    expect($request['query'])->toBe(['cursor' => 'cur_fake', 'limit' => 25]);
    expect($request['purpose'])->toBe('reconcile');
    expect($request['body'])->toBeNull();
});

test('a_missing_or_empty_key_is_refused_before_any_call', function (?string $key) {
    config(['pixelforge.labels.dev.key' => $key]);
    Http::fake(['*' => ($this->accepted)()]);

    expect(fn () => app(PixelforgeClient::class)->create($this->generation))->toThrow(RuntimeException::class);
    Http::assertNothingSent();
})->with(['null' => [null], 'empty' => ['']]);

test('a_trailing_slash_on_the_base_url_is_ignored', function () {
    config(['pixelforge.base_url' => 'https://pixelforge.example.test/']);
    Http::fake(['*' => Http::response('{}', 200)]);

    app(PixelforgeClient::class)->pricing();

    Http::assertSent(fn (Request $request) => $request->url() === 'https://pixelforge.example.test/v1/pricing');
});

test('response_evidence_records_every_budget_header', function () {
    Http::fake(['*' => Http::response('{}', 503, ['Retry-After' => '7', 'X-RateLimit-Limit' => '30', 'X-RateLimit-Remaining' => '4'])]);

    app(PixelforgeClient::class)->create($this->generation);

    $response = sorted(DB::table('audit_events')->where('type', 'provider.response')->value('payload'));
    expect($response['headers'])->toBe(['ratelimit_limit' => 30, 'ratelimit_remaining' => 4, 'replayed' => false, 'retry_after' => 7]);
    expect($response['kind'])->toBe('temporary_refusal');
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

function recordedReply(string $name): PromiseInterface
{
    $fixture = json_decode((string) file_get_contents(base_path("tests/Fixtures/pixelforge/{$name}.json")), true, 512, JSON_THROW_ON_ERROR);

    return Http::response($fixture['raw_body'], $fixture['status'], $fixture['headers']);
}

test('retry_after_from_a_refusal_blocks_the_label_budget', function (string $fixture, int $retryAfter) {
    CarbonImmutable::setTestNow('2026-11-27T12:00:00Z');
    Http::fake(['*' => recordedReply($fixture)]);

    app(PixelforgeClient::class)->create($this->generation);

    expect((new RequestBudget)->secondsUntilAvailable('dev'))->toBeGreaterThanOrEqual($retryAfter);
})->with([
    'overloaded' => ['create_503', 2],
    'concurrency limit' => ['create_429_concurrency', 5],
]);

test('create_uses_a_ten_second_timeout', function () {
    $timeout = null;
    Http::fake(function ($request, array $options) use (&$timeout) {
        $timeout = $options['timeout'] ?? null;

        return Http::response('{"id":"gen_fake1","status":"queued"}', 202);
    });

    app(PixelforgeClient::class)->create($this->generation);

    expect($timeout)->toBe(10);
});

test('header_limit_reaches_the_budget', function () {
    CarbonImmutable::setTestNow('2026-11-27T12:00:00Z');
    Http::fake(['*' => Http::response('{"id":"gen_fake1","status":"queued"}', 202, ['X-RateLimit-Limit' => '30'])]);
    $budget = new RequestBudget;

    app(PixelforgeClient::class)->create($this->generation);

    $granted = 0;
    while ($granted < 100 && $budget->acquire('dev', 'reconcile')) {
        $granted++;
    }
    expect($granted)->toBe(29);
});

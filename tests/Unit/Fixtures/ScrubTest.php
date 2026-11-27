<?php

require_once dirname(__DIR__, 3).'/scripts/scrub.php';

use Scripts\Scrubber;
use Tests\Support\RawRecording;

covers(Scrubber::class);

test('scrub replaces ids and signed urls', function () {
    $recording = [
        'status' => 202,
        'headers' => [
            'Location' => 'https://api.example.test/v1/generations/gen_abc?sig=FAKESIG',
            'Pixelforge-Event-Id' => 'evt_xyz',
        ],
        'body' => [
            'id' => 'gen_abc',
            'other' => 'gen_def',
            'again' => 'seen gen_abc and evt_xyz and gen_def',
            'events' => ['evt_xyz', 'evt_uvw'],
            'image_url' => 'https://cdn.example.test/out/img.png?sig=FAKESIG&exp=1#frag',
            'plain_http' => 'fetch http://cdn.example.test/a.png?x=1 now',
            'no_query' => 'https://cdn.example.test/b.png',
            'fragment_only' => 'https://cdn.example.test/c.png#top',
            'nested' => ['deep' => ['gen_ghi']],
            'size' => 1024,
            'flag' => true,
            'nothing' => null,
        ],
    ];

    expect(Scrubber::scrub($recording))->toBe([
        'status' => 202,
        'headers' => [
            'Location' => 'https://api.example.test/v1/generations/gen_FIXTURE_1',
            'Pixelforge-Event-Id' => 'evt_FIXTURE_1',
        ],
        'body' => [
            'id' => 'gen_FIXTURE_1',
            'other' => 'gen_FIXTURE_2',
            'again' => 'seen gen_FIXTURE_1 and evt_FIXTURE_1 and gen_FIXTURE_2',
            'events' => ['evt_FIXTURE_1', 'evt_FIXTURE_2'],
            'image_url' => 'https://cdn.example.test/out/img.png',
            'plain_http' => 'fetch http://cdn.example.test/a.png now',
            'no_query' => 'https://cdn.example.test/b.png',
            'fragment_only' => 'https://cdn.example.test/c.png',
            'nested' => ['deep' => ['gen_FIXTURE_3']],
            'size' => 1024,
            'flag' => true,
            'nothing' => null,
        ],
    ]);
});

test('scrub fails if real pattern remains', function () {
    $recording = ['status' => 200, 'headers' => [], 'body' => ['gen_realid12345' => 'x']];

    expect(fn () => Scrubber::scrub($recording))
        ->toThrow(RuntimeException::class, 'Scrubbed recording still contains an id');
});

test('scrub failure does not echo the leaked value', function () {
    $recording = ['status' => 200, 'headers' => [], 'body' => ['evt_realid12345' => 'x']];

    try {
        Scrubber::scrub($recording);
        $message = '';
    } catch (RuntimeException $e) {
        $message = $e->getMessage();
    }

    expect($message)->not->toBe('')->not->toContain('realid12345');
});

test('scrub refuses strings it cannot process', function () {
    $recording = ['status' => 200, 'headers' => [], 'body' => ['broken' => "gen_abc \xB1"]];

    expect(fn () => Scrubber::scrub($recording))
        ->toThrow(RuntimeException::class, 'Scrubber could not process a string value.');
});

test('scrub keeps empty objects as objects', function () {
    $recording = ['body' => json_decode('{"id":"gen_abc","metadata":{},"list":[]}')];

    expect(json_encode(Scrubber::scrub($recording)))
        ->toBe('{"body":{"id":"gen_FIXTURE_1","metadata":{},"list":[]}}');
});

test('sign is an hmac of the timestamp and the raw body with the test secret', function () {
    $expected = 't=1764201600,v1='.hash_hmac('sha256', '1764201600.{"type":"ping"}', 'whsec_test_fixture');

    expect(Scrubber::sign('{"type":"ping"}', 1764201600))->toBe($expected)
        ->and($expected)->toMatch('/^t=1764201600,v1=[0-9a-f]{64}$/');
});

test('fixtures from one pass share placeholders across files', function () {
    $fixtures = Scrubber::fixtures([
        'get_succeeded' => RawRecording::response(200, '{"id":"gen_realGenB0002","status":"succeeded"}'),
        'create_202' => RawRecording::response(202, '{"id":"gen_realGenA0001","status":"queued"}'),
        'webhook_succeeded' => RawRecording::webhook('{"id":"evt_realEvent0001","type":"generation.succeeded","data":{"object":{"id":"gen_realGenB0002"}}}'),
    ]);

    expect($fixtures['create_202']['body'])->toEqual((object) ['id' => 'gen_FIXTURE_1', 'status' => 'queued'])
        ->and($fixtures['get_succeeded']['body'])->toEqual((object) ['id' => 'gen_FIXTURE_2', 'status' => 'succeeded'])
        ->and($fixtures['webhook_succeeded']['raw_body'])
        ->toBe('{"id":"evt_FIXTURE_1","type":"generation.succeeded","data":{"object":{"id":"gen_FIXTURE_2"}}}')
        ->and($fixtures['webhook_succeeded']['headers']['Pixelforge-Event-Id'])->toBe('evt_FIXTURE_1');
});

test('webhook fixtures are re-signed over the exact scrubbed raw body', function () {
    $fixture = Scrubber::fixtures([
        'webhook_succeeded' => RawRecording::webhook('{"id":"evt_realEvent0001","data":{"object":{"id":"gen_realGenB0002","image_url":"https://cdn.example.test/i.png?expires=1&signature=abc","metadata":{},"rate":1.0}}}'),
    ])['webhook_succeeded'];

    $rawBody = '{"id":"evt_FIXTURE_1","data":{"object":{"id":"gen_FIXTURE_1","image_url":"https://cdn.example.test/i.png","metadata":{},"rate":1.0}}}';

    expect($fixture)->toEqual([
        'status' => 200,
        'headers' => [
            'Content-Type' => 'application/json',
            'User-Agent' => 'Pixelforge-Webhooks/1.0',
            'Pixelforge-Event-Id' => 'evt_FIXTURE_1',
            'Pixelforge-Event-Type' => 'generation.succeeded',
            'Pixelforge-Delivery-Attempt' => '1',
            'Pixelforge-Signature' => 't=1764201600,v1='.hash_hmac('sha256', '1764201600.'.$rawBody, 'whsec_test_fixture'),
        ],
        'body' => json_decode($rawBody),
        'raw_body' => $rawBody,
    ])->and($fixture['raw_body'])->toBe($rawBody);
});

test('webhook signature header is found whatever its case', function () {
    $raw = RawRecording::webhook('{"type":"ping"}');
    unset($raw['headers']['Pixelforge-Signature']);
    $raw['headers']['pixelforge-signature'] = 't=42,v1=00';

    $fixture = Scrubber::fixtures(['webhook_ping' => $raw])['webhook_ping'];

    expect($fixture['headers']['pixelforge-signature'])
        ->toBe('t=42,v1='.hash_hmac('sha256', '42.{"type":"ping"}', 'whsec_test_fixture'))
        ->and($fixture['headers'])->not->toHaveKey('Pixelforge-Signature');
});

test('webhook without a signature timestamp is refused', function (string $header) {
    $raw = RawRecording::webhook('{"type":"ping"}', ['Pixelforge-Signature' => $header]);

    expect(fn () => Scrubber::fixtures(['webhook_ping' => $raw]))
        ->toThrow(RuntimeException::class, 'webhook_ping has no Pixelforge-Signature timestamp.');
})->with(['v1=00', 't=,v1=00', 'x=1,t=abc', 'xt=5,v1=00']);

test('webhook timestamp may follow other signature parts', function () {
    $raw = RawRecording::webhook('{"type":"ping"}', ['Pixelforge-Signature' => 'v1=00,t=77']);

    expect(Scrubber::fixtures(['webhook_ping' => $raw])['webhook_ping']['headers']['Pixelforge-Signature'])
        ->toBe('t=77,v1='.hash_hmac('sha256', '77.{"type":"ping"}', 'whsec_test_fixture'));
});

test('webhook without any signature header is refused', function () {
    $raw = RawRecording::webhook('{"type":"ping"}');
    unset($raw['headers']['Pixelforge-Signature']);

    expect(fn () => Scrubber::fixtures(['webhook_ping' => $raw]))
        ->toThrow(RuntimeException::class, 'webhook_ping has no Pixelforge-Signature timestamp.');
});

test('response fixtures keep status, headers and decoded body, and drop the request', function () {
    $fixture = Scrubber::fixtures([
        'create_202' => RawRecording::response(202, '{"id":"gen_realGenA0001","metadata":{}}', [
            'Content-Type' => ['application/json'],
            'X-RateLimit-Remaining' => ['58'],
            'Vary' => ['Accept', 'Origin'],
            'Set-Cookie' => ['__cf_bm=fake'],
            'Authorization' => ['Bearer pf_fake_live_key_0000'],
            'Content-Length' => ['40'],
            'Content-Encoding' => ['gzip'],
            'Transfer-Encoding' => ['chunked'],
            'cookie' => ['a=b'],
        ]),
    ])['create_202'];

    expect($fixture)->toEqual([
        'status' => 202,
        'headers' => [
            'Content-Type' => 'application/json',
            'X-RateLimit-Remaining' => '58',
            'Vary' => 'Accept, Origin',
        ],
        'body' => (object) ['id' => 'gen_FIXTURE_1', 'metadata' => (object) []],
    ])->and(json_encode($fixture))->not->toContain('pf_fake_live_key')->not->toContain('b3f0c0de');
});

test('a body that is not json is kept as text', function () {
    $fixture = Scrubber::fixtures(['create_503' => RawRecording::response(503, 'upstream busy gen_realGenA0001')])['create_503'];

    expect($fixture['body'])->toBe('upstream busy gen_FIXTURE_1');
});

test('only recorded fixture names are written, but every recording is scrubbed in the same pass', function () {
    $fixtures = Scrubber::fixtures([
        'aaa_extra_fail' => RawRecording::response(202, '{"id":"gen_realGenX0009"}'),
        'unexpected_create_503' => RawRecording::response(202, '{"id":"gen_realGenY0010"}'),
        'create_401' => RawRecording::response(401, '{}'),
        'create_202' => RawRecording::response(202, '{"id":"gen_realGenA0001"}'),
    ]);

    expect(array_keys($fixtures))->toBe(['create_202'])
        ->and($fixtures['create_202']['body']->id)->toBe('gen_FIXTURE_2');
});

test('fixtures still run the leak guard', function () {
    expect(fn () => Scrubber::fixtures(['create_202' => RawRecording::response(202, '{"gen_realid12345":"x"}')]))
        ->toThrow(RuntimeException::class, 'Scrubbed recording still contains an id');
});

test('the recorded fixture names', function () {
    expect(Scrubber::FIXTURES)->toBe([
        'pricing', 'create_202', 'create_202_replayed', 'create_429_concurrency', 'create_429_rate',
        'create_503', 'create_400_policy', 'get_succeeded', 'get_failed', 'list_page', 'usage',
        'webhook_processing', 'webhook_succeeded', 'webhook_failed', 'webhook_ping',
    ]);
});

test('run scrubs a raw directory into fixture files', function () {
    [$raw, $out] = RawRecording::dirs();
    file_put_contents($raw.'/create_202.json', json_encode(RawRecording::response(202, '{"id":"gen_realGenA0001","metadata":{}}', ['Content-Type' => ['application/json']])));
    file_put_contents($raw.'/webhook_ping.json', json_encode(RawRecording::webhook('{"type":"ping"}')));
    file_put_contents($raw.'/webhooks/1764201601-ab.json', json_encode(RawRecording::webhook('{"id":"gen_realid12345"}')));
    file_put_contents($raw.'/notes.txt', 'gen_realid12345');

    ob_start();
    $code = Scrubber::run([$raw, $out]);
    $output = (string) ob_get_clean();

    expect($code)->toBe(0)
        ->and(scandir($out))->toBe(['.', '..', 'create_202.json', 'webhook_ping.json'])
        ->and(file_get_contents($out.'/create_202.json'))->toBe(<<<'JSON'
            {
                "status": 202,
                "headers": {
                    "Content-Type": "application/json"
                },
                "body": {
                    "id": "gen_FIXTURE_1",
                    "metadata": {}
                }
            }

            JSON)
        ->and(json_decode((string) file_get_contents($out.'/webhook_ping.json'), true)['raw_body'])->toBe('{"type":"ping"}')
        ->and($output)->toBe(
            'wrote create_202.json'.PHP_EOL
            .'wrote webhook_ping.json'.PHP_EOL
            .'missing: pricing, create_202_replayed, create_429_concurrency, create_429_rate, create_503, create_400_policy, '
            .'get_succeeded, get_failed, list_page, usage, webhook_processing, webhook_succeeded, webhook_failed.'.PHP_EOL,
        );
});

test('run keeps slashes and unicode unescaped in fixture files', function () {
    [$raw, $out] = RawRecording::dirs();
    file_put_contents($raw.'/pricing.json', json_encode(RawRecording::response(200, '{"u":"https://x.test/a","e":"é"}')));

    ob_start();
    Scrubber::run([$raw, $out]);
    ob_end_clean();

    expect(file_get_contents($out.'/pricing.json'))->toContain('"u": "https://x.test/a"')->toContain('"e": "é"');
});

test('run reports a complete set', function () {
    [$raw, $out] = RawRecording::dirs();
    foreach (Scrubber::FIXTURES as $name) {
        $recording = str_starts_with($name, 'webhook_') ? RawRecording::webhook('{"type":"ping"}') : RawRecording::response(200, '{}');
        file_put_contents("$raw/$name.json", json_encode($recording));
    }

    ob_start();
    $code = Scrubber::run([$raw, $out]);
    $output = (string) ob_get_clean();

    expect($code)->toBe(0)->and($output)->toContain('missing: none.')->and(count(scandir($out)))->toBe(17);
});

test('run refuses bad arguments', function (array $arguments) {
    ob_start();
    $code = Scrubber::run($arguments);
    $output = (string) ob_get_clean();

    expect($code)->toBe(2)->and($output)->toBe('usage: php scripts/scrub.php <raw-dir> <fixture-dir>'.PHP_EOL);
})->with([
    'none' => [[]],
    'one' => [['/tmp']],
    'three' => [['/tmp', '/tmp/x', '/tmp/y']],
    'missing raw dir' => [['/nonexistent-raw-dir-'.'x', '/tmp/out']],
]);

test('run refuses to write fixtures into the raw directory', function () {
    [$raw] = RawRecording::dirs();

    ob_start();
    $code = Scrubber::run([$raw, $raw.'/']);
    $output = (string) ob_get_clean();

    expect($code)->toBe(2)->and($output)->toBe('refusing: the fixture directory is the raw directory'.PHP_EOL);
});

test('run refuses raw files that are not recordings', function () {
    [$raw, $out] = RawRecording::dirs();
    file_put_contents($raw.'/create_202.json', '[1,2');

    expect(fn () => Scrubber::run([$raw, $out]))->toThrow(JsonException::class);
    expect(is_dir($out))->toBeFalse();
});

test('run creates a nested fixture directory', function () {
    [$raw, $out] = RawRecording::dirs();
    file_put_contents($raw.'/usage.json', json_encode(RawRecording::response(200, '{}')));

    ob_start();
    $code = Scrubber::run([$raw, $out.'/tests/Fixtures/pixelforge']);
    ob_end_clean();

    expect($code)->toBe(0)->and(is_file($out.'/tests/Fixtures/pixelforge/usage.json'))->toBeTrue();
});

test('a recording without a body keeps an empty body', function () {
    $raw = RawRecording::response(503, '');
    unset($raw['raw_body']);

    expect(Scrubber::fixtures(['create_503' => $raw])['create_503']['body'])->toBe('');
});

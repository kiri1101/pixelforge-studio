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

    expect($fixtures['create_202']['raw_body'])->toBe('{"id":"gen_FIXTURE_1","status":"queued"}')
        ->and($fixtures['get_succeeded']['raw_body'])->toBe('{"id":"gen_FIXTURE_2","status":"succeeded"}')
        ->and($fixtures['webhook_succeeded']['raw_body'])
        ->toBe('{"id":"evt_FIXTURE_1","type":"generation.succeeded","data":{"object":{"id":"gen_FIXTURE_2"}}}')
        ->and($fixtures['webhook_succeeded']['headers']['Pixelforge-Event-Id'])->toBe('evt_FIXTURE_1');
});

test('raw_body keeps number literals, whitespace and key order byte for byte', function () {
    $raw = "{ \"rate\": 12.50,\n  \"r\":0.000005, \"c\":5.00, \"e\":1e2, \"d\":0.1234567890123456789, \"id\": \"gen_realGenA0001\" }";

    $fixture = Scrubber::fixtures(['get_succeeded' => RawRecording::response(200, $raw)])['get_succeeded'];

    expect($fixture['raw_body'])
        ->toBe("{ \"rate\": 12.50,\n  \"r\":0.000005, \"c\":5.00, \"e\":1e2, \"d\":0.1234567890123456789, \"id\": \"gen_FIXTURE_1\" }")
        ->and($fixture['body'])->toEqual(json_decode($fixture['raw_body']));
});

test('raw_body re-encodes only the string tokens the scrub changes', function () {
    $raw = '{"u":"a\/b","e":"é","q":"say \"hi\"","url":"https:\/\/cdn.example.test\/i.png?sig=x","k":"gen_realGenA0001"}';

    expect(Scrubber::fixtures(['pricing' => RawRecording::response(200, $raw)])['pricing']['raw_body'])
        ->toBe('{"u":"a\/b","e":"é","q":"say \"hi\"","url":"https://cdn.example.test/i.png","k":"gen_FIXTURE_1"}');
});

test('raw_body scrubs ids used as object keys', function () {
    expect(Scrubber::fixtures(['list_page' => RawRecording::response(200, '{"gen_realGenA0001":1}')])['list_page']['raw_body'])
        ->toBe('{"gen_FIXTURE_1":1}');
});

test('webhook fixtures are re-signed over the scrubbed original raw text', function () {
    $fixture = Scrubber::fixtures([
        'webhook_succeeded' => RawRecording::webhook('{"id":"evt_realEvent0001", "data":{"object":{"id":"gen_realGenB0002","image_url":"https://cdn.example.test/i.png?expires=1&signature=abc","metadata":{},"rate":12.50}}}'),
    ])['webhook_succeeded'];

    $rawBody = '{"id":"evt_FIXTURE_1", "data":{"object":{"id":"gen_FIXTURE_1","image_url":"https://cdn.example.test/i.png","metadata":{},"rate":12.50}}}';

    expect($fixture)->toEqual([
        'status' => 200,
        'headers' => [
            'Content-Type' => 'application/json',
            'Pixelforge-Event-Id' => 'evt_FIXTURE_1',
            'Pixelforge-Event-Type' => 'generation.succeeded',
            'Pixelforge-Delivery-Attempt' => '1',
            'Pixelforge-Signature' => 't=1764201600,v1='.hash_hmac('sha256', '1764201600.'.$rawBody, 'whsec_test_fixture'),
        ],
        'body' => json_decode($rawBody),
        'raw_body' => $rawBody,
    ])->and($fixture['raw_body'])->toBe($rawBody);
});

test('webhook headers are an allowlist', function () {
    $raw = RawRecording::webhook('{"type":"ping"}', ['Pixelforge-Account' => 'acct_1', 'pixelforge-event-type' => 'ping']);

    expect(array_keys(Scrubber::fixtures(['webhook_ping' => $raw])['webhook_ping']['headers']))->toBe([
        'Content-Type', 'Pixelforge-Event-Id', 'Pixelforge-Event-Type', 'Pixelforge-Delivery-Attempt', 'Pixelforge-Signature', 'pixelforge-event-type',
    ]);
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

test('response fixtures keep allowlisted headers, decoded body and raw body, and drop the request', function () {
    $fixture = Scrubber::fixtures([
        'create_202' => RawRecording::response(202, '{"id":"gen_realGenA0001","metadata":{}}', [
            'Content-Type' => ['application/json'],
            'X-RateLimit-Limit' => ['60'],
            'x-ratelimit-remaining' => ['58'],
            'Retry-After' => ['5'],
            'Idempotent-Replayed' => ['true'],
            'Vary' => ['Accept', 'Origin'],
            'Date' => ['Fri, 27 Nov 2026 04:57:18 GMT'],
            'Server' => ['cloudflare'],
            'Cf-Ray' => ['8f00000000000000-AMS'],
            'Set-Cookie' => ['__cf_bm=fake'],
            'Authorization' => ['Bearer pf_fake_live_key_0000'],
            'Content-Length' => ['40'],
            'X-Request-Id' => ['req_0000'],
        ]),
    ])['create_202'];

    expect($fixture)->toEqual([
        'status' => 202,
        'headers' => [
            'Content-Type' => 'application/json',
            'X-RateLimit-Limit' => '60',
            'x-ratelimit-remaining' => '58',
            'Retry-After' => '5',
            'Idempotent-Replayed' => 'true',
        ],
        'body' => (object) ['id' => 'gen_FIXTURE_1', 'metadata' => (object) []],
        'raw_body' => '{"id":"gen_FIXTURE_1","metadata":{}}',
    ])->and(json_encode($fixture))->not->toContain('pf_fake_live_key')->not->toContain('b3f0c0de');
});

test('multi-value headers are joined', function () {
    $fixture = Scrubber::fixtures(['usage' => RawRecording::response(200, '{}', ['Content-Type' => ['application/json', 'charset=utf-8']])])['usage'];

    expect($fixture['headers'])->toBe(['Content-Type' => 'application/json, charset=utf-8']);
});

test('a body that is not json is kept as scrubbed text', function () {
    $fixture = Scrubber::fixtures(['create_503' => RawRecording::response(503, 'upstream busy gen_realGenA0001 see https://x.test/s?t=1')])['create_503'];

    expect($fixture['body'])->toBe('upstream busy gen_FIXTURE_1 see https://x.test/s')
        ->and($fixture['raw_body'])->toBe('upstream busy gen_FIXTURE_1 see https://x.test/s');
});

test('only recorded fixture names are written, but every recording is scrubbed in the same pass', function () {
    $fixtures = Scrubber::fixtures([
        'aaa_extra_fail' => RawRecording::response(202, '{"id":"gen_realGenX0009"}'),
        'unexpected_create_503' => RawRecording::response(202, '{"id":"gen_realGenY0010"}'),
        'create_401' => RawRecording::response(401, '{}'),
        'create_202' => RawRecording::response(202, '{"id":"gen_realGenA0001"}'),
    ]);

    expect(array_keys($fixtures))->toBe(['create_202'])
        ->and($fixtures['create_202']['raw_body'])->toBe('{"id":"gen_FIXTURE_2"}');
});

test('the guard refuses a url that keeps a query or fragment, naming only its path', function (string $raw, string $path) {
    expect(fn () => Scrubber::fixtures(['create_202' => RawRecording::response(202, $raw)]))
        ->toThrow(RuntimeException::class, "Scrubbed fixtures still contain a URL query or fragment at $path.");

    try {
        Scrubber::fixtures(['create_202' => RawRecording::response(202, $raw)]);
    } catch (RuntimeException $e) {
        expect($e->getMessage())->not->toContain('LEAKSIG');
    }
})->with([
    'escaped slashes' => ['{"note":"https:\\\\/\\\\/x.test\\\\/a?sig=LEAKSIG"}', 'create_202.body.note'],
    'fragment' => ['{"a":{"b":["https:\\\\/\\\\/x.test#LEAKSIG"]}}', 'create_202.body.a.b.0'],
]);

test('the guard refuses a url query in a header', function () {
    $raw = RawRecording::response(429, '{}', ['Retry-After' => ['see https:\/\/x.test\/?LEAKSIG']]);

    expect(fn () => Scrubber::fixtures(['create_429_rate' => $raw]))
        ->toThrow(RuntimeException::class, 'Scrubbed fixtures still contain a URL query or fragment at create_429_rate.headers.Retry-After.');
});

test('the guard refuses unrecognised identifiers, naming only their path', function (string $value) {
    $raw = RawRecording::response(200, json_encode(['account' => ['key_id' => $value]]));

    expect(fn () => Scrubber::fixtures(['usage' => $raw]))
        ->toThrow(RuntimeException::class, 'Scrubbed fixtures still contain an unrecognised identifier at usage.body.account.key_id.');

    try {
        Scrubber::fixtures(['usage' => $raw]);
    } catch (RuntimeException $e) {
        expect($e->getMessage())->not->toContain($value);
    }
})->with(['key_AbCdEfGhIjKl', 'id is acct_0123456789ab.', 'zz_ABCDEFGHIJKLMNOP']);

test('the guard accepts placeholders and ordinary snake case words', function () {
    $raw = RawRecording::response(400, '{"error":{"code":"content_policy_violation","id":"gen_FIXTURE_12","other":"concurrency_limit_exceeded","t":"image_tokens_per_reference","x":"ab_ABCDEFGHIJK"}}');

    expect(Scrubber::fixtures(['create_400_policy' => $raw]))->toHaveKey('create_400_policy');
});

test('the guard refuses environment values, naming only their path', function (array $environment, string $leak, string $label) {
    $raw = RawRecording::response(200, json_encode(['note' => "x $leak y"]));

    expect(fn () => Scrubber::fixtures(['usage' => $raw], $environment))
        ->toThrow(RuntimeException::class, "Scrubbed fixtures still contain $label at usage.body.note.");

    try {
        Scrubber::fixtures(['usage' => $raw], $environment);
    } catch (RuntimeException $e) {
        expect($e->getMessage())->not->toContain($leak);
    }
})->with([
    'key' => [['PIXELFORGE_DEV_KEY' => 'pf-fake-key-ABCD-1234-WXYZ'], 'pf-fake-key-ABCD-1234-WXYZ', 'PIXELFORGE_DEV_KEY'],
    'key tail' => [['PIXELFORGE_DEV_KEY' => 'pf-fake-key-ABCD-1234-WXYZ'], '234-WXYZ', 'the last 8 characters of PIXELFORGE_DEV_KEY'],
    'secret' => [['PIXELFORGE_DEV_SECRET' => 'fake-secret-value'], 'fake-secret-value', 'PIXELFORGE_DEV_SECRET'],
    'tunnel host' => [['RECORD_TUNNEL_URL' => 'https://hooks.owner.example.test/'], 'hooks.owner.example.test', 'the RECORD_TUNNEL_URL host'],
    'tunnel host without scheme' => [['RECORD_TUNNEL_URL' => 'hooks.owner.example.test'], 'hooks.owner.example.test', 'the RECORD_TUNNEL_URL host'],
]);

test('the guard checks environment values in headers too', function () {
    $raw = RawRecording::response(200, '{}', ['Content-Type' => ['text/plain; for=hooks.owner.example.test']]);

    expect(fn () => Scrubber::fixtures(['usage' => $raw], ['RECORD_TUNNEL_URL' => 'https://hooks.owner.example.test']))
        ->toThrow(RuntimeException::class, 'Scrubbed fixtures still contain the RECORD_TUNNEL_URL host at usage.headers.Content-Type.');
});

test('empty or unset environment values match nothing', function (array $environment) {
    $raw = RawRecording::response(200, '{"note":"anything at all"}');

    expect(Scrubber::fixtures(['usage' => $raw], $environment))->toHaveKey('usage');
})->with([
    'unset' => [[]],
    'empty' => [['PIXELFORGE_DEV_KEY' => '', 'PIXELFORGE_DEV_SECRET' => '', 'RECORD_TUNNEL_URL' => '']],
    'not strings' => [['PIXELFORGE_DEV_KEY' => false]],
    'url without host' => [['RECORD_TUNNEL_URL' => 'https://']],
]);

test('the recorded fixture names', function () {
    expect(Scrubber::FIXTURES)->toBe([
        'pricing', 'create_202', 'create_202_replayed', 'create_429_concurrency', 'create_429_rate',
        'create_503', 'create_400_policy', 'get_succeeded', 'get_failed', 'list_page', 'usage',
        'webhook_processing', 'webhook_succeeded', 'webhook_failed', 'webhook_ping',
    ]);
});

test('run scrubs a raw directory into fixture files', function () {
    [$raw, $out] = RawRecording::dirs();
    file_put_contents($raw.'/create_202.json', json_encode(RawRecording::response(202, '{"id":"gen_realGenA0001","metadata":{},"rate":12.50}', ['Content-Type' => ['application/json']])));
    file_put_contents($raw.'/webhook_ping.json', json_encode(RawRecording::webhook('{"type":"ping"}')));
    file_put_contents($raw.'/webhooks/1764201601-ab.json', json_encode(RawRecording::webhook('{"id":"gen_realid12345"}')));
    file_put_contents($raw.'/notes.txt', 'gen_realid12345');

    ob_start();
    $code = Scrubber::run([$raw, $out], ['PIXELFORGE_DEV_KEY' => 'pf-fake-key-ABCD-1234-WXYZ']);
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
                    "metadata": {},
                    "rate": 12.5
                },
                "raw_body": "{\"id\":\"gen_FIXTURE_1\",\"metadata\":{},\"rate\":12.50}"
            }

            JSON)
        ->and(json_decode((string) file_get_contents($out.'/webhook_ping.json'), true)['raw_body'])->toBe('{"type":"ping"}')
        ->and($output)->toBe(
            'wrote create_202.json'.PHP_EOL
            .'wrote webhook_ping.json'.PHP_EOL
            .'missing: pricing, create_202_replayed, create_429_concurrency, create_429_rate, create_503, create_400_policy, '
            .'get_succeeded, get_failed, list_page, usage, webhook_processing, webhook_succeeded, webhook_failed.'.PHP_EOL
            .'environment values checked: PIXELFORGE_DEV_KEY, the last 8 characters of PIXELFORGE_DEV_KEY.'.PHP_EOL,
        );
});

test('run says when no environment values were checked', function () {
    [$raw, $out] = RawRecording::dirs();
    file_put_contents($raw.'/usage.json', json_encode(RawRecording::response(200, '{}')));

    ob_start();
    Scrubber::run([$raw, $out], ['PIXELFORGE_DEV_KEY' => '', 'PATH' => '/usr/bin']);
    $output = (string) ob_get_clean();

    expect($output)->toEndWith('environment values checked: none.'.PHP_EOL);
});

test('run writes nothing when the guard trips', function () {
    [$raw, $out] = RawRecording::dirs();
    file_put_contents($raw.'/usage.json', json_encode(RawRecording::response(200, '{"note":"fake-secret-value"}')));

    ob_start();
    $code = Scrubber::run([$raw, $out], ['PIXELFORGE_DEV_SECRET' => 'fake-secret-value']);
    $output = (string) ob_get_clean();

    expect($code)->toBe(1)
        ->and($output)->toBe('refusing: Scrubbed fixtures still contain PIXELFORGE_DEV_SECRET at usage.body.note.'.PHP_EOL)
        ->and(is_dir($out))->toBeFalse();
});

test('run keeps slashes and unicode unescaped in fixture files', function () {
    [$raw, $out] = RawRecording::dirs();
    file_put_contents($raw.'/pricing.json', json_encode(RawRecording::response(200, '{"u":"https://x.test/a","e":"é"}')));

    ob_start();
    Scrubber::run([$raw, $out], []);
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
    $code = Scrubber::run([$raw, $out], []);
    $output = (string) ob_get_clean();

    expect($code)->toBe(0)->and($output)->toContain('missing: none.')->and(count(scandir($out)))->toBe(17);
});

test('run refuses bad arguments', function (array $arguments) {
    ob_start();
    $code = Scrubber::run($arguments, []);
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
    $code = Scrubber::run([$raw, $raw.'/'], []);
    $output = (string) ob_get_clean();

    expect($code)->toBe(2)->and($output)->toBe('refusing: the fixture directory is the raw directory'.PHP_EOL);
});

test('run refuses raw files that are not recordings', function () {
    [$raw, $out] = RawRecording::dirs();
    file_put_contents($raw.'/create_202.json', '[1,2');

    ob_start();
    $code = Scrubber::run([$raw, $out], []);
    $output = (string) ob_get_clean();

    expect($code)->toBe(1)
        ->and($output)->toBe('refusing: create_202.json is not valid JSON.'.PHP_EOL)
        ->and(is_dir($out))->toBeFalse();
});

test('run creates a nested fixture directory', function () {
    [$raw, $out] = RawRecording::dirs();
    file_put_contents($raw.'/usage.json', json_encode(RawRecording::response(200, '{}')));

    ob_start();
    $code = Scrubber::run([$raw, $out.'/tests/Fixtures/pixelforge'], []);
    ob_end_clean();

    expect($code)->toBe(0)->and(is_file($out.'/tests/Fixtures/pixelforge/usage.json'))->toBeTrue();
});

test('a recording without a body keeps an empty body', function () {
    $raw = RawRecording::response(503, '');
    unset($raw['raw_body']);

    $fixture = Scrubber::fixtures(['create_503' => $raw])['create_503'];

    expect($fixture['body'])->toBe('')->and($fixture['raw_body'])->toBe('');
});

test('the key check uses exactly the last 8 characters', function () {
    $raw = RawRecording::response(200, '{"note":"ends 34-WXYZ"}');

    expect(Scrubber::fixtures(['usage' => $raw], ['PIXELFORGE_DEV_KEY' => 'pf-fake-key-ABCD-1234-WXYZ']))->toHaveKey('usage');
});

test('numbering continues after existing placeholders', function () {
    $fixtures = Scrubber::fixtures([
        'get_failed' => RawRecording::response(200, '{"id":"gen_realGenF0001","parent":"gen_realGenG0002"}'),
        'webhook_failed' => RawRecording::webhook(
            '{"id":"evt_realEvent0009","data":{"object":{"id":"gen_realGenF0001"}}}',
            ['Pixelforge-Event-Id' => 'evt_realEvent0009'],
        ),
    ], [], ['gen' => 5]);

    expect($fixtures['get_failed']['raw_body'])->toBe('{"id":"gen_FIXTURE_6","parent":"gen_FIXTURE_7"}')
        ->and($fixtures['webhook_failed']['raw_body'])
        ->toBe('{"id":"evt_FIXTURE_1","data":{"object":{"id":"gen_FIXTURE_6"}}}')
        ->and($fixtures['webhook_failed']['headers']['Pixelforge-Event-Id'])->toBe('evt_FIXTURE_1');
});

test('numbering continues after the highest placeholder found in the fixture directory', function () {
    [$raw, $out] = RawRecording::dirs();
    mkdir($out);
    file_put_contents($out.'/create_202.json', '{"body":{"id":"gen_FIXTURE_9","a":"gen_FIXTURE_12"},"raw_body":"{\"id\":\"gen_FIXTURE_9\",\"e\":\"evt_FIXTURE_3\"}"}');
    file_put_contents($raw.'/get_failed.json', json_encode(RawRecording::response(200, '{"id":"gen_realGenF0001","e":"evt_realEvent0009"}')));

    ob_start();
    $code = Scrubber::run([$raw, $out], []);
    ob_end_clean();

    expect($code)->toBe(0)
        ->and(json_decode((string) file_get_contents($out.'/get_failed.json'), true)['raw_body'])
        ->toBe('{"id":"gen_FIXTURE_13","e":"evt_FIXTURE_4"}');
});

test('record only writes only named fixtures', function () {
    $fixtures = Scrubber::fixtures([
        'create_202' => RawRecording::response(202, '{"id":"gen_realGenA0001"}'),
        'get_failed' => RawRecording::response(200, '{"id":"gen_realGenF0001"}'),
        'webhook_failed' => RawRecording::webhook('{"data":{"object":{"id":"gen_realGenF0001"}}}'),
    ], [], ['gen' => 5], ['webhook_failed']);

    expect(array_keys($fixtures))->toBe(['webhook_failed'])
        ->and($fixtures['webhook_failed']['raw_body'])->toBe('{"data":{"object":{"id":"gen_FIXTURE_7"}}}');
});

test('record only writes only the fixtures named in RECORD_ONLY and leaves the others byte for byte', function () {
    [$raw, $out] = RawRecording::dirs();
    mkdir($out);
    $committed = '{"id":"gen_FIXTURE_2"}'."\n  odd bytes\n";
    file_put_contents($out.'/create_202.json', $committed);
    file_put_contents($raw.'/create_202.json', json_encode(RawRecording::response(202, '{"status":"queued"}')));
    file_put_contents($raw.'/get_failed.json', json_encode(RawRecording::response(200, '{"id":"gen_realGenF0001"}')));
    file_put_contents($raw.'/webhook_failed.json', json_encode(RawRecording::webhook('{"data":{"object":{"id":"gen_realGenF0001"}}}')));

    ob_start();
    $code = Scrubber::run([$raw, $out], ['RECORD_ONLY' => 'get_failed, webhook_failed']);
    $output = (string) ob_get_clean();

    expect($code)->toBe(0)
        ->and(scandir($out))->toBe(['.', '..', 'create_202.json', 'get_failed.json', 'webhook_failed.json'])
        ->and(file_get_contents($out.'/create_202.json'))->toBe($committed)
        ->and(json_decode((string) file_get_contents($out.'/get_failed.json'), true)['raw_body'])->toBe('{"id":"gen_FIXTURE_3"}')
        ->and(json_decode((string) file_get_contents($out.'/webhook_failed.json'), true)['raw_body'])
        ->toBe('{"data":{"object":{"id":"gen_FIXTURE_3"}}}')
        ->and($output)->toContain('wrote get_failed.json'.PHP_EOL)->toContain('wrote webhook_failed.json'.PHP_EOL)
        ->not->toContain('wrote create_202.json');
});

test('run counts fixtures already in the fixture directory as present', function () {
    [$raw, $out] = RawRecording::dirs();
    mkdir($out);
    $targets = ['get_failed', 'webhook_failed', 'create_429_rate'];
    foreach (array_diff(Scrubber::FIXTURES, $targets) as $name) {
        file_put_contents("$out/$name.json", '{}');
    }
    file_put_contents($raw.'/get_failed.json', json_encode(RawRecording::response(200, '{}')));
    file_put_contents($raw.'/webhook_failed.json', json_encode(RawRecording::webhook('{}')));
    file_put_contents($raw.'/create_429_rate.json', json_encode(RawRecording::response(429, '{}')));

    ob_start();
    Scrubber::run([$raw, $out], ['RECORD_ONLY' => implode(',', $targets)]);
    $output = (string) ob_get_clean();

    expect($output)->toContain('missing: none.'.PHP_EOL);
});

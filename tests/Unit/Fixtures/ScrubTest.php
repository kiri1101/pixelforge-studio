<?php

require_once dirname(__DIR__, 3).'/scripts/scrub.php';

use Scripts\Scrubber;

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

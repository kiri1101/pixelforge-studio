<?php

use App\Audit\Redactor;
use App\Pixelforge\NumberPreservingJson;

covers(Redactor::class);

test('removes_every_secret_key_at_any_depth', function () {
    $keys = ['authorization', 'api_key', 'secret', 'token', 'password', 'invite', 'two_factor_secret', 'app_key', 'two_factor_recovery_codes', 'remember_token', 'password_confirmation', 'current_password', 'webhook_secret'];
    $input = ['keep' => 'visible', 'count' => 3, 'flag' => true, 'ratio' => 1.5, 'nothing' => null];
    $expected = $input;
    foreach ($keys as $i => $key) {
        $input[$i % 2 ? strtoupper($key) : $key] = 'sk_test_fake';
    }
    $input['nested'] = ['deep' => ['Authorization' => 'Bearer sk_test_fake', 'ok' => 1, 'list' => [['token' => 'x', 'n' => 2]]]];
    $expected['nested'] = ['deep' => ['ok' => 1, 'list' => [['n' => 2]]]];

    expect((new Redactor)->redact($input))->toBe($expected);
});

test('strips_signature_from_signed_image_url', function () {
    $out = (new Redactor)->redact([
        'image_url' => 'https://cdn.x/i/abc.png?sig=1&exp=2#frag',
        'outer' => ['IMAGE_URL' => 'http://user:pw@cdn.y:8080/a/b.png?sig=9'],
        'other' => 'https://cdn.x/i/abc.png?sig=1',
    ]);

    expect($out['image_url'])->toBe('https://cdn.x/i/abc.png');
    expect($out['outer']['IMAGE_URL'])->toBe('http://cdn.y/a/b.png');
    expect($out['other'])->toBe('https://cdn.x/i/abc.png?sig=1');
});

test('image_url_without_a_parseable_host_is_replaced', function () {
    expect((new Redactor)->redact(['image_url' => 'not a url?sig=1']))->toBe(['image_url' => '[redacted]']);
});

test('removes_whsec_anywhere_in_strings', function () {
    $out = (new Redactor)->redact([
        'a' => 'whsec_test_fixture',
        'b' => 'prefix whsec_Abc123 suffix and whsec_Zz9',
        'c' => ['d' => ['signing whsec_test']],
        'e' => 42,
        'f' => 'x=whsec_a+b/c=d_e;y',
        'g' => '"whsec_q-r",z',
    ]);

    expect($out)->toBe([
        'a' => '[redacted]',
        'b' => 'prefix [redacted] suffix and [redacted]',
        'c' => ['d' => ['signing [redacted]']],
        'e' => 42,
        'f' => 'x=[redacted];y',
        'g' => '"[redacted]",z',
    ]);
});

test('removes_cookie_headers', function () {
    expect((new Redactor)->redact(['Cookie' => 'laravel_session=fake', 'SET-COOKIE' => 'a=b', 'ok' => 1]))->toBe(['ok' => 1]);
});

test('image_url_without_a_path_keeps_only_scheme_and_host', function () {
    expect((new Redactor)->redact(['image_url' => 'https://cdn.x?sig=1']))->toBe(['image_url' => 'https://cdn.x']);
});

test('prompt_and_reference_urls_survive_in_evidence', function () {
    $payload = ['label' => 'dev', 'body' => ['prompt' => 'draw https://x.test/a?b=1 now', 'reference_images' => ['https://r.test/a.png?v=2']]];

    expect((new Redactor)->redact($payload))->toBe($payload);
});

test('echoed_prompt_and_reference_images_survive_inside_a_generation_object', function () {
    $out = (new Redactor)->redact(['object' => 'generation', 'prompt' => 'https://x.test/a?b=1', 'reference_images' => ['https://r.test/a.png?v=2'], 'image_url' => 'https://cdn.x/i/a.png?sig=1']);

    expect($out)->toBe(['object' => 'generation', 'prompt' => 'https://x.test/a?b=1', 'reference_images' => ['https://r.test/a.png?v=2'], 'image_url' => 'https://cdn.x/i/a.png']);
});

test('url_fields_inside_provider_objects_lose_their_query', function () {
    $generation = (new Redactor)->redact(['object' => 'generation', 'thumbnail_url' => 'https://cdn.x/t/a.png?sig=1#f']);
    $event = (new Redactor)->redact(['object' => 'event', 'data' => ['object' => ['object' => 'generation', 'thumbnail_url' => 'http://u:p@cdn.y:81/t/b.png?sig=2']]]);
    $list = (new Redactor)->redact(['object' => 'list', 'data' => [['object' => 'generation', 'id' => 'g1'], ['object' => 'generation', 'thumbnail_url' => 'https://cdn.z/t/c.png?sig=3']]]);

    expect($generation['thumbnail_url'])->toBe('https://cdn.x/t/a.png');
    expect($event['data']['object']['thumbnail_url'])->toBe('http://cdn.y/t/b.png');
    expect($list['data'][1]['thumbnail_url'])->toBe('https://cdn.z/t/c.png');
});

test('free_text_urls_inside_provider_objects_are_kept', function () {
    $payload = ['object' => 'generation', 'error' => ['message' => 'fetch of https://x.test/a?b=1 failed']];

    expect((new Redactor)->redact($payload))->toBe($payload);
});

test('url_fields_outside_provider_objects_are_kept', function () {
    $payload = ['note_url' => 'https://x.test/a?b=1'];

    expect((new Redactor)->redact($payload))->toBe($payload);
});

test('no_recorded_fixture_url_keeps_a_query_after_redaction', function () {
    $files = glob(__DIR__.'/../../Fixtures/pixelforge/*.json');
    expect($files)->not->toBeEmpty();

    foreach ($files as $file) {
        $fixture = json_decode((string) file_get_contents($file), true);
        $payloads = [$fixture['body'] ?? []];
        if (isset($fixture['raw_body']) && is_string($fixture['raw_body'])) {
            $payloads[] = NumberPreservingJson::decode($fixture['raw_body']) ?? [];
        }

        foreach ($payloads as $payload) {
            $encoded = json_encode((new Redactor)->redact(is_array($payload) ? $payload : []), JSON_UNESCAPED_SLASHES);
            expect(preg_match('#https?://[^\s"?]+\?#', (string) $encoded))->toBe(0, basename($file));
        }
    }
});

test('image_url_key_is_matched_case_insensitively_for_unparseable_values', function () {
    expect((new Redactor)->redact(['outer' => ['IMAGE_URL' => 'not a url?sig=1']]))->toBe(['outer' => ['IMAGE_URL' => '[redacted]']]);
});

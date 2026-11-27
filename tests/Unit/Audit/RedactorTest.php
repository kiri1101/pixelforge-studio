<?php

use App\Audit\Redactor;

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

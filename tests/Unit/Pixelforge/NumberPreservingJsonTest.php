<?php

use App\Pixelforge\NumberPreservingJson;

covers(NumberPreservingJson::class);

test('integers_stay_int_and_decimals_keep_their_literal', function () {
    $raw = '{"a":5.00,"b":12,"c":-0.10,"d":1e3,"e":2.5E-2,"f":[7,8.0],"g":{"h":0}}';

    expect(NumberPreservingJson::decode($raw))->toBe([
        'a' => '5.00', 'b' => 12, 'c' => '-0.10', 'd' => '1e3', 'e' => '2.5E-2', 'f' => [7, '8.0'], 'g' => ['h' => 0],
    ]);
});

test('numbers_inside_strings_are_untouched', function () {
    $raw = '{"s":"cost 5.00 \" 1.5e3 \\\\","t":"1.50"}';

    expect(NumberPreservingJson::decode($raw))->toBe(['s' => 'cost 5.00 " 1.5e3 \\', 't' => '1.50']);
});

test('integers_beyond_php_int_become_strings', function () {
    expect(NumberPreservingJson::decode('{"n":123456789012345678901234567890}'))->toBe(['n' => '123456789012345678901234567890']);
});

test('invalid_or_non_object_json_gives_null', function () {
    expect(NumberPreservingJson::decode('{"a":'))->toBeNull();
    expect(NumberPreservingJson::decode(''))->toBeNull();
    expect(NumberPreservingJson::decode('5.5'))->toBeNull();
    expect(NumberPreservingJson::decode('"x"'))->toBeNull();
});

test('nesting_is_accepted_to_depth_512_counting_the_innermost_level', function () {
    expect(NumberPreservingJson::decode(str_repeat('[', 511).str_repeat(']', 511)))->not->toBeNull();
    expect(NumberPreservingJson::decode(str_repeat('[', 512).str_repeat(']', 512)))->toBeNull();
});

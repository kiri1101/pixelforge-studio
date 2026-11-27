<?php

use App\Audit\CanonicalJson;

covers(CanonicalJson::class);

test('sorts_keys_recursively_and_keeps_list_order', function () {
    $value = ['b' => 1, 'a' => ['z' => [3, 1, 2], 'y' => ['k' => 'v', 'c' => null]], 'c' => []];

    expect(CanonicalJson::encode($value))
        ->toBe('{"a":{"y":{"c":null,"k":"v"},"z":[3,1,2]},"b":1,"c":[]}');
});

test('does_not_escape_slashes_or_unicode', function () {
    expect(CanonicalJson::encode(['u' => 'https://x/y', 'n' => 'é☃']))->toBe('{"n":"é☃","u":"https://x/y"}');
});

test('sorts_lists_of_objects_inside_without_reordering_the_list', function () {
    expect(CanonicalJson::encode([['b' => 1, 'a' => 2], ['d' => 1, 'c' => 2]]))
        ->toBe('[{"a":2,"b":1},{"c":2,"d":1}]');
});

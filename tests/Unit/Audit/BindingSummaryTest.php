<?php

use App\Audit\BindingSummary;

covers(BindingSummary::class);

test('summarises_bindings_without_values', function () {
    expect(BindingSummary::of(['k' => 'héllo', 1, null, true, 1.5, new DateTimeImmutable]))->toBe([
        ['type' => 'string', 'length' => 6, 'sha256' => hash('sha256', 'héllo')],
        ['type' => 'int'],
        ['type' => 'null'],
        ['type' => 'bool'],
        ['type' => 'float'],
        ['type' => 'DateTimeImmutable'],
    ]);
});

<?php

use App\Money\Decimal;
use Brick\Math\BigDecimal;

covers(Decimal::class);

test('accepts_strings_and_ints_exactly', function () {
    expect(Decimal::of('12.5005')->isEqualTo(BigDecimal::of('12.5005')))->toBeTrue();
    expect((string) Decimal::of('12.5005'))->toBe('12.5005');
    expect((string) Decimal::of(7))->toBe('7');
});

test('passes_big_decimals_through', function () {
    $value = BigDecimal::of('0.10');

    expect(Decimal::of($value))->toBe($value);
});

test('rejects_floats_and_other_types', function (mixed $value) {
    Decimal::of($value);
})->with([
    'float' => [1.5],
    'whole float' => [2.0],
    'null' => [null],
    'array' => [['1']],
    'bool' => [true],
])->throws(InvalidArgumentException::class);

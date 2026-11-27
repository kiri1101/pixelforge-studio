<?php

use App\Money\UsdFormatter;
use Brick\Math\BigDecimal;

covers(UsdFormatter::class);

test('display_rounds_half_up_to_four_decimals', function () {
    expect(UsdFormatter::display(BigDecimal::of('0.39118750000')))->toBe('$0.3912');
    expect(UsdFormatter::display(BigDecimal::of('0.00005')))->toBe('$0.0001');
    expect(UsdFormatter::display(BigDecimal::of('0.00004999')))->toBe('$0.0000');
});

test('display_max_rounds_up', function () {
    expect(UsdFormatter::displayMax(BigDecimal::of('0.45713125')))->toBe('$0.4572');
    expect(UsdFormatter::displayMax(BigDecimal::of('0.4571')))->toBe('$0.4571');
});

test('full_is_exact', function () {
    expect(UsdFormatter::full(BigDecimal::of('0.3911875')))->toBe('$0.3911875');
    expect(UsdFormatter::full(BigDecimal::of('1.2500')))->toBe('$1.2500');
});

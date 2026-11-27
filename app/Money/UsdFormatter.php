<?php

namespace App\Money;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

final class UsdFormatter
{
    public static function display(BigDecimal $value): string
    {
        return '$'.$value->toScale(4, RoundingMode::HalfUp);
    }

    public static function displayMax(BigDecimal $value): string
    {
        return '$'.$value->toScale(4, RoundingMode::Ceiling);
    }

    public static function full(BigDecimal $value): string
    {
        return '$'.$value;
    }
}

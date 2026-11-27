<?php

namespace App\Money;

use Brick\Math\BigDecimal;
use InvalidArgumentException;

final class Decimal
{
    public static function of(mixed $value): BigDecimal
    {
        if ($value instanceof BigDecimal) {
            return $value;
        }

        if (! is_string($value) && ! is_int($value)) {
            throw new InvalidArgumentException('Decimal values must be strings or integers.');
        }

        return BigDecimal::of($value);
    }
}

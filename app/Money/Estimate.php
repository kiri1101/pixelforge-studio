<?php

namespace App\Money;

use Brick\Math\BigDecimal;

final readonly class Estimate
{
    public function __construct(
        public BigDecimal $min,
        public BigDecimal $max,
    ) {}
}

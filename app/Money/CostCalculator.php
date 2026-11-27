<?php

namespace App\Money;

use Brick\Math\BigDecimal;
use InvalidArgumentException;

final class CostCalculator
{
    /**
     * @param  array<string, int>  $usage
     * @param  array<string, BigDecimal|string|int>  $rates
     */
    public function providerCost(array $usage, array $rates): BigDecimal
    {
        foreach ($usage as $tokens) {
            if ($tokens < 0) {
                throw new InvalidArgumentException('Token counts cannot be negative.');
            }
        }

        return Decimal::of($rates['input_text_tokens'])->multipliedBy($usage['input_text_tokens'])
            ->plus(Decimal::of($rates['input_image_tokens'])->multipliedBy($usage['input_image_tokens']))
            ->plus(Decimal::of($rates['output_tokens'])->multipliedBy($usage['output_tokens']))
            ->plus(Decimal::of($rates['reasoning_tokens'])->multipliedBy($usage['reasoning_tokens']))
            ->dividedByExact(1_000_000);
    }

    public function charge(BigDecimal $providerCost, BigDecimal $markup): BigDecimal
    {
        return $providerCost->multipliedBy($markup);
    }
}

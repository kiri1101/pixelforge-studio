<?php

namespace App\Money;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use InvalidArgumentException;

final class Estimator
{
    /**
     * @param  array<string, mixed>  $pricingBody
     */
    public function estimate(string $prompt, string $size, string $quality, int $referenceCount, array $pricingBody, BigDecimal $markup): Estimate
    {
        if ($referenceCount < 0) {
            throw new InvalidArgumentException('Reference count cannot be negative.');
        }

        $pricing = $this->read($pricingBody);

        if (! isset($pricing['reasoning'][$quality], $pricing['output'][$quality][$size])) {
            throw new InvalidArgumentException('Unknown size or quality.');
        }

        $text = $this->bounds($prompt, $pricing);
        $reasoning = $pricing['reasoning'][$quality];
        $image = $pricing['imageTokensPerReference'] * $referenceCount;
        $output = $pricing['output'][$quality][$size];

        return new Estimate(
            $this->price($pricing['rates'], $text['min'], $image, $output, $reasoning['min'], $markup),
            $this->price($pricing['rates'], $text['max'], $image, $output, $reasoning['max'], $markup),
        );
    }

    /**
     * @param  array<string, mixed>  $pricingBody
     */
    public function maxForOption(string $prompt, string $size, string $quality, int $referenceCount, array $pricingBody, BigDecimal $markup): BigDecimal
    {
        return $this->estimate($prompt, $size, $quality, $referenceCount, $pricingBody, $markup)->max;
    }

    /**
     * @param  array<string, mixed>  $pricingBody
     * @return array{min: int, max: int}
     */
    public function tokenBounds(string $prompt, array $pricingBody): array
    {
        return $this->bounds($prompt, $this->read($pricingBody));
    }

    /**
     * @param  array<string, mixed>  $pricingBody
     * @return array{
     *     rates: array<string, BigDecimal>,
     *     charactersPerToken: int,
     *     variance: BigDecimal,
     *     imageTokensPerReference: int,
     *     output: array<string, array<string, int>>,
     *     reasoning: array<string, array{min: int, max: int}>
     * }
     */
    private function read(array $pricingBody): array
    {
        $sizes = ['1024x1024' => 0, '1536x1024' => 0, '1024x1536' => 0];
        $window = ['min' => 0, 'max' => 0];

        return [
            'rates' => [
                'input_text_tokens' => BigDecimal::zero(),
                'input_image_tokens' => BigDecimal::zero(),
                'output_tokens' => BigDecimal::zero(),
                'reasoning_tokens' => BigDecimal::zero(),
            ],
            'charactersPerToken' => 1,
            'variance' => BigDecimal::zero(),
            'imageTokensPerReference' => 0,
            'output' => ['low' => $sizes, 'medium' => $sizes, 'high' => $sizes],
            'reasoning' => ['low' => $window, 'medium' => $window, 'high' => $window],
        ];
    }

    /**
     * @param  array{charactersPerToken: int, variance: BigDecimal}  $pricing
     * @return array{min: int, max: int}
     */
    private function bounds(string $prompt, array $pricing): array
    {
        $codepoints = mb_strlen($prompt, 'UTF-8');
        $t = BigDecimal::of($codepoints)->dividedBy($pricing['charactersPerToken'], 0, RoundingMode::Ceiling);

        return [
            'min' => $t->multipliedBy(BigDecimal::one()->minus($pricing['variance']))->toScale(0, RoundingMode::Floor)->toInt(),
            'max' => $t->multipliedBy(BigDecimal::one()->plus($pricing['variance']))->toScale(0, RoundingMode::Ceiling)->toInt(),
        ];
    }

    /**
     * @param  array<string, BigDecimal>  $rates
     */
    private function price(array $rates, int $text, int $image, int $output, int $reasoning, BigDecimal $markup): BigDecimal
    {
        $calculator = new CostCalculator;
        $cost = $calculator->providerCost([
            'input_text_tokens' => $text,
            'input_image_tokens' => $image,
            'output_tokens' => $output,
            'reasoning_tokens' => $reasoning,
        ], $rates);

        return $calculator->charge($cost, $markup);
    }
}

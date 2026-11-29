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
        $tokens = $pricingBody['tokens'] ?? null;
        $rates = $pricingBody['rates'] ?? null;

        if (! is_array($tokens) || ! is_array($rates)) {
            throw new InvalidArgumentException('Pricing body is missing rates or tokens.');
        }

        $charactersPerToken = $this->count($tokens, 'characters_per_text_token');

        if ($charactersPerToken < 1) {
            throw new InvalidArgumentException('characters_per_text_token must be positive.');
        }

        $rate = static function (string $name) use ($rates): BigDecimal {
            if (! isset($rates[$name])) {
                throw new InvalidArgumentException("Missing rate {$name}.");
            }

            return Decimal::of($rates[$name]);
        };

        if (! isset($tokens['text_token_variance'])) {
            throw new InvalidArgumentException('Missing text_token_variance.');
        }

        return [
            'rates' => [
                'input_text_tokens' => $rate('input_text_tokens'),
                'input_image_tokens' => $rate('input_image_tokens'),
                'output_tokens' => $rate('output_tokens'),
                'reasoning_tokens' => $rate('reasoning_tokens'),
            ],
            'charactersPerToken' => $charactersPerToken,
            'variance' => Decimal::of($tokens['text_token_variance']),
            'imageTokensPerReference' => $this->count($tokens, 'per_reference_image'),
            'output' => $this->table($tokens, 'output'),
            'reasoning' => $this->windows($tokens),
        ];
    }

    /**
     * @param  array<array-key, mixed>  $source
     */
    private function count(array $source, int|string $key): int
    {
        $value = $source[$key] ?? null;

        if (! is_int($value) || $value < 0) {
            throw new InvalidArgumentException("{$key} must be a non-negative integer.");
        }

        return $value;
    }

    /**
     * @param  array<array-key, mixed>  $tokens
     * @return array<string, array<string, int>>
     */
    private function table(array $tokens, string $key): array
    {
        $table = [];

        foreach (is_array($tokens[$key] ?? null) ? $tokens[$key] : [] as $quality => $sizes) {
            foreach (is_array($sizes) ? $sizes : [] as $size => $count) {
                $table[$quality][$size] = $this->count([$size => $count], $size);
            }
        }

        return $table;
    }

    /**
     * @param  array<array-key, mixed>  $tokens
     * @return array<string, array{min: int, max: int}>
     */
    private function windows(array $tokens): array
    {
        $windows = [];

        foreach (is_array($tokens['reasoning'] ?? null) ? $tokens['reasoning'] : [] as $quality => $window) {
            $window = is_array($window) ? $window : [];
            $windows[$quality] = [
                'min' => $this->count($window, 'min'),
                'max' => $this->count($window, 'max'),
            ];
        }

        return $windows;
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

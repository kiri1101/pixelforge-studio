<?php

use App\Money\CostCalculator;
use Brick\Math\BigDecimal;

covers(CostCalculator::class);

function rates(): array
{
    return [
        'input_text_tokens' => '5.00',
        'input_image_tokens' => '10.00',
        'output_tokens' => '40.00',
        'reasoning_tokens' => '12.50',
    ];
}

function usage(array $overrides = []): array
{
    return array_merge([
        'input_text_tokens' => 0,
        'input_image_tokens' => 0,
        'output_tokens' => 0,
        'reasoning_tokens' => 0,
    ], $overrides);
}

test('docs_worst_case_vector', function () {
    $calculator = new CostCalculator;
    $cost = $calculator->providerCost(usage([
        'input_text_tokens' => 115,
        'input_image_tokens' => 1530,
        'output_tokens' => 6450,
        'reasoning_tokens' => 8000,
    ]), rates());

    expect($cost->isEqualTo(BigDecimal::of('0.373875000')))->toBeTrue();
    expect($calculator->charge($cost, BigDecimal::of('1.25'))->isEqualTo(BigDecimal::of('0.46734375')))->toBeTrue();
});

test('each_token_type_alone', function (array $usage, string $expected) {
    $cost = (new CostCalculator)->providerCost(usage($usage), rates());

    expect($cost->isEqualTo(BigDecimal::of($expected)))->toBeTrue();
})->with([
    'text' => [['input_text_tokens' => 1], '0.000005'],
    'image' => [['input_image_tokens' => 765], '0.00765'],
    'output' => [['output_tokens' => 6450], '0.258'],
    'reasoning' => [['reasoning_tokens' => 3780], '0.04725'],
]);

test('rates_with_more_decimals_stay_exact', function () {
    $cost = (new CostCalculator)->providerCost(
        usage(['reasoning_tokens' => 1]),
        array_merge(rates(), ['reasoning_tokens' => '12.5005']),
    );

    expect($cost->isEqualTo(BigDecimal::of('0.0000125005')))->toBeTrue();
});

test('zero_usage_costs_zero', function () {
    expect((new CostCalculator)->providerCost(usage(), rates())->isZero())->toBeTrue();
});

test('rejects_float_rates', function () {
    (new CostCalculator)->providerCost(
        usage(['output_tokens' => 1]),
        array_merge(rates(), ['output_tokens' => 40.0]),
    );
})->throws(InvalidArgumentException::class);

test('uses_given_markup_not_config', function () {
    $charge = (new CostCalculator)->charge(BigDecimal::of('1'), BigDecimal::of('1.30'));

    expect($charge->isEqualTo(BigDecimal::of('1.30')))->toBeTrue();
});

test('rejects_negative_token_counts', function (string $type) {
    (new CostCalculator)->providerCost(usage([$type => -1]), rates());
})->with(['input_text_tokens', 'input_image_tokens', 'output_tokens', 'reasoning_tokens'])
    ->throws(InvalidArgumentException::class);

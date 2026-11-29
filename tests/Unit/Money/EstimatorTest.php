<?php

use App\Money\Estimator;
use Brick\Math\BigDecimal;
use Tests\Support\PricingBody;

covers(Estimator::class);

test('docs_example_maximum', function () {
    $estimate = (new Estimator)->estimate(str_repeat('a', 400), '1536x1024', 'high', 2, PricingBody::make(), BigDecimal::of('1.25'));

    expect($estimate->max->isEqualTo(BigDecimal::of('0.46734375')))->toBeTrue();
});

test('minimum_uses_codepoints_and_floor', function () {
    $estimate = (new Estimator)->estimate(str_repeat('a', 400), '1536x1024', 'high', 2, PricingBody::make(), BigDecimal::of('1.25'));

    expect($estimate->min->isEqualTo(BigDecimal::of('0.35778125')))->toBeTrue();
});

test('estimate_counts_codepoints_not_bytes', function () {
    $bounds = (new Estimator)->tokenBounds(str_repeat('😀', 1000), PricingBody::make());

    expect($bounds)->toBe(['min' => 212, 'max' => 288]);
});

test('dropdown_option_maximums', function (string $quality, string $expected) {
    $max = (new Estimator)->maxForOption(str_repeat('a', 34), '1536x1024', $quality, 1, PricingBody::make(), BigDecimal::of('1.25'));

    expect($max->isEqualTo(BigDecimal::of($expected)))->toBeTrue();
})->with([
    'low' => ['low', '0.03844375'],
    'medium' => ['medium', '0.12338125'],
    'high' => ['high', '0.45713125'],
]);

test('rejects_float_variance', function () {
    $body = PricingBody::make();
    $body['text_token_variance'] = 0.15;

    (new Estimator)->tokenBounds('abcd', $body);
})->throws(InvalidArgumentException::class);

test('rejects_float_rates_in_pricing_body', function () {
    $body = PricingBody::make();
    $body['rates']['output_tokens'] = 40.0;

    (new Estimator)->maxForOption('abcd', '1536x1024', 'high', 0, $body, BigDecimal::of('1.25'));
})->throws(InvalidArgumentException::class);

test('rejects_negative_reference_count', function (int $count) {
    $body = PricingBody::make();
    $body['image_tokens_per_reference'] = 0;

    (new Estimator)->estimate('abcd', '1536x1024', 'high', $count, $body, BigDecimal::of('1.25'));
})->with([-1, -2])->throws(InvalidArgumentException::class);

test('rejects_unknown_size_and_quality', function (string $size, string $quality) {
    (new Estimator)->estimate('abcd', $size, $quality, 0, PricingBody::make(), BigDecimal::of('1.25'));
})->with([
    'size' => ['999x999', 'high'],
    'quality' => ['1536x1024', 'ultra'],
    'both' => ['999x999', 'ultra'],
])->throws(InvalidArgumentException::class);

test('zero_references_add_no_image_tokens', function () {
    $max = (new Estimator)->maxForOption(str_repeat('a', 34), '1536x1024', 'high', 0, PricingBody::make(), BigDecimal::of('1.25'));

    expect($max->isEqualTo(BigDecimal::of('0.44756875')))->toBeTrue();
});

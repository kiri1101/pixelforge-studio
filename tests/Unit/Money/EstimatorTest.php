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
    $body['tokens']['text_token_variance'] = 0.15;

    (new Estimator)->tokenBounds('abcd', $body);
})->throws(InvalidArgumentException::class);

test('rejects_float_rates_in_pricing_body', function () {
    $body = PricingBody::make();
    $body['rates']['output_tokens'] = 40.0;

    (new Estimator)->maxForOption('abcd', '1536x1024', 'high', 0, $body, BigDecimal::of('1.25'));
})->throws(InvalidArgumentException::class);

test('rejects_negative_reference_count', function (int $count) {
    $body = PricingBody::make();
    $body['tokens']['per_reference_image'] = 0;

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

test('reads_the_recorded_pricing_body', function () {
    $max = (new Estimator)->estimate(str_repeat('a', 400), '1536x1024', 'high', 2, PricingBody::recorded(), BigDecimal::of('1.25'))->max;

    expect($max->isEqualTo(BigDecimal::of('0.46734375')))->toBeTrue();
});

test('reads_every_value_from_the_body_not_constants', function () {
    $body = PricingBody::make();
    $body['tokens']['characters_per_text_token'] = 3;
    $body['tokens']['text_token_variance'] = '0.2';
    $body['tokens']['per_reference_image'] = 700;
    $body['tokens']['output']['high']['1536x1024'] = 6000;
    $body['tokens']['reasoning']['high']['max'] = 7000;

    $max = (new Estimator)->estimate(str_repeat('a', 400), '1536x1024', 'high', 2, $body, BigDecimal::of('1.25'))->max;

    expect($max->isEqualTo(BigDecimal::of('0.42788125')))->toBeTrue();
});

test('variance_as_a_float_is_rejected', function () {
    $body = PricingBody::recorded();
    $body['tokens']['text_token_variance'] = 0.15;

    (new Estimator)->estimate('abcd', '1536x1024', 'high', 0, $body, BigDecimal::of('1.25'));
})->throws(InvalidArgumentException::class);

test('missing_or_non_integer_token_counts_are_rejected', function (string $path, mixed $value) {
    $body = PricingBody::make();

    if ($value === '__missing__') {
        unset($body['tokens'][$path]);
    } else {
        $body['tokens'][$path] = $value;
    }

    (new Estimator)->estimate('abcd', '1536x1024', 'high', 0, $body, BigDecimal::of('1.25'));
})->with([
    'missing per_reference_image' => ['per_reference_image', '__missing__'],
    'string per_reference_image' => ['per_reference_image', '765'],
    'float per_reference_image' => ['per_reference_image', 765.0],
    'missing characters_per_text_token' => ['characters_per_text_token', '__missing__'],
    'string characters_per_text_token' => ['characters_per_text_token', '4'],
])->throws(InvalidArgumentException::class);

test('missing_tokens_section_is_rejected', function () {
    $body = PricingBody::make();
    unset($body['tokens']);

    (new Estimator)->estimate('abcd', '1536x1024', 'high', 0, $body, BigDecimal::of('1.25'));
})->throws(InvalidArgumentException::class);

test('rejects_zero_characters_per_text_token', function () {
    $body = PricingBody::make();
    $body['tokens']['characters_per_text_token'] = 0;

    (new Estimator)->tokenBounds('abcd', $body);
})->throws(InvalidArgumentException::class);

test('accepts_one_character_per_text_token', function () {
    $body = PricingBody::make();
    $body['tokens']['characters_per_text_token'] = 1;

    expect((new Estimator)->tokenBounds('abcd', $body))->toBe(['min' => 3, 'max' => 5]);
});

test('rejects_negative_token_counts', function () {
    $body = PricingBody::make();
    $body['tokens']['per_reference_image'] = -1;

    (new Estimator)->estimate('abcd', '1536x1024', 'high', 0, $body, BigDecimal::of('1.25'));
})->throws(InvalidArgumentException::class);

test('accepts_zero_image_tokens_per_reference', function () {
    $body = PricingBody::make();
    $body['tokens']['per_reference_image'] = 0;

    $max = (new Estimator)->estimate(str_repeat('a', 400), '1536x1024', 'high', 2, $body, BigDecimal::of('1.25'))->max;

    expect($max->isEqualTo(BigDecimal::of('0.44821875')))->toBeTrue();
});

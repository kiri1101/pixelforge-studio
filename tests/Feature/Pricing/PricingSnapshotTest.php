<?php

use App\Money\Estimator;
use App\Pixelforge\NumberPreservingJson;
use App\Pricing\NumberPreservingJsonCast;
use App\Pricing\PricingSnapshot;
use Brick\Math\BigDecimal;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\Support\PricingBody;

uses(DatabaseMigrations::class);

covers(NumberPreservingJsonCast::class);

test('stored_snapshot_keeps_variance_exact', function () {
    PricingSnapshot::query()->create([
        'fetched_at' => now('UTC'),
        'body' => NumberPreservingJson::decode(PricingBody::recordedRawBody()),
    ]);

    $body = PricingSnapshot::query()->sole()->body;

    expect($body['tokens']['text_token_variance'])->toBe('0.15');
    expect($body['tokens']['per_reference_image'])->toBe(765);

    $max = (new Estimator)->estimate(str_repeat('a', 400), '1536x1024', 'high', 2, $body, BigDecimal::of('1.25'))->max;

    expect($max->isEqualTo(BigDecimal::of('0.46734375')))->toBeTrue();
});

test('a_stored_json_number_is_read_back_as_its_literal', function () {
    DB::table('pricing_snapshots')->insert([
        'fetched_at' => now('UTC'),
        'body' => PricingBody::recordedRawBody(),
    ]);

    $body = PricingSnapshot::query()->sole()->body;

    expect($body['tokens']['text_token_variance'])->toBe('0.15');
    expect($body['tokens']['characters_per_text_token'])->toBe(4);
    expect($body['rates']['input_text_tokens'])->toBe('5.00');
});

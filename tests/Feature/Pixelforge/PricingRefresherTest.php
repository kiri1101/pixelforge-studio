<?php

use App\Pixelforge\PricingRefresher;
use App\Pricing\PricingSnapshot;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Http;

uses(DatabaseMigrations::class);

covers(PricingRefresher::class);

beforeEach(function () {
    config(['pixelforge.fake' => false, 'pixelforge.base_url' => 'https://pixelforge.example.test']);
});

test('refresh_stores_a_snapshot_keeping_decimal_literals', function () {
    Http::fake(['*' => Http::response('{"rates":{"input_text_tokens":5.00,"output_tokens":40.00},"characters_per_text_token":4,"text_token_variance":0.15}', 200)]);

    app(PricingRefresher::class)->refresh();

    $snapshot = PricingSnapshot::query()->sole();
    expect($snapshot->body['rates']['input_text_tokens'])->toBe('5.00');
    expect($snapshot->body['rates']['output_tokens'])->toBe('40.00');
    expect($snapshot->body['characters_per_text_token'])->toBe(4);
    expect($snapshot->body['text_token_variance'])->toBe('0.15');
    expect(abs($snapshot->fetched_at->diffInSeconds(now())))->toBeLessThan(5);
});

test('a_failed_fetch_stores_nothing_and_fails_loudly', function () {
    Http::fake(['*' => Http::response('{"error":{"type":"api_error","code":"overloaded","message":"Pixelforge is temporarily overloaded."}}', 503)]);

    expect(fn () => app(PricingRefresher::class)->refresh())->toThrow(RuntimeException::class);
    expect(PricingSnapshot::query()->count())->toBe(0);
});

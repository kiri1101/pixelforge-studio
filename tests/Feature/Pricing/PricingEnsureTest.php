<?php

use App\Audit\OperationalLogger;
use App\Audit\Redactor;
use App\Console\Commands\PricingEnsure;
use App\Pricing\PricingSnapshot;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\PricingBody;

uses(DatabaseMigrations::class);

covers(PricingEnsure::class);

beforeEach(function () {
    config(['pixelforge.fake' => false, 'pixelforge.base_url' => 'https://pixelforge.example.test']);
    $this->lines = [];
    $lines = &$this->lines;
    app()->instance(OperationalLogger::class, new OperationalLogger(new Redactor, function (string $line) use (&$lines) {
        $lines[] = $line;
    }));
});

test('fetches_pricing_once_when_no_snapshot_exists', function () {
    Http::fake(['*' => Http::response(PricingBody::recordedRawBody(), 200)]);

    $exit = Artisan::call('pricing:ensure');

    expect($exit)->toBe(0);
    expect(PricingSnapshot::query()->count())->toBe(1);
    expect(PricingSnapshot::query()->sole()->body['tokens']['per_reference_image'])->toBe(PricingBody::recorded()['tokens']['per_reference_image']);
    Http::assertSentCount(1);
});

test('does_nothing_when_a_snapshot_exists', function () {
    Http::fake(['*' => Http::response(PricingBody::recordedRawBody(), 200)]);
    PricingSnapshot::query()->create(['fetched_at' => now('UTC'), 'body' => PricingBody::recorded()]);

    $exit = Artisan::call('pricing:ensure');

    expect($exit)->toBe(0);
    expect(PricingSnapshot::query()->count())->toBe(1);
    Http::assertNothingSent();
});

test('a_failed_fetch_does_not_stop_startup', function (Closure $arrange, string $reason) {
    $arrange();

    $exit = Artisan::call('pricing:ensure');

    expect($exit)->toBe(0);
    expect(PricingSnapshot::query()->count())->toBe(0);
    $raw = array_values(array_filter($this->lines, fn (string $line) => json_decode($line, true)['type'] === 'pricing.startup_fetch_failed'));
    expect($raw)->toHaveCount(1);
    $line = json_decode($raw[0], true);
    expect($line['type'])->toBe('pricing.startup_fetch_failed');
    expect($line['reason'])->toBe($reason);
    expect($raw[0])->not->toContain('Pixelforge is temporarily overloaded')->not->toContain('api_error')->not->toContain('overloaded');
})->with([
    'provider answers 503' => [
        fn () => Http::fake(['*' => Http::response('{"error":{"type":"api_error","code":"overloaded","message":"Pixelforge is temporarily overloaded."}}', 503)]),
        'RuntimeException',
    ],
    'transport failure' => [
        fn () => Http::fake(['*' => fn () => throw new ConnectionException('cURL error 28: timed out')]),
        'RuntimeException',
    ],
    'database failure' => [
        function () {
            Http::fake(['*' => Http::response(PricingBody::recordedRawBody(), 200)]);
            DB::unprepared('create or replace function pricing_insert_fails() returns trigger as $$ begin raise exception \'insert refused\'; end; $$ language plpgsql');
            DB::unprepared('create trigger pricing_insert_fails before insert on pricing_snapshots for each row execute function pricing_insert_fails()');
        },
        'QueryException',
    ],
]);

test('entrypoint_fetches_pricing_before_supervisord', function () {
    $lines = file(base_path('docker/entrypoint.sh'), FILE_IGNORE_NEW_LINES);
    $ensure = array_search('php artisan pricing:ensure || true', $lines, true);
    $supervisord = null;
    foreach ($lines as $number => $line) {
        if (str_starts_with($line, 'exec /usr/bin/supervisord')) {
            $supervisord = $number;
        }
    }

    expect($ensure)->toBeInt();
    expect($supervisord)->toBeInt();
    expect($ensure)->toBeLessThan($supervisord);
});

test('startup_fetch_uses_a_five_second_timeout', function () {
    $timeout = null;
    Http::fake(function (Request $request, array $options) use (&$timeout) {
        $timeout = $options['timeout'] ?? null;

        return Http::response(PricingBody::recordedRawBody(), 200);
    });

    Artisan::call('pricing:ensure');

    expect($timeout)->toBe(5);
});

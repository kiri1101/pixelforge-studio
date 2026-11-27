<?php

use App\Pixelforge\ProviderResponse;
use App\Pixelforge\RequestBudget;
use App\Pixelforge\ResponseKind;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Redis;
use Symfony\Component\Process\Process;

covers(RequestBudget::class);

beforeEach(function () {
    Redis::connection('pixelforge')->flushdb();
    CarbonImmutable::setTestNow('2026-11-27T12:00:00Z');
    $this->budget = new RequestBudget;
    $this->reply = fn (?int $limit, ?int $remaining, int $status = 200, ?int $retryAfter = null) => new ProviderResponse(
        kind: $status === 429 ? ResponseKind::TemporaryRefusal : ResponseKind::Found,
        httpStatus: $status,
        body: null,
        retryAfter: $retryAfter,
        rateLimitLimit: $limit,
        rateLimitRemaining: $remaining,
        replayed: false,
    );
    $this->take = function (string $label, string $purpose, int $times) {
        for ($i = 0; $i < $times; $i++) {
            expect($this->budget->acquire($label, $purpose))->toBeTrue();
        }
    };
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

test('stricter_of_two_counts', function () {
    $this->budget->record('dev', ($this->reply)(60, 60));
    ($this->take)('dev', 'reconcile', 50);
    $this->budget->record('dev', ($this->reply)(60, 3));

    expect($this->budget->acquire('dev', 'submit'))->toBeFalse();
    ($this->take)('dev', 'reconcile', 3);
    expect($this->budget->acquire('dev', 'reconcile'))->toBeFalse();
    expect($this->budget->acquire('dev', 'submit'))->toBeFalse();
});

test('reserve_admits_only_reconcile_usage_probe', function () {
    $this->budget->record('dev', ($this->reply)(60, 60));
    ($this->take)('dev', 'reconcile', 49);

    expect($this->budget->acquire('dev', 'image'))->toBeTrue();
    expect($this->budget->acquire('dev', 'image'))->toBeFalse();
    ($this->take)('dev', 'submit', 5);
    expect($this->budget->acquire('dev', 'submit'))->toBeFalse();
    expect($this->budget->acquire('dev', 'image'))->toBeFalse();
    foreach (['reconcile', 'usage', 'probe', 'reconcile', 'reconcile'] as $purpose) {
        expect($this->budget->acquire('dev', $purpose))->toBeTrue();
    }
    foreach (['reconcile', 'usage', 'probe', 'submit', 'image'] as $purpose) {
        expect($this->budget->acquire('dev', $purpose))->toBeFalse();
    }
});

test('blocks_at_zero_until_window_passes', function () {
    $this->budget->record('dev', ($this->reply)(60, 60));
    ($this->take)('dev', 'reconcile', 60);

    expect($this->budget->acquire('dev', 'reconcile'))->toBeFalse();
    expect($this->budget->secondsUntilAvailable('dev'))->toBe(60);

    CarbonImmutable::setTestNow('2026-11-27T12:00:59Z');
    expect($this->budget->acquire('dev', 'reconcile'))->toBeFalse();
    expect($this->budget->secondsUntilAvailable('dev'))->toBe(1);

    CarbonImmutable::setTestNow('2026-11-27T12:01:01Z');
    expect($this->budget->secondsUntilAvailable('dev'))->toBe(0);
    expect($this->budget->acquire('dev', 'reconcile'))->toBeTrue();
});

test('waiting_time_rounds_up_to_whole_seconds', function () {
    $this->budget->record('dev', ($this->reply)(60, 60));
    ($this->take)('dev', 'reconcile', 60);

    CarbonImmutable::setTestNow('2026-11-27T12:00:58.999Z');
    expect($this->budget->secondsUntilAvailable('dev'))->toBe(2);

    CarbonImmutable::setTestNow('2026-11-27T12:00:59.600Z');
    expect($this->budget->secondsUntilAvailable('dev'))->toBe(1);
});

test('reserve_refusals_report_the_wait_for_the_purpose_threshold', function () {
    $this->budget->record('dev', ($this->reply)(60, null));
    ($this->take)('dev', 'reconcile', 30);
    CarbonImmutable::setTestNow('2026-11-27T12:00:10Z');
    ($this->take)('dev', 'reconcile', 25);

    expect($this->budget->acquire('dev', 'submit'))->toBeFalse();
    expect($this->budget->secondsUntilAvailable('dev', 'submit'))->toBe(50);
    expect($this->budget->secondsUntilAvailable('dev'))->toBe(0);
    expect($this->budget->secondsUntilAvailable('dev', 'reconcile'))->toBe(0);

    CarbonImmutable::setTestNow('2026-11-27T12:01:01Z');
    expect($this->budget->secondsUntilAvailable('dev', 'submit'))->toBe(0);
    expect($this->budget->acquire('dev', 'submit'))->toBeTrue();
});

test('image_refusals_wait_for_the_entry_that_frees_the_reserve', function () {
    $this->budget->record('dev', ($this->reply)(60, null));
    ($this->take)('dev', 'reconcile', 1);
    CarbonImmutable::setTestNow('2026-11-27T12:00:05Z');
    ($this->take)('dev', 'reconcile', 1);
    CarbonImmutable::setTestNow('2026-11-27T12:00:10Z');
    ($this->take)('dev', 'reconcile', 49);

    expect($this->budget->acquire('dev', 'image'))->toBeFalse();
    expect($this->budget->secondsUntilAvailable('dev', 'image'))->toBe(55);
    expect($this->budget->secondsUntilAvailable('dev', 'submit'))->toBe(0);
});

test('without_a_purpose_one_remaining_call_means_available_now', function () {
    $this->budget->record('dev', ($this->reply)(60, null));
    ($this->take)('dev', 'reconcile', 59);

    expect($this->budget->secondsUntilAvailable('dev'))->toBe(0);
});

test('header_remaining_of_zero_waits_for_the_window', function () {
    $this->budget->record('dev', ($this->reply)(60, 0));

    expect($this->budget->acquire('dev', 'probe'))->toBeFalse();
    expect($this->budget->secondsUntilAvailable('dev'))->toBe(60);

    CarbonImmutable::setTestNow('2026-11-27T12:01:01Z');
    expect($this->budget->acquire('dev', 'probe'))->toBeTrue();
});

test('retry_after_blocks_the_label_until_it_passes', function () {
    $this->budget->record('dev', ($this->reply)(60, 40, 429, 30));

    expect($this->budget->acquire('dev', 'probe'))->toBeFalse();
    expect($this->budget->secondsUntilAvailable('dev'))->toBe(30);

    CarbonImmutable::setTestNow('2026-11-27T12:00:29.980Z');
    expect($this->budget->acquire('dev', 'probe'))->toBeFalse();
    expect($this->budget->secondsUntilAvailable('dev'))->toBe(1);

    CarbonImmutable::setTestNow('2026-11-27T12:00:31Z');
    expect($this->budget->secondsUntilAvailable('dev'))->toBe(0);
    expect($this->budget->acquire('dev', 'probe'))->toBeTrue();
});

test('retry_after_on_503_blocks_too', function () {
    $this->budget->record('dev', new ProviderResponse(ResponseKind::TemporaryRefusal, 503, null, 20, null, null, false));

    expect($this->budget->acquire('dev', 'probe'))->toBeFalse();
    expect($this->budget->secondsUntilAvailable('dev'))->toBe(20);
});

test('retry_after_on_other_statuses_is_ignored', function () {
    $this->budget->record('dev', ($this->reply)(60, 40, 200, 30));

    expect($this->budget->acquire('dev', 'probe'))->toBeTrue();
});

test('availability_waits_for_the_longer_of_window_and_retry_after', function () {
    $this->budget->record('dev', ($this->reply)(60, 60));
    ($this->take)('dev', 'reconcile', 60);

    CarbonImmutable::setTestNow('2026-11-27T12:00:50Z');
    $this->budget->record('dev', ($this->reply)(60, 5, 429, 30));
    expect($this->budget->secondsUntilAvailable('dev'))->toBe(30);

    Redis::connection('pixelforge')->flushdb();
    CarbonImmutable::setTestNow('2026-11-27T12:00:00Z');
    $this->budget->record('dev', ($this->reply)(60, 60));
    ($this->take)('dev', 'reconcile', 60);
    CarbonImmutable::setTestNow('2026-11-27T12:00:50Z');
    $this->budget->record('dev', ($this->reply)(60, 5, 429, 5));
    expect($this->budget->secondsUntilAvailable('dev'))->toBe(10);
});

test('adopts_header_limit', function () {
    $this->budget->record('dev', ($this->reply)(30, 30));
    CarbonImmutable::setTestNow('2026-11-27T12:01:01Z');

    ($this->take)('dev', 'reconcile', 30);
    expect($this->budget->acquire('dev', 'reconcile'))->toBeFalse();
});

test('missing_keys_start_with_allowance_of_ten', function () {
    ($this->take)('dev', 'reconcile', 10);

    expect($this->budget->acquire('dev', 'submit'))->toBeFalse();
    expect($this->budget->acquire('dev', 'reconcile'))->toBeFalse();
});

test('budgets_are_per_label', function () {
    ($this->take)('dev', 'reconcile', 10);
    $this->budget->record('dev', ($this->reply)(60, 5, 429, 30));

    expect($this->budget->acquire('dev', 'reconcile'))->toBeFalse();
    ($this->take)('test', 'reconcile', 10);
    expect($this->budget->acquire('test', 'reconcile'))->toBeFalse();
    expect($this->budget->secondsUntilAvailable('prod'))->toBe(0);
});

test('unknown_purpose_is_rejected', function () {
    expect(fn () => $this->budget->acquire('dev', 'bulk'))->toThrow(InvalidArgumentException::class);
});

test('concurrent_acquires_never_exceed_the_allowance', function () {
    CarbonImmutable::setTestNow();
    $start = microtime(true) + 6;
    $code = '$t = '.$start.'; while (microtime(true) < $t) {} $n = 0; $b = new App\Pixelforge\RequestBudget; for ($i = 0; $i < 20; $i++) { if ($b->acquire("dev", "reconcile")) { $n++; } } echo "WON=".$n.";";';
    $env = [
        'APP_ENV' => 'testing',
        'DB_DATABASE' => config('database.connections.pgsql.database'),
        'DB_USERNAME' => 'pf_owner',
        'OPERATIONAL_LOG_STREAM' => '/dev/null',
        'REDIS_BUDGET_DB' => (string) config('database.redis.pixelforge.database'),
    ];
    $workers = [];
    foreach (range(1, 12) as $_) {
        $process = new Process([PHP_BINARY, 'artisan', 'tinker', '--execute='.$code], base_path(), $env);
        $process->setTimeout(240);
        $process->start();
        $workers[] = $process;
    }
    $won = 0;
    foreach ($workers as $process) {
        $process->wait();
        expect($process->getExitCode())->toBe(0, $process->getOutput().$process->getErrorOutput());
        expect($process->getOutput())->toMatch('/WON=\d+;/');
        preg_match('/WON=(\d+);/', $process->getOutput(), $m);
        $won += (int) $m[1];
    }

    expect($won)->toBe(10);
});

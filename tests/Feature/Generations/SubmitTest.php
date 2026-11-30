<?php

use App\Flags\AppFlags;
use App\Generations\Generation;
use App\Generations\Status;
use App\Generations\SubmissionRules;
use App\Http\Controllers\GenerationController;
use App\Jobs\SubmitGeneration;
use App\Models\User;
use App\Pricing\PricingSnapshot;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Support\PricingBody;

uses(DatabaseMigrations::class);

covers(SubmissionRules::class, GenerationController::class);

beforeEach(function () {
    Queue::fake();
    Redis::connection('pixelforge')->flushdb();
    $this->travelTo(CarbonImmutable::parse('2026-11-30 12:00:00', 'UTC'));
    PricingSnapshot::query()->create(['fetched_at' => now('UTC'), 'body' => PricingBody::recorded()]);
    $this->user = User::factory()->create();

    $this->msg = [
        'paused' => 'Generation is temporarily unavailable.',
        'block' => "Today's capacity is used up; it resets at 00:00 UTC.",
        'reserve' => "Today's capacity is reserved; it resets at 00:00 UTC.",
        'daily' => "You've reached today's limit of 20 images.",
        'active' => 'You have 2 images in progress…',
        'rate' => "You're sending too fast…",
        'prices' => 'Prices are loading. Please try again in a moment.',
    ];
    $this->payload = fn (array $override = []) => $override + [
        'prompt' => 'A lighthouse at dawn, oil on canvas',
        'size' => '1024x1024',
        'quality' => 'medium',
        'reference_images' => [],
        'client_submission_id' => (string) Str::uuid(),
    ];
    $this->submit = fn (array $override = [], ?User $as = null) => $this->actingAs($as ?? $this->user)->postJson('/generations', ($this->payload)($override));
    $this->refused = function (string $text, array $override = [], ?User $as = null) {
        $before = Generation::query()->count();
        ($this->submit)($override, $as)->assertStatus(422)->assertJsonValidationErrors(['submission' => $text]);
        expect(Generation::query()->count())->toBe($before);
    };
    $this->accepted = function (array $override = [], ?User $as = null) {
        $before = Generation::query()->count();
        $response = ($this->submit)($override, $as);
        expect($response->status())->toBeIn([200, 302]);
        expect(Generation::query()->count())->toBe($before + 1);
    };
    $this->rows = fn (int $count, array $attributes = [], ?User $owner = null) => Generation::factory()
        ->count($count)
        ->for($owner ?? $this->user)
        ->create($attributes + ['status' => Status::Succeeded]);
    $this->finish = fn () => Generation::query()->where('user_id', $this->user->id)->update(['status' => Status::Succeeded->value]);
    $this->flag = fn (string $key) => app(AppFlags::class)->set($key, CarbonImmutable::now('UTC')->addHour(), 'system');
    $this->workerEnv = fn () => [
        'APP_ENV' => 'testing',
        'APP_KEY' => config('app.key'),
        'DB_DATABASE' => config('database.connections.pgsql.database'),
        'DB_USERNAME' => 'pf_owner',
        'OPERATIONAL_LOG_STREAM' => '/dev/null',
        'CACHE_STORE' => 'array',
        'SESSION_DRIVER' => 'array',
        'PIXELFORGE_FAKE' => 'true',
        'QUEUE_CONNECTION' => 'redis',
        'REDIS_DB' => (string) config('database.redis.pixelforge.database'),
    ];
    $this->worker = function (int $userId, array $payload, float $startAt) {
        $code = 'Illuminate\Support\Facades\Auth::guard("web")->setUser(App\Models\User::findOrFail('.$userId.'));'
            .'while (microtime(true) < '.var_export($startAt, true).') { usleep(500); }'
            .'$r = app(Illuminate\Contracts\Http\Kernel::class)->handle(Illuminate\Http\Request::create("/generations", "POST", '.var_export($payload, true).', [], [], ["HTTP_ACCEPT" => "application/json"]));'
            .'echo "STATUS=".$r->getStatusCode();';
        $process = new Process([PHP_BINARY, 'artisan', 'tinker', '--execute='.$code], base_path(), ($this->workerEnv)());
        $process->setTimeout(240);
        $process->start();

        return $process;
    };
});

afterEach(function () {
    DB::purge('user_lock_holder');
    DB::purge('competitor');
});

test('duplicate_submission_returns_original_before_rules', function () {
    ($this->rows)(2, ['status' => Status::Processing]);
    $original = ($this->rows)(1, ['status' => Status::Queued, 'client_submission_id' => '0b6f2c52-3f0e-4d3c-9d55-6a1f6f7b6a11'])->first();
    expect(Generation::query()->active()->where('user_id', $this->user->id)->count())->toBe(3);

    $response = ($this->submit)(['client_submission_id' => '0b6f2c52-3f0e-4d3c-9d55-6a1f6f7b6a11', 'prompt' => 'a different prompt']);

    expect($response->status())->toBeIn([200, 302]);
    expect(Generation::query()->count())->toBe(3);
    expect(Generation::query()->whereKey($original->id)->value('prompt'))->toBe('A lighthouse at dawn, oil on canvas');
});

test('duplicate_is_returned_even_when_paused_blocked_and_without_prices', function () {
    ($this->rows)(1, ['status' => Status::Queued, 'client_submission_id' => '0b6f2c52-3f0e-4d3c-9d55-6a1f6f7b6a11']);
    ($this->flag)('paused:dev');
    ($this->flag)('daily_block:dev');
    PricingSnapshot::query()->delete();

    $response = ($this->submit)(['client_submission_id' => '0b6f2c52-3f0e-4d3c-9d55-6a1f6f7b6a11']);

    expect($response->status())->toBeIn([200, 302]);
    expect(Generation::query()->count())->toBe(1);
});

test('same_client_submission_id_from_another_user_is_not_a_duplicate', function () {
    ($this->rows)(1, ['client_submission_id' => '0b6f2c52-3f0e-4d3c-9d55-6a1f6f7b6a11'], User::factory()->create());

    ($this->accepted)(['client_submission_id' => '0b6f2c52-3f0e-4d3c-9d55-6a1f6f7b6a11']);

    expect(Generation::query()->where('user_id', $this->user->id)->count())->toBe(1);
});

test('concurrent_submissions_respect_dedupe_and_active_cap', function () {
    $ids = [(string) Str::uuid(), (string) Str::uuid(), (string) Str::uuid(), (string) Str::uuid()];
    $requests = [$ids[0], $ids[1], $ids[1], $ids[2], $ids[3]];
    $startAt = microtime(true) + 12;

    $workers = [];
    foreach ($requests as $id) {
        $workers[] = ($this->worker)($this->user->id, ($this->payload)(['client_submission_id' => $id]), $startAt);
    }
    $statuses = [];
    foreach ($workers as $process) {
        $process->wait();
        expect($process->getExitCode())->toBe(0, $process->getOutput().$process->getErrorOutput());
        $statuses[] = $process->getOutput();
    }

    foreach ($statuses as $output) {
        expect($output)->toMatch('/STATUS=(302|422)/');
    }
    expect(Generation::query()->active()->where('user_id', $this->user->id)->count())->toBe(2);
    expect(Generation::query()->count())->toBe(2);
    foreach ($ids as $id) {
        expect(Generation::query()->where('client_submission_id', $id)->count())->toBeLessThanOrEqual(1);
    }
});

test('user_lock_is_held_in_the_two_key_form_keyed_by_the_user', function () {
    config(['database.connections.user_lock_holder' => config('database.connections.pgsql')]);
    $holder = DB::connection('user_lock_holder');
    $holder->beginTransaction();
    $holder->select('select pg_advisory_xact_lock(?::int, ?::int)', [SubmissionRules::USER_LOCK, $this->user->id]);

    $worker = ($this->worker)($this->user->id, ($this->payload)(), microtime(true));
    $deadline = microtime(true) + 90;
    $waiting = 0;
    while ($waiting < 1 && microtime(true) < $deadline && $worker->isRunning()) {
        usleep(100_000);
        $waiting = DB::selectOne('select count(*) as c from pg_locks where locktype = ? and not granted and classid::bigint = ? and objsubid = 2 and objid::bigint = ?', ['advisory', SubmissionRules::USER_LOCK, $this->user->id])->c;
    }
    $rowsWhileHeld = Generation::query()->count();
    $holder->commit();
    $worker->wait();

    expect($worker->getExitCode())->toBe(0, $worker->getOutput().$worker->getErrorOutput());
    expect($waiting)->toBe(1);
    expect($rowsWhileHeld)->toBe(0);
    expect(Generation::query()->count())->toBe(1);
});

test('paused_label_is_refused', function () {
    ($this->flag)('paused:dev');

    ($this->refused)($this->msg['paused']);
});

test('pause_on_another_label_does_not_refuse', function () {
    ($this->flag)('paused:prod');

    ($this->accepted)();
});

test('daily_block_is_refused', function () {
    ($this->flag)('daily_block:dev');

    ($this->refused)($this->msg['block']);
});

test('reserve_at_400_is_refused', function () {
    $other = User::factory()->create();
    ($this->rows)(400, ['sent_at' => now('UTC')], $other);

    ($this->refused)($this->msg['reserve']);
});

test('reserve_below_400_is_accepted', function () {
    $other = User::factory()->create();
    ($this->rows)(399, ['sent_at' => now('UTC')], $other);

    ($this->accepted)();
});

test('reserve_counts_only_this_label_and_only_rows_sent_today_utc', function (array $attributes) {
    $other = User::factory()->create();
    ($this->rows)(400, $attributes, $other);

    ($this->accepted)();
})->with([
    'another label' => [['api_key_label' => 'prod', 'sent_at' => CarbonImmutable::parse('2026-11-30 12:00:00', 'UTC')]],
    'sent just before midnight yesterday' => [['sent_at' => CarbonImmutable::parse('2026-11-29 23:59:59.999999', 'UTC')]],
    'created today but never sent' => [['sent_at' => null]],
]);

test('daily_cap_of_20_is_refused', function () {
    ($this->rows)(20, ['created_at' => now('UTC')]);

    ($this->refused)($this->msg['daily']);
});

test('daily_cap_counts_created_rows_of_this_user_today_only', function (string $case) {
    match ($case) {
        '19 today' => ($this->rows)(19),
        '20 created just before midnight yesterday' => ($this->rows)(20, ['created_at' => CarbonImmutable::parse('2026-11-29 23:59:59.999999', 'UTC')]),
        '20 of another user' => ($this->rows)(20, [], User::factory()->create()),
    };

    ($this->accepted)();
})->with(['19 today', '20 created just before midnight yesterday', '20 of another user']);

test('active_cap_of_2_is_refused', function () {
    ($this->rows)(1, ['status' => Status::Pending]);
    ($this->rows)(1, ['status' => Status::Processing]);

    ($this->refused)($this->msg['active']);
});

test('active_cap_counts_only_active_rows_of_this_user', function (string $case) {
    match ($case) {
        '1 active' => ($this->rows)(1, ['status' => Status::Queued]),
        '2 failed' => ($this->rows)(2, ['status' => Status::Failed, 'failure_code' => 'app_error', 'failure_source' => 'local']),
        '2 active of another user' => ($this->rows)(2, ['status' => Status::Queued], User::factory()->create()),
    };

    ($this->accepted)();
})->with(['1 active', '2 failed', '2 active of another user']);

test('rate_of_10_a_minute_refuses_the_eleventh_accepted_submission', function () {
    foreach (range(1, 10) as $_) {
        ($this->accepted)();
        ($this->finish)();
    }

    ($this->refused)($this->msg['rate']);
});

test('rate_allowance_renews_after_a_minute', function () {
    foreach (range(1, 10) as $_) {
        ($this->accepted)();
        ($this->finish)();
    }
    $this->travel(61)->seconds();

    ($this->accepted)();
});

test('refusals_and_duplicates_never_use_the_rate_allowance', function () {
    ($this->accepted)(['client_submission_id' => '0b6f2c52-3f0e-4d3c-9d55-6a1f6f7b6a11']);
    ($this->finish)();
    foreach (range(1, 10) as $_) {
        expect(($this->submit)(['client_submission_id' => '0b6f2c52-3f0e-4d3c-9d55-6a1f6f7b6a11'])->status())->toBeIn([200, 302]);
    }
    ($this->flag)('paused:dev');
    foreach (range(1, 10) as $_) {
        ($this->refused)($this->msg['paused']);
    }
    app(AppFlags::class)->clear('paused:dev', 'system');

    foreach (range(1, 9) as $_) {
        ($this->accepted)();
        ($this->finish)();
    }

    ($this->refused)($this->msg['rate']);
});

test('a_rate_refusal_does_not_extend_its_own_window', function () {
    foreach (range(1, 10) as $_) {
        ($this->accepted)();
        ($this->finish)();
    }
    foreach (range(1, 5) as $_) {
        ($this->refused)($this->msg['rate']);
    }
    $this->travel(61)->seconds();

    ($this->accepted)();
});

test('rules_apply_in_order', function () {
    $other = User::factory()->create();
    $reserve = ($this->rows)(400, ['sent_at' => now('UTC')], $other);
    ($this->rows)(2, ['status' => Status::Processing, 'created_at' => now('UTC')]);
    $done = ($this->rows)(18, ['created_at' => now('UTC')]);
    ($this->flag)('paused:dev');
    ($this->flag)('daily_block:dev');

    ($this->refused)($this->msg['paused']);
    app(AppFlags::class)->clear('paused:dev', 'system');
    ($this->refused)($this->msg['block']);
    app(AppFlags::class)->clear('daily_block:dev', 'system');
    ($this->refused)($this->msg['reserve']);
    Generation::query()->whereIn('id', $reserve->pluck('id'))->delete();
    ($this->refused)($this->msg['daily']);
    Generation::query()->whereKey($done->first()->id)->delete();
    ($this->refused)($this->msg['active']);
});

test('no_pricing_snapshot_refuses_before_rules', function () {
    PricingSnapshot::query()->delete();
    ($this->flag)('paused:dev');

    foreach (range(1, 11) as $_) {
        ($this->refused)($this->msg['prices']);
    }
    app(AppFlags::class)->clear('paused:dev', 'system');
    PricingSnapshot::query()->create(['fetched_at' => now('UTC'), 'body' => PricingBody::recorded()]);

    foreach (range(1, 10) as $_) {
        ($this->accepted)();
        ($this->finish)();
    }
    ($this->refused)($this->msg['rate']);
});

test('operators_exempt_from_reserve_only', function () {
    $this->user->forceFill(['is_operator' => true])->save();
    $other = User::factory()->create();
    ($this->rows)(400, ['sent_at' => now('UTC')], $other);

    ($this->accepted)();
    ($this->finish)();

    ($this->flag)('paused:dev');
    ($this->refused)($this->msg['paused']);
    app(AppFlags::class)->clear('paused:dev', 'system');
    ($this->flag)('daily_block:dev');
    ($this->refused)($this->msg['block']);
    app(AppFlags::class)->clear('daily_block:dev', 'system');

    ($this->rows)(1, ['status' => Status::Processing]);
    ($this->rows)(1, ['status' => Status::Processing]);
    ($this->refused)($this->msg['active']);
    Generation::query()->where('status', Status::Processing->value)->delete();

    ($this->rows)(19, ['created_at' => now('UTC')]);
    ($this->refused)($this->msg['daily']);
});

test('operators_are_rate_limited', function () {
    $this->user->forceFill(['is_operator' => true])->save();

    foreach (range(1, 10) as $_) {
        ($this->accepted)();
        ($this->finish)();
    }

    ($this->refused)($this->msg['rate']);
});

test('non_operators_are_refused_by_the_reserve', function () {
    $this->user->forceFill(['is_operator' => false])->save();
    ($this->rows)(400, ['sent_at' => now('UTC')], User::factory()->create());

    ($this->refused)($this->msg['reserve']);
});

test('prompt_limit_counts_codepoints', function () {
    ($this->accepted)(['prompt' => str_repeat('😀', 4000)]);
    expect(strlen(str_repeat('😀', 4000)))->toBe(16000);
    expect(Generation::query()->sole()->prompt)->toBe(str_repeat('😀', 4000));
    ($this->finish)();

    ($this->submit)(['prompt' => str_repeat('😀', 4001)])->assertStatus(422)->assertJsonValidationErrors('prompt');
    ($this->submit)(['prompt' => str_repeat('a', 4001)])->assertStatus(422)->assertJsonValidationErrors('prompt');
    expect(Generation::query()->count())->toBe(1);
});

test('prompt_of_4000_ascii_characters_is_accepted', function () {
    ($this->accepted)(['prompt' => str_repeat('a', 4000)]);
});

test('reference_urls_are_strictly_validated', function (array $references, string $errorKey) {
    ($this->submit)(['reference_images' => $references])->assertStatus(422)->assertJsonValidationErrors($errorKey);

    expect(Generation::query()->count())->toBe(0);
    expect(DB::table('audit_events')->where('type', 'generation.transition')->count())->toBe(0);
})->with([
    'javascript scheme' => [['javascript:alert(1)'], 'reference_images.0'],
    'data scheme' => [['data:text/plain;base64,AAAA'], 'reference_images.0'],
    'ftp scheme' => [['ftp://example.com/a.png'], 'reference_images.0'],
    'no host' => [['https://'], 'reference_images.0'],
    '2049 characters' => [['https://example.com/'.str_repeat('a', 2049 - strlen('https://example.com/'))], 'reference_images.0'],
    'five urls' => [[
        'https://example.com/1.png', 'https://example.com/2.png', 'https://example.com/3.png',
        'https://example.com/4.png', 'https://example.com/5.png',
    ], 'reference_images'],
]);

test('four_http_and_https_references_of_2048_characters_are_accepted', function () {
    $long = 'https://example.com/'.str_repeat('a', 2048 - strlen('https://example.com/'));
    expect(strlen($long))->toBe(2048);

    ($this->accepted)(['reference_images' => [$long, 'http://example.com/b.png', 'https://example.com/c.png', 'https://example.com/d.png']]);

    expect(Generation::query()->sole()->reference_images)->toBe([$long, 'http://example.com/b.png', 'https://example.com/c.png', 'https://example.com/d.png']);
});

test('other_fields_are_validated', function (array $override, string $errorKey) {
    ($this->submit)($override)->assertStatus(422)->assertJsonValidationErrors($errorKey);

    expect(Generation::query()->count())->toBe(0);
})->with([
    'size outside the three' => [['size' => '512x512'], 'size'],
    'quality outside the three' => [['quality' => 'ultra'], 'quality'],
    'client_submission_id not a uuid' => [['client_submission_id' => 'not-a-uuid'], 'client_submission_id'],
    'prompt empty' => [['prompt' => ''], 'prompt'],
    'references not an array' => [['reference_images' => 'https://example.com/a.png'], 'reference_images'],
]);

test('every_size_and_quality_is_accepted', function (string $size, string $quality) {
    ($this->accepted)(['size' => $size, 'quality' => $quality]);

    $row = Generation::query()->sole();
    expect($row->size)->toBe($size);
    expect($row->quality)->toBe($quality);
})->with([
    ['1024x1024', 'low'], ['1536x1024', 'medium'], ['1024x1536', 'high'],
]);

test('row_stores_active_label_and_markup', function () {
    config(['pixelforge.active_label' => 'prod']);
    $id = (string) Str::uuid();
    $prompt = str_repeat('a', 400);

    ($this->accepted)(['client_submission_id' => $id, 'prompt' => $prompt, 'size' => '1536x1024', 'quality' => 'high', 'reference_images' => ['https://example.com/a.png', 'https://example.com/b.png']]);

    $row = Generation::query()->sole();
    expect($row->user_id)->toBe($this->user->id);
    expect($row->client_submission_id)->toBe($id);
    expect($row->api_key_label)->toBe('prod');
    expect(DB::table('generations')->value('markup'))->toBe('1.25');
    expect($row->prompt)->toBe($prompt);
    expect($row->reference_images)->toBe(['https://example.com/a.png', 'https://example.com/b.png']);
    expect($row->estimate_max_usd->isEqualTo(BigDecimal::of('0.46734375')))->toBeTrue();
    expect($row->estimate_min_usd->isEqualTo(BigDecimal::of('0.35778125')))->toBeTrue();
});

test('accepted_row_is_inserted_pending_and_dispatched_after_commit', function () {
    ($this->accepted)();

    $row = Generation::query()->sole();
    expect($row->status)->toBe(Status::Submitting);
    Queue::assertPushed(SubmitGeneration::class, 1);
    Queue::assertPushed(SubmitGeneration::class, fn (SubmitGeneration $job) => $job->generationId === $row->id);
});

test('refusal_dispatches_nothing', function () {
    ($this->flag)('paused:dev');

    ($this->refused)($this->msg['paused']);

    Queue::assertNothingPushed();
});

test('submit_writes_pending_evidence_with_the_prompt', function () {
    $references = ['https://example.com/a.png', 'https://example.com/b.png'];
    ($this->accepted)(['prompt' => 'evidence prompt text', 'reference_images' => $references]);

    $row = Generation::query()->sole();
    $event = DB::table('audit_events')->where('type', 'generation.transition')->where('generation_id', $row->id)->first();
    expect($event)->not->toBeNull();
    $payload = json_decode($event->payload, true);
    expect($payload['from'])->toBeNull();
    expect($payload['to'])->toBe('pending');
    expect($payload['via'])->toBe('submit');
    expect($payload['prompt'] ?? null)->toBe('evidence prompt text');
    expect($payload['reference_images'] ?? null)->toBe($references);
});

test('no_pixelforge_call_during_request', function () {
    config(['pixelforge.fake' => false, 'pixelforge.base_url' => 'https://pixelforge.example.test']);
    Http::fake();

    ($this->accepted)();

    Http::assertNothingSent();
});

test('duplicate_submission_does_not_dispatch', function () {
    $row = ($this->rows)(1, ['status' => Status::Pending, 'client_submission_id' => '0b6f2c52-3f0e-4d3c-9d55-6a1f6f7b6a11'])->first();

    $response = ($this->submit)(['client_submission_id' => '0b6f2c52-3f0e-4d3c-9d55-6a1f6f7b6a11']);

    expect($response->status())->toBeIn([200, 302]);
    expect(Generation::query()->findOrFail($row->id)->status)->toBe(Status::Pending);
    Queue::assertNothingPushed();
});

test('reference_images_are_stored_as_a_list', function () {
    ($this->accepted)(['reference_images' => ['first' => 'https://example.com/a.png', 'second' => 'https://example.com/b.png']]);

    expect(Generation::query()->sole()->reference_images)->toBe(['https://example.com/a.png', 'https://example.com/b.png']);
    expect(DB::table('generations')->value('reference_images'))->toBe('["https://example.com/a.png", "https://example.com/b.png"]');
});

test('unique_violation_from_a_competing_submission_returns_the_existing_row', function () {
    $id = '0b6f2c52-3f0e-4d3c-9d55-6a1f6f7b6a11';
    config(['database.connections.competitor' => config('database.connections.pgsql')]);
    $userId = $this->user->id;
    Generation::creating(function () use ($id, $userId) {
        DB::connection('competitor')->table('generations')->insert([
            'id' => (string) Str::uuid(),
            'user_id' => $userId,
            'client_submission_id' => $id,
            'api_key_label' => 'dev',
            'prompt' => 'competing prompt',
            'size' => '1024x1024',
            'quality' => 'medium',
            'reference_images' => '[]',
            'status' => 'pending',
            'markup' => '1.25',
            'estimate_min_usd' => '0.05',
            'estimate_max_usd' => '0.09',
            'created_at' => now('UTC')->format('Y-m-d H:i:s.uP'),
            'updated_at' => now('UTC')->format('Y-m-d H:i:s.uP'),
        ]);
    });

    $response = ($this->submit)(['client_submission_id' => $id, 'prompt' => 'losing prompt']);

    expect($response->status())->toBeIn([200, 302]);
    expect(Generation::query()->count())->toBe(1);
    expect(Generation::query()->sole()->prompt)->toBe('competing prompt');
    expect(DB::table('audit_events')->where('type', 'generation.transition')->count())->toBe(0);
    Queue::assertNothingPushed();
});

test('an_unrelated_unique_violation_is_not_swallowed', function () {
    $taken = ($this->rows)(1, [], User::factory()->create())->first();
    Generation::creating(function (Generation $generation) use ($taken) {
        $generation->id = $taken->id;
    });
    $this->withoutExceptionHandling();

    expect(fn () => ($this->submit)())->toThrow(UniqueConstraintViolationException::class);

    expect(Generation::query()->count())->toBe(1);
    expect(DB::table('audit_events')->where('type', 'generation.transition')->count())->toBe(0);
    Queue::assertNothingPushed();
});

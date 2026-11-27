<?php

use App\Audit\AuditLog;
use App\Flags\AppFlags;
use App\Generations\Dispatcher;
use App\Generations\Generation;
use App\Generations\Status;
use App\Jobs\SubmitGeneration;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Symfony\Component\Process\Process;

uses(DatabaseMigrations::class);

covers(Dispatcher::class);

beforeEach(function () {
    Queue::fake();
    $this->rows = function (string $label, Status $status, int $count, array $extra = []) {
        return Generation::factory()->count($count)->create(['api_key_label' => $label, 'status' => $status] + $extra);
    };
    $this->workerEnv = fn () => [
        'APP_ENV' => 'testing',
        'DB_DATABASE' => config('database.connections.pgsql.database'),
        'DB_USERNAME' => 'pf_owner',
        'OPERATIONAL_LOG_STREAM' => '/dev/null',
        'QUEUE_CONNECTION' => 'redis',
        'REDIS_DB' => (string) config('database.redis.pixelforge.database'),
    ];
});

afterEach(function () {
    DB::purge('gate_holder');
    DB::unprepared('DROP TRIGGER IF EXISTS refuse_second_grant ON audit_events; DROP FUNCTION IF EXISTS refuse_second_grant();');
});

test('never_more_than_three_slots_per_label_under_concurrency', function () {
    Redis::connection('pixelforge')->flushdb();
    ($this->rows)('prod', Status::Pending, 10);
    config(['database.connections.gate_holder' => config('database.connections.pgsql')]);
    $holder = DB::connection('gate_holder');
    $holder->beginTransaction();
    $holder->select('select pg_advisory_xact_lock(1100000100::int, hashtext(?))', ['prod']);

    $workers = [];
    foreach (range(1, 6) as $_) {
        $process = new Process([PHP_BINARY, 'artisan', 'dispatcher:run'], base_path(), ($this->workerEnv)());
        $process->setTimeout(240);
        $process->start();
        $workers[] = $process;
    }
    $deadline = microtime(true) + 90;
    $waiting = 0;
    while ($waiting < 6 && microtime(true) < $deadline && array_filter($workers, fn (Process $w) => $w->isRunning()) !== []) {
        usleep(100_000);
        $waiting = DB::selectOne("select count(*) as c from pg_locks where locktype = 'advisory' and not granted and classid = 1100000100 and objsubid = 2")->c;
    }

    $slotsWhileHeld = Generation::query()->slot()->count();
    $holder->commit();
    foreach ($workers as $process) {
        $process->wait();
        expect($process->getExitCode())->toBe(0, $process->getOutput().$process->getErrorOutput());
    }

    expect($slotsWhileHeld)->toBe(0);
    expect($waiting)->toBe(6);
    expect(Generation::query()->slot()->count())->toBe(3);
    expect(Generation::query()->where('status', Status::Pending->value)->count())->toBe(7);
    expect(Redis::connection('pixelforge')->llen('queues:submissions'))->toBe(3);
});

test('slot_gate_lock_does_not_share_the_chain_lock_space', function () {
    $parked = Generation::factory()->create(['api_key_label' => 'prod', 'status' => Status::Unconfirmed, 'parked_at' => '2026-11-26T00:00:00Z']);
    ($this->rows)('prod', Status::Processing, 3);

    $held = DB::transaction(function () use ($parked) {
        $granted = app(Dispatcher::class)->grantResend($parked->id);

        return [$granted, DB::select("select classid::bigint as classid, objid::bigint as objid, objsubid, objid = hashtext('prod')::bigint & 4294967295 as is_label from pg_locks where locktype = 'advisory' and pid = pg_backend_pid()")];
    });

    expect($held[0])->toBeFalse();
    expect($held[1])->toHaveCount(1);
    expect($held[1][0]->objsubid)->toBe(2);
    expect($held[1][0]->classid)->toBe(1100000100);
    expect($held[1][0]->is_label)->toBeTrue();
    expect(AuditLog::CHAIN_LOCK)->toBe(5200000001);
});

test('fifo_order', function () {
    $ids = [];
    foreach (['2026-11-27T10:03:00Z', '2026-11-27T10:01:00Z', '2026-11-27T10:04:00Z', '2026-11-27T10:00:00Z', '2026-11-27T10:02:00Z'] as $at) {
        $ids[$at] = Generation::factory()->create(['api_key_label' => 'prod', 'created_at' => $at])->id;
    }

    $granted = app(Dispatcher::class)->run();

    expect($granted)->toBe(3);
    $submitting = Generation::query()->where('status', Status::Submitting->value)->pluck('id')->all();
    expect($submitting)->toEqualCanonicalizing([$ids['2026-11-27T10:00:00Z'], $ids['2026-11-27T10:01:00Z'], $ids['2026-11-27T10:02:00Z']]);
    Queue::assertPushed(SubmitGeneration::class, 3);
    foreach ($submitting as $id) {
        Queue::assertPushed(SubmitGeneration::class, fn (SubmitGeneration $job) => $job->generationId === $id && $job->queue === 'submissions');
    }
});

test('parked_unconfirmed_does_not_hold_a_slot', function () {
    ($this->rows)('prod', Status::Unconfirmed, 3, ['parked_at' => '2026-11-26T00:00:00Z']);
    ($this->rows)('prod', Status::Pending, 4);

    expect(app(Dispatcher::class)->run())->toBe(3);

    expect(Generation::query()->where('status', Status::Submitting->value)->count())->toBe(3);
    expect(Generation::query()->where('status', Status::Pending->value)->count())->toBe(1);
});

test('an_unparked_unconfirmed_row_holds_a_slot', function () {
    ($this->rows)('prod', Status::Unconfirmed, 3);
    ($this->rows)('prod', Status::Pending, 2);

    expect(app(Dispatcher::class)->run())->toBe(0);

    Queue::assertNothingPushed();
});

test('paused_or_blocked_label_dispatches_nothing', function (string $flag) {
    ($this->rows)('prod', Status::Pending, 2);
    ($this->rows)('test', Status::Pending, 1);
    app(AppFlags::class)->set("{$flag}:prod", CarbonImmutable::now('UTC')->addHour(), 'system');

    expect(app(Dispatcher::class)->run())->toBe(1);

    expect(Generation::query()->where('api_key_label', 'prod')->where('status', Status::Pending->value)->count())->toBe(2);
    expect(Generation::query()->where('api_key_label', 'test')->where('status', Status::Submitting->value)->count())->toBe(1);
    Queue::assertPushed(SubmitGeneration::class, 1);
})->with(['paused', 'daily_block']);

test('labels_are_independent', function () {
    ($this->rows)('prod', Status::Processing, 3);
    ($this->rows)('prod', Status::Pending, 1);
    ($this->rows)('test', Status::Pending, 4);

    expect(app(Dispatcher::class)->run())->toBe(3);

    expect(Generation::query()->where('api_key_label', 'test')->slot()->count())->toBe(3);
    expect(Generation::query()->where('api_key_label', 'prod')->slot()->count())->toBe(3);
    expect(Generation::query()->where('api_key_label', 'prod')->where('status', Status::Pending->value)->count())->toBe(1);
});

test('a_label_argument_limits_the_run', function () {
    ($this->rows)('prod', Status::Pending, 1);
    ($this->rows)('test', Status::Pending, 1);

    expect(app(Dispatcher::class)->run('test'))->toBe(1);

    expect(Generation::query()->where('api_key_label', 'prod')->value('status'))->toBe(Status::Pending);
});

test('grant_resend_respects_gate', function () {
    $parked = fn () => Generation::factory()->create(['api_key_label' => 'prod', 'status' => Status::Unconfirmed, 'parked_at' => '2026-11-26T00:00:00Z', 'uncertain_attempt' => true]);
    $dispatcher = app(Dispatcher::class);

    ($this->rows)('prod', Status::Processing, 3);
    $full = $parked();
    expect($dispatcher->grantResend($full->id))->toBeFalse();
    expect(DB::table('generations')->where('id', $full->id)->value('status'))->toBe('unconfirmed');
    Queue::assertNothingPushed();

    Generation::query()->where('status', Status::Processing->value)->limit(1)->update(['status' => Status::Succeeded->value]);
    app(AppFlags::class)->set('paused:prod', null, 'system');
    expect($dispatcher->grantResend($full->id))->toBeFalse();
    expect(DB::table('generations')->where('id', $full->id)->value('status'))->toBe('unconfirmed');
    Queue::assertNothingPushed();

    app(AppFlags::class)->clear('paused:prod', 'owner:1');
    expect($dispatcher->grantResend($full->id))->toBeTrue();
    $stored = DB::table('generations')->where('id', $full->id)->first();
    expect($stored->status)->toBe('submitting');
    expect($stored->parked_at)->not->toBeNull();
    expect($stored->uncertain_attempt)->toBeTrue();
    Queue::assertPushed(SubmitGeneration::class, fn (SubmitGeneration $job) => $job->generationId === $full->id);

    $next = $parked();
    expect($dispatcher->grantResend($next->id))->toBeFalse();
    expect(Generation::query()->where('api_key_label', 'prod')->slot()->count())->toBe(3);
    Queue::assertPushed(SubmitGeneration::class, 1);
});

test('grant_resend_refuses_rows_that_are_not_parked_unconfirmed', function () {
    $pending = Generation::factory()->create(['api_key_label' => 'prod']);
    $live = Generation::factory()->create(['api_key_label' => 'prod', 'status' => Status::Unconfirmed]);

    expect(app(Dispatcher::class)->grantResend($pending->id))->toBeFalse();
    expect(app(Dispatcher::class)->grantResend($live->id))->toBeFalse();
    expect(app(Dispatcher::class)->grantResend('0b6f2c52-3f0e-4d3c-9d55-6a1f6f7b6a11'))->toBeFalse();

    expect(DB::table('generations')->orderBy('created_at')->pluck('status')->all())->toBe(['pending', 'unconfirmed']);
    Queue::assertNothingPushed();
});

test('no_job_is_queued_when_the_grant_rolls_back', function () {
    app()->forgetInstance('queue');
    Queue::clearResolvedInstance('queue');
    config(['queue.default' => 'redis', 'queue.connections.redis.connection' => 'pixelforge']);
    Redis::connection('pixelforge')->flushdb();
    $first = Generation::factory()->create(['api_key_label' => 'prod', 'created_at' => '2026-11-27T10:00:00Z']);
    $second = Generation::factory()->create(['api_key_label' => 'prod', 'created_at' => '2026-11-27T10:01:00Z']);
    DB::unprepared(<<<SQL
CREATE FUNCTION refuse_second_grant() RETURNS trigger LANGUAGE plpgsql AS \$\$
BEGIN
    IF NEW.generation_id = '{$second->id}' THEN
        RAISE EXCEPTION 'second grant refused by test trigger';
    END IF;
    RETURN NEW;
END
\$\$;
CREATE TRIGGER refuse_second_grant BEFORE INSERT ON audit_events FOR EACH ROW EXECUTE FUNCTION refuse_second_grant();
SQL);

    $thrown = null;
    try {
        app(Dispatcher::class)->run();
    } catch (Throwable $e) {
        $thrown = $e;
    }

    expect(DB::transactionLevel())->toBe(0);
    expect(DB::table('generations')->whereIn('id', [$first->id, $second->id])->pluck('status')->all())->toBe(['pending', 'pending']);
    expect(DB::table('audit_events')->count())->toBe(0);
    expect($thrown)->toBeInstanceOf(QueryException::class);
    expect($thrown->getMessage())->toContain('second grant refused by test trigger');
    expect(Redis::connection('pixelforge')->llen('queues:submissions'))->toBe(0);
});

test('a_run_holds_the_gate_of_each_label_it_fills', function () {
    ($this->rows)('prod', Status::Pending, 1);
    ($this->rows)('test', Status::Pending, 1);

    $held = DB::transaction(function () {
        app(Dispatcher::class)->run();

        return DB::select("select objid::bigint as objid, objsubid from pg_locks where locktype = 'advisory' and classid = 1100000100 and pid = pg_backend_pid() order by objid");
    });

    expect($held)->toHaveCount(2);
    expect(collect($held)->pluck('objsubid')->all())->toBe([2, 2]);
});

test('the_slot_cap_holds_when_run_and_grant_resend_race', function () {
    Redis::connection('pixelforge')->flushdb();
    ($this->rows)('prod', Status::Processing, 2);
    $pending = Generation::factory()->create(['api_key_label' => 'prod']);
    $parked = Generation::factory()->create(['api_key_label' => 'prod', 'status' => Status::Unconfirmed, 'parked_at' => '2026-11-26T00:00:00Z']);
    config(['database.connections.gate_holder' => config('database.connections.pgsql')]);
    $holder = DB::connection('gate_holder');
    $holder->beginTransaction();
    $holder->select('select id from generations where id = ? for update', [$pending->id]);
    $lockWaiters = fn () => DB::selectOne("select count(*) as c from pg_stat_activity where datname = current_database() and wait_event_type = 'Lock'")->c;

    $run = new Process([PHP_BINARY, 'artisan', 'dispatcher:run', 'prod'], base_path(), ($this->workerEnv)());
    $run->setTimeout(240);
    $run->start();
    $deadline = microtime(true) + 90;
    while ($lockWaiters() < 1 && $run->isRunning() && microtime(true) < $deadline) {
        usleep(100_000);
    }

    $code = 'echo app(App\Generations\Dispatcher::class)->grantResend("'.$parked->id.'") ? "GRANTED" : "REFUSED";';
    $resend = new Process([PHP_BINARY, 'artisan', 'tinker', '--execute='.$code], base_path(), ($this->workerEnv)());
    $resend->setTimeout(240);
    $resend->start();
    $deadline = microtime(true) + 90;
    while ($resend->isRunning() && $lockWaiters() < 2 && microtime(true) < $deadline) {
        usleep(100_000);
    }

    $holder->commit();
    $run->wait();
    $resend->wait();

    expect($run->getExitCode())->toBe(0, $run->getOutput().$run->getErrorOutput());
    expect($resend->getExitCode())->toBe(0, $resend->getOutput().$resend->getErrorOutput());
    expect(Generation::query()->where('api_key_label', 'prod')->slot()->count())->toBeLessThanOrEqual(3);
    expect(Generation::query()->where('api_key_label', 'prod')->slot()->count())->toBe(3);
    expect(Redis::connection('pixelforge')->llen('queues:submissions'))->toBe(1);
});

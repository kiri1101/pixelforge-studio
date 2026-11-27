<?php

use App\Audit\AuditLog;
use App\Audit\ChainVerifier;
use App\Audit\OperationalLogger;
use App\Audit\Redactor;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Symfony\Component\Process\Process;
use Tests\Support\ProbeJob;

uses(DatabaseMigrations::class);

covers(AuditLog::class, ChainVerifier::class, OperationalLogger::class);

function evidence(string $type, array $payload = [], ?string $generationId = null): void
{
    DB::transaction(fn () => AuditLog::evidence($type, $payload, $generationId));
}

function chain(): array
{
    return DB::table('audit_events')->orderBy('id')->get()->all();
}

function verifyExit(): int
{
    return Artisan::call('audit:verify');
}

test('chain_links_and_verifies', function () {
    evidence('a.one', ['n' => 1]);
    evidence('a.two', ['n' => 2]);
    evidence('a.three', ['n' => 3]);

    $rows = chain();
    expect($rows)->toHaveCount(3);
    expect($rows[0]->prev_hash)->toBe(str_repeat('0', 64));
    expect($rows[1]->prev_hash)->toBe($rows[0]->hash);
    expect($rows[2]->prev_hash)->toBe($rows[1]->hash);
    expect(verifyExit())->toBe(0);
    expect((new ChainVerifier)->firstBrokenId())->toBeNull();
});

test('hash_follows_the_spec_formula', function () {
    Context::add('request_id', 'req-1');
    $generationId = '0b6f2c52-3f0e-4d3c-9d55-6a1f6f7b6a11';
    evidence('generation.transition', ['to' => 'queued', 'a' => ['z' => 1, 'b' => 2]], $generationId);

    $row = DB::selectOne("select hash, prev_hash, to_char(occurred_at at time zone 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US\"+00:00\"') as occurred from audit_events");
    $canonical = '{"generation_id":"'.$generationId.'","occurred_at":"'.$row->occurred.'","payload":{"a":{"b":2,"z":1},"to":"queued"},"request_id":"req-1","type":"generation.transition"}';

    expect($row->hash)->toBe(hash('sha256', str_repeat('0', 64).$canonical));
    expect(DB::table('audit_events')->value('request_id'))->toBe('req-1');
    expect(DB::table('audit_events')->value('generation_id'))->toBe($generationId);
    expect(verifyExit())->toBe(0);
});

test('appends_hold_the_chain_head_advisory_lock', function () {
    DB::beginTransaction();
    AuditLog::evidence('a.n', []);

    $held = DB::selectOne("select count(*) as c from pg_locks where locktype = 'advisory' and classid = 1 and objid = 905032705 and objsubid = 1 and pid = pg_backend_pid() and granted")->c;
    DB::rollBack();

    expect(AuditLog::CHAIN_LOCK)->toBe(5200000001);
    expect($held)->toBe(1);
});

test('detects_modified_row', function () {
    foreach (range(1, 4) as $n) {
        evidence('a.n', ['n' => $n]);
    }
    $id = chain()[2]->id;
    DB::table('audit_events')->where('id', $id)->update(['payload' => json_encode(['n' => 99])]);

    expect(verifyExit())->toBe(1);
    expect(Artisan::output())->toContain((string) $id);
    expect((new ChainVerifier)->firstBrokenId())->toBe($id);
});

test('detects_deleted_row', function () {
    foreach (range(1, 4) as $n) {
        evidence('a.n', ['n' => $n]);
    }
    $rows = chain();
    DB::table('audit_events')->where('id', $rows[1]->id)->delete();

    expect(verifyExit())->toBe(1);
    expect(Artisan::output())->toContain((string) $rows[2]->id);
    expect((new ChainVerifier)->firstBrokenId())->toBe($rows[2]->id);
});

test('detects_reordered_rows', function () {
    foreach (range(1, 4) as $n) {
        evidence('a.n', ['n' => $n]);
    }
    $rows = chain();
    DB::transaction(function () use ($rows) {
        DB::table('audit_events')->where('id', $rows[1]->id)->update(['id' => 0]);
        DB::table('audit_events')->where('id', $rows[2]->id)->update(['id' => $rows[1]->id]);
        DB::table('audit_events')->where('id', 0)->update(['id' => $rows[2]->id]);
    });

    expect(verifyExit())->toBe(1);
    expect((new ChainVerifier)->firstBrokenId())->toBe($rows[1]->id);
});

test('detects_a_tampered_first_row_prev_hash', function () {
    evidence('a.n');
    evidence('a.n');
    $id = chain()[0]->id;
    DB::table('audit_events')->where('id', $id)->update(['prev_hash' => str_repeat('1', 64)]);

    expect((new ChainVerifier)->firstBrokenId())->toBe($id);
});

test('redaction_happens_before_hash', function () {
    Context::add('request_id', 'req-1');
    evidence('provider.request', [
        'image_url' => 'https://cdn.x/i/abc.png?sig=1&exp=2',
        'token' => 'sk_test_fake',
        'note' => 'whsec_test_fixture',
    ]);

    $row = DB::selectOne("select hash, payload::text as payload_text, to_char(occurred_at at time zone 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US\"+00:00\"') as occurred from audit_events");
    expect($row->payload_text)->not->toContain('sig=')->not->toContain('sk_test_fake')->not->toContain('whsec_');

    $canonical = '{"generation_id":null,"occurred_at":"'.$row->occurred.'","payload":{"image_url":"https://cdn.x/i/abc.png","note":"[redacted]"},"request_id":"req-1","type":"provider.request"}';
    expect($row->hash)->toBe(hash('sha256', str_repeat('0', 64).$canonical));
});

test('evidence_requires_open_transaction', function () {
    expect(fn () => AuditLog::evidence('a.n', []))->toThrow(LogicException::class);
    expect(DB::table('audit_events')->count())->toBe(0);

    DB::beginTransaction();
    AuditLog::evidence('a.n', ['n' => 1]);
    expect(DB::table('audit_events')->count())->toBe(1);
    DB::rollBack();

    expect(DB::table('audit_events')->count())->toBe(0);

    expect(fn () => DB::transaction(function () {
        AuditLog::evidence('a.n', ['n' => 2]);
        throw new RuntimeException('boom');
    }))->toThrow(RuntimeException::class);
    expect(DB::table('audit_events')->count())->toBe(0);
});

test('operational_line_is_redacted_json_with_request_id', function () {
    $lines = [];
    $logger = new OperationalLogger(new Redactor, function (string $line) use (&$lines) {
        $lines[] = $line;
    });
    Context::add('request_id', 'req-9');

    $logger->log('budget.check', ['token' => 'sk_test_fake', 'note' => 'whsec_test_fixture', 'n' => 3, 'request_id' => 'spoofed']);

    $decoded = json_decode($lines[0], true);
    expect($lines)->toHaveCount(1);
    expect($decoded['type'])->toBe('budget.check');
    expect($decoded['request_id'])->toBe('req-9');
    expect($decoded['n'])->toBe(3);
    expect($decoded)->not->toHaveKey('token');
    expect($lines[0])->not->toContain('sk_test_fake')->not->toContain('whsec_');
    expect($decoded['ts'])->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}\+00:00$/');
});

test('request_id_is_correlated_across_http_job_and_sql', function () {
    $lines = [];
    app()->instance(OperationalLogger::class, new OperationalLogger(new Redactor, function (string $line) use (&$lines) {
        $lines[] = json_decode($line, true);
    }));
    Route::get('/_probe', function () {
        DB::select('select   1   as probe_marker');
        ProbeJob::dispatch();
        app(OperationalLogger::class)->log('probe.line', []);

        return 'ok';
    });

    $response = $this->withHeaders(['X-Request-Id' => 'req-abc_123'])->get('/_probe');

    $response->assertOk()->assertHeader('X-Request-Id', 'req-abc_123');
    expect(Cache::get('probe.request_id'))->toBe('req-abc_123');
    $byType = fn (string $type) => array_values(array_filter($lines, fn ($l) => $l['type'] === $type));
    expect($byType('probe.line')[0]['request_id'])->toBe('req-abc_123');
    $sql = array_values(array_filter($byType('db.query'), fn ($l) => str_contains($l['sql'], 'probe_marker')));
    expect($sql)->toHaveCount(1);
    expect($sql[0]['sql'])->toBe('select 1 as probe_marker');
    expect($sql[0]['request_id'])->toBe('req-abc_123');
    $http = $byType('http.request');
    expect($http)->toHaveCount(1);
    expect($http[0]['request_id'])->toBe('req-abc_123');
    expect($http[0]['path'])->toBe('/_probe');
});

test('invalid_request_ids_are_replaced_by_a_uuid', function (string $header) {
    Route::get('/_probe', fn () => 'ok');

    $id = $this->withHeaders(['X-Request-Id' => $header])->get('/_probe')->headers->get('X-Request-Id');

    expect($id)->not->toBe($header);
    expect($id)->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/');
})->with([
    '65 characters' => [str_repeat('a', 65)],
    'with a space' => ['req abc'],
    'with a dot' => ['req.abc'],
]);

test('a_missing_request_id_gets_a_uuid_and_a_64_character_one_is_kept', function () {
    Route::get('/_probe', fn () => 'ok');

    $generated = $this->get('/_probe')->headers->get('X-Request-Id');
    $kept = $this->withHeaders(['X-Request-Id' => str_repeat('a', 64)])->get('/_probe')->headers->get('X-Request-Id');

    expect($generated)->toMatch('/^[0-9a-f-]{36}$/');
    expect($kept)->toBe(str_repeat('a', 64));
});

test('concurrent_appends_never_fork', function () {
    $code = 'for ($i = 0; $i < 25; $i++) { DB::transaction(fn () => App\Audit\AuditLog::evidence("worker.append", ["i" => $i])); }';
    $env = [
        'APP_ENV' => 'testing',
        'DB_DATABASE' => config('database.connections.pgsql.database'),
        'DB_USERNAME' => 'pf_owner',
        'OPERATIONAL_LOG_STREAM' => '/dev/null',
    ];
    $workers = [];
    foreach (range(1, 8) as $_) {
        $process = new Process([PHP_BINARY, 'artisan', 'tinker', '--execute='.$code], base_path(), $env);
        $process->setTimeout(240);
        $process->start();
        $workers[] = $process;
    }
    foreach ($workers as $process) {
        $process->wait();
        expect($process->getExitCode())->toBe(0, $process->getOutput().$process->getErrorOutput());
    }

    $rows = chain();
    expect($rows)->toHaveCount(200);
    $previous = str_repeat('0', 64);
    foreach ($rows as $row) {
        expect($row->prev_hash)->toBe($previous);
        $previous = $row->hash;
    }
    expect(collect($rows)->pluck('prev_hash')->unique())->toHaveCount(200);
    expect(verifyExit())->toBe(0);
});

test('uppercase_generation_id_is_normalised_and_verifies', function () {
    evidence('a.n', ['n' => 1], '0B6F2C52-3F0E-4D3C-9D55-6A1F6F7B6A11');

    expect(DB::table('audit_events')->value('generation_id'))->toBe('0b6f2c52-3f0e-4d3c-9d55-6a1f6f7b6a11');
    expect(verifyExit())->toBe(0);
});

test('invalid_generation_id_is_rejected', function () {
    expect(fn () => evidence('a.n', [], 'not-a-uuid'))->toThrow(InvalidArgumentException::class);
    expect(DB::table('audit_events')->count())->toBe(0);
});

test('sql_log_never_contains_binding_values', function () {
    $lines = [];
    app()->instance(OperationalLogger::class, new OperationalLogger(new Redactor, function (string $line) use (&$lines) {
        $lines[] = $line;
    }));
    $prompt = 'a fox painting https://ref.example/p.png';
    $session = 'fake-csrf-token-xyz';

    evidence('provider.request', ['prompt' => $prompt]);
    DB::table('sessions')->insert(['id' => 's1', 'payload' => $session, 'last_activity' => 1]);
    DB::table('sessions')->where('id', 's1')->update(['payload' => $session.'-2']);

    $all = implode("\n", $lines);
    expect($all)->not->toContain($prompt)->not->toContain('fox painting')->not->toContain($session);
    expect($all)->toContain(hash('sha256', '{"prompt":"a fox painting https://ref.example/p.png"}'));
    expect($all)->toContain(hash('sha256', $session))->toContain(hash('sha256', $session.'-2'));
    $summaries = collect($lines)->map(fn ($l) => json_decode($l, true))->where('type', 'db.query')->pluck('bindings')->flatten(1);
    expect($summaries->contains(['type' => 'string', 'length' => strlen($session), 'sha256' => hash('sha256', $session)]))->toBeTrue();
});

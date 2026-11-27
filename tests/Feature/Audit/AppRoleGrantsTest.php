<?php

use App\Audit\AuditLog;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;

uses(DatabaseMigrations::class);

beforeEach(function () {
    config(['database.connections.pf_app_probe' => array_merge(
        config('database.connections.pgsql'),
        ['username' => 'pf_app', 'password' => env('DB_PASSWORD')],
    )]);
    DB::transaction(fn () => AuditLog::evidence('grant.seed', ['n' => 1]));
});

afterEach(function () {
    DB::purge('pf_app_probe');
});

test('app_role_can_select_and_insert_audit_events', function () {
    $app = DB::connection('pf_app_probe');

    expect($app->selectOne('select count(*) as c from audit_events')->c)->toBe(1);
    $app->insert(
        "insert into audit_events (occurred_at, type, payload, prev_hash, hash) values (now(), 'grant.probe', '{}', ?, ?)",
        [str_repeat('a', 64), str_repeat('b', 64)],
    );
    expect($app->selectOne('select count(*) as c from audit_events')->c)->toBe(2);
});

test('app_role_cannot_update_or_delete_audit_events', function (string $sql) {
    expect(fn () => DB::connection('pf_app_probe')->statement($sql))
        ->toThrow(function (QueryException $e) {
            expect($e->getCode())->toBe('42501');
        });
    expect(DB::table('audit_events')->count())->toBe(1);
})->with([
    'update' => ["UPDATE audit_events SET type = 'tampered'"],
    'delete' => ['DELETE FROM audit_events'],
]);

test('app_role_can_read_and_write_generations', function () {
    $app = DB::connection('pf_app_probe');
    $userId = DB::table('users')->insertGetId(['name' => 'g', 'email' => 'g@example.com', 'password' => 'x']);
    $id = '0b6f2c52-3f0e-4d3c-9d55-6a1f6f7b6a11';

    $app->table('generations')->insert([
        'id' => $id, 'user_id' => $userId, 'client_submission_id' => '1b6f2c52-3f0e-4d3c-9d55-6a1f6f7b6a11',
        'api_key_label' => 'dev', 'prompt' => 'p', 'size' => '1024x1024', 'quality' => 'medium',
        'reference_images' => '[]', 'status' => 'pending', 'markup' => '1.25',
        'estimate_min_usd' => '0.01', 'estimate_max_usd' => '0.02',
    ]);
    $app->table('generations')->where('id', $id)->update(['status' => 'submitting']);

    expect($app->table('generations')->where('id', $id)->value('status'))->toBe('submitting');
    expect($app->table('generations')->where('id', $id)->delete())->toBe(1);
});

test('app_role_can_read_and_write_flags_but_not_delete', function () {
    $app = DB::connection('pf_app_probe');

    $id = $app->table('app_flags')->insertGetId(['key' => 'paused:dev', 'set_at' => now()]);
    $app->table('app_flags')->where('id', $id)->update(['cleared_at' => now(), 'cleared_by' => 'system']);

    expect($app->table('app_flags')->where('id', $id)->value('cleared_by'))->toBe('system');
    expect(fn () => $app->table('app_flags')->where('id', $id)->delete())
        ->toThrow(function (QueryException $e) {
            expect($e->getCode())->toBe('42501');
        });
});

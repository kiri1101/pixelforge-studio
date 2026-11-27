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

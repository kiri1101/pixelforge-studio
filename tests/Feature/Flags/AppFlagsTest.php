<?php

use App\Flags\AppFlags;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;

uses(DatabaseMigrations::class);

covers(AppFlags::class);

afterEach(function () {
    CarbonImmutable::setTestNow();
});

test('daily_block_expires_at_midnight_utc', function () {
    CarbonImmutable::setTestNow('2026-11-27T12:00:00Z');
    $flags = app(AppFlags::class);
    $flags->set('daily_block:prod', CarbonImmutable::parse('2026-11-28T00:00:00Z'), 'system');

    expect($flags->isActive('daily_block:prod'))->toBeTrue();
    expect($flags->isActive('daily_block:test'))->toBeFalse();

    CarbonImmutable::setTestNow('2026-11-27T23:59:59.999999Z');
    expect($flags->isActive('daily_block:prod'))->toBeTrue();

    CarbonImmutable::setTestNow('2026-11-28T00:00:00Z');
    expect($flags->isActive('daily_block:prod'))->toBeFalse();
});

test('a_flag_without_expiry_stays_active_until_cleared', function () {
    CarbonImmutable::setTestNow('2026-11-27T12:00:00Z');
    $flags = app(AppFlags::class);
    $flags->set('paused:prod', null, 'system');

    CarbonImmutable::setTestNow('2030-01-01T00:00:00Z');
    expect($flags->isActive('paused:prod'))->toBeTrue();

    $flags->clear('paused:prod', 'owner:1');
    expect($flags->isActive('paused:prod'))->toBeFalse();
    expect(DB::table('app_flags')->first())->toMatchObject(['cleared_by' => 'owner:1']);
});

test('set_writes_evidence', function () {
    CarbonImmutable::setTestNow('2026-11-27T12:00:00Z');
    app(AppFlags::class)->set('daily_block:prod', CarbonImmutable::parse('2026-11-28T00:00:00Z'), 'system');

    $event = DB::table('audit_events')->first();
    expect($event->type)->toBe('flag.set');
    $payload = json_decode($event->payload, true);
    expect($payload['actor'])->toBe('system');
    expect($payload['key'])->toBe('daily_block:prod');
    expect(CarbonImmutable::parse($payload['expires_at'])->eq(CarbonImmutable::parse('2026-11-28T00:00:00Z')))->toBeTrue();
});

test('clear_writes_evidence', function () {
    CarbonImmutable::setTestNow('2026-11-27T12:00:00Z');
    $flags = app(AppFlags::class);
    $flags->set('paused:prod', null, 'system');

    $flags->clear('paused:prod', 'owner:1');
    expect(DB::table('audit_events')->orderBy('id')->pluck('type')->all())->toBe(['flag.set', 'flag.clear']);

    $flags->clear('paused:prod', 'owner:1');
    expect(DB::table('audit_events')->count())->toBe(2);
    $clear = DB::table('audit_events')->where('type', 'flag.clear')->first();
    expect(json_decode($clear->payload, true))->toEqual(['actor' => 'owner:1', 'key' => 'paused:prod']);
    expect(DB::table('app_flags')->whereNotNull('cleared_at')->count())->toBe(1);
});

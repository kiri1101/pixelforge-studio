<?php

use App\Generations\Generation;
use App\Generations\Status;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

covers(Generation::class);

function scopedStatuses(string $scope): array
{
    return Generation::query()->{$scope}()->orderBy('prompt')->pluck('prompt')->all();
}

function seedEveryState(): void
{
    $user = User::factory()->create();
    foreach (Status::cases() as $status) {
        Generation::factory()->for($user)->create(['status' => $status, 'prompt' => $status->value]);
    }
    Generation::factory()->for($user)->create(['status' => Status::Unconfirmed, 'prompt' => 'unconfirmed-parked', 'parked_at' => '2026-11-27T00:00:00Z']);
}

test('active_scope_matches_the_spec_group', function () {
    seedEveryState();

    expect(scopedStatuses('active'))->toBe(['pending', 'processing', 'queued', 'submitting', 'unconfirmed']);
});

test('slot_scope_matches_the_spec_group', function () {
    seedEveryState();

    expect(scopedStatuses('slot'))->toBe(['processing', 'queued', 'submitting', 'unconfirmed']);
});

test('scopes_compose_with_a_label_filter', function () {
    seedEveryState();
    Generation::factory()->create(['status' => Status::Queued, 'api_key_label' => 'prod', 'prompt' => 'prod-queued']);

    expect(Generation::query()->slot()->where('api_key_label', 'prod')->pluck('prompt')->all())->toBe(['prod-queued']);
    expect(Generation::query()->active()->where('api_key_label', 'prod')->pluck('prompt')->all())->toBe(['prod-queued']);
});

test('the_id_is_an_app_generated_uuid', function () {
    $generation = Generation::factory()->make();
    expect($generation->id)->toBeNull();

    $generation->save();

    expect(Str::isUuid($generation->id))->toBeTrue();
    expect(DB::table('generations')->value('id'))->toBe($generation->id);
    expect($generation->getIncrementing())->toBeFalse();
    expect($generation->getKeyType())->toBe('string');
});

test('was_ignored_is_not_persisted', function () {
    $generation = Generation::factory()->create();
    $generation->wasIgnored = true;
    $generation->save();

    expect(array_key_exists('wasIgnored', $generation->getAttributes()))->toBeFalse();
    expect(Generation::query()->findOrFail($generation->id)->wasIgnored)->toBeFalse();
});

test('client_submission_id_is_unique_per_user', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $submission = (string) Str::uuid();
    Generation::factory()->for($user)->create(['client_submission_id' => $submission]);
    Generation::factory()->for($other)->create(['client_submission_id' => $submission]);

    expect(fn () => Generation::factory()->for($user)->create(['client_submission_id' => $submission]))
        ->toThrow(QueryException::class);
});

test('defaults_and_time_columns', function () {
    $generation = Generation::factory()->create();
    $fresh = Generation::query()->findOrFail($generation->id);

    expect($fresh->status)->toBe(Status::Pending);
    expect($fresh->uncertain_attempt)->toBeFalse();
    expect($fresh->attempts)->toBe(0);
    expect($fresh->resend_count)->toBe(0);
    expect($fresh->charge_policy)->toBe('standard');
    expect((string) $fresh->markup)->toBe('1.25');

    $times = collect(DB::select("select column_name, data_type from information_schema.columns where table_name = 'generations' and (column_name like '%\\_at' or column_name like '%\\_since')"))
        ->pluck('data_type')->unique()->values()->all();
    expect($times)->toBe(['timestamp with time zone']);
});

test('the_status_column_rejects_unknown_values', function () {
    $generation = Generation::factory()->create();

    expect(fn () => DB::table('generations')->where('id', $generation->id)->update(['status' => 'archived']))
        ->toThrow(QueryException::class);
});

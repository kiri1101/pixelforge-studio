<?php

use App\Generations\FailureCode;
use App\Generations\Generation;
use App\Generations\IllegalTransition;
use App\Generations\Status;
use App\Generations\Transition;
use App\Generations\TransitionRequest;
use App\Generations\TransitionService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

covers(TransitionService::class, FailureCode::class);

function transitionRow(Status $status, array $attributes = []): Generation
{
    return Generation::factory()->create(array_merge(['status' => $status], $attributes));
}

function applyTransition(Generation $row, Transition $via, Status $to, ?FailureCode $code = null, ?array $object = null, string $actor = 'system', array $attributes = []): Generation
{
    return app(TransitionService::class)->apply($row->id, new TransitionRequest($to, $via, $object, $code, $attributes, $actor));
}

function keySorted(?array $map): ?array
{
    if ($map === null) {
        return null;
    }
    ksort($map);

    return array_map(fn ($v) => is_array($v) ? keySorted($v) : $v, $map);
}

function evidenceRows(string $type): array
{
    return DB::table('audit_events')->where('type', $type)->orderBy('id')->get()
        ->map(fn ($row) => keySorted(json_decode($row->payload, true)))->all();
}

function succeededObject(array $overrides = []): array
{
    return array_merge([
        'id' => 'gen_01JDKQ8Z5YTABLE',
        'status' => 'succeeded',
        'size' => '1024x1024',
        'quality' => 'medium',
        'rates' => [
            'input_text_tokens' => '5.00',
            'input_image_tokens' => '10.00',
            'output_tokens' => '40.00',
            'reasoning_tokens' => '12.50',
        ],
        'usage' => [
            'input_text_tokens' => 103,
            'input_image_tokens' => 765,
            'output_tokens' => 1100,
            'reasoning_tokens' => 1337,
        ],
        'image_url' => 'https://img.pixelforge.example/gen_01JDKQ8Z5YTABLE.png?sig=abc',
        'created_at' => '2026-11-26T23:59:20Z',
        'started_at' => '2026-11-26T23:59:31Z',
        'completed_at' => '2026-11-26T23:59:59Z',
        'error' => null,
    ], $overrides);
}

function wellFormedRequests(): array
{
    $provider = [FailureCode::GenerationFailed, FailureCode::ProviderInternal];
    $requests = [
        [Transition::T1, Status::Submitting, null],
        [Transition::T2, Status::Failed, FailureCode::DailyLimit],
        [Transition::T3, Status::Pending, null],
        [Transition::T5, Status::Failed, FailureCode::ProviderBusy],
        [Transition::T5, Status::Failed, FailureCode::ContentPolicy],
        [Transition::T5, Status::Failed, FailureCode::DailyLimit],
        [Transition::T6, Status::Unconfirmed, null],
        [Transition::T7, Status::Submitting, null],
        [Transition::T9, Status::Failed, FailureCode::AppError],
        [Transition::T12, Status::Succeeded, null],
    ];
    foreach ([Transition::T4, Transition::T8] as $via) {
        $requests[] = [$via, Status::Queued, null];
        $requests[] = [$via, Status::Processing, null];
    }
    $requests[] = [Transition::T10, Status::Processing, null];
    foreach ([Transition::T4, Transition::T8, Transition::T10, Transition::T11] as $via) {
        $requests[] = [$via, Status::Succeeded, null];
        foreach ($provider as $code) {
            $requests[] = [$via, Status::Failed, $code];
        }
    }

    return $requests;
}

function allowedPairs(): array
{
    return [
        'pending>submitting', 'pending>failed',
        'submitting>pending', 'submitting>queued', 'submitting>processing', 'submitting>succeeded', 'submitting>failed', 'submitting>unconfirmed',
        'unconfirmed>submitting', 'unconfirmed>queued', 'unconfirmed>processing', 'unconfirmed>succeeded', 'unconfirmed>failed',
        'queued>processing', 'queued>succeeded', 'queued>failed',
        'processing>succeeded', 'processing>failed',
        'failed>succeeded',
    ];
}

function expectIgnored(Generation $before, Generation $after, Transition $via, Status $to, ?FailureCode $code, string $reason, string $actor = 'system'): void
{
    $fresh = Generation::query()->findOrFail($before->id);

    expect($after->wasIgnored)->toBeTrue();
    expect($after->status)->toBe($before->status);
    expect($fresh->status)->toBe($before->status);
    expect($fresh->failure_code)->toBe($before->failure_code);
    expect($fresh->failure_source)->toBe($before->failure_source);
    expect($fresh->charge_usd)->toBeNull();
    expect($fresh->provider_cost_usd)->toBeNull();
    expect(evidenceRows('generation.transition'))->toBe([]);
    expect(evidenceRows('money.charge'))->toBe([]);
    expect(evidenceRows('audit.anomaly'))->toBe([]);
    expect(evidenceRows('generation.ignored_stale'))->toBe([[
        'actor' => $actor,
        'failure_code' => $code?->value,
        'from' => $before->status->value,
        'reason' => $reason,
        'to' => $to->value,
        'via' => $via->value,
    ]]);
    expect(DB::table('audit_events')->where('type', 'generation.ignored_stale')->value('generation_id'))->toBe($before->id);
}

test('every_allowed_transition_applies', function (Status $from, Transition $via, Status $to, ?FailureCode $code, array $setup, string $actor) {
    $row = transitionRow($from, $setup);
    $object = $to === Status::Succeeded ? succeededObject() : null;

    $result = applyTransition($row, $via, $to, $code, $object, $actor);
    $fresh = Generation::query()->findOrFail($row->id);

    expect($result->wasIgnored)->toBeFalse();
    expect($result->status)->toBe($to);
    expect($fresh->status)->toBe($to);
    expect(evidenceRows('generation.ignored_stale'))->toBe([]);
    expect(evidenceRows('generation.transition'))->toBe([[
        'actor' => $actor,
        'failure_code' => $code?->value,
        'from' => $from->value,
        'to' => $to->value,
        'via' => $via->value,
    ]]);
    expect(DB::table('audit_events')->where('type', 'generation.transition')->value('generation_id'))->toBe($row->id);

    if ($to === Status::Failed) {
        expect($fresh->failure_code)->toBe($code);
        expect($fresh->failure_source)->toBe($code->source());
        expect((string) $fresh->provider_cost_usd)->toBe('0');
        expect((string) $fresh->charge_usd)->toBe('0');
        expect($fresh->charge_policy)->toBe('standard');
        expect(evidenceRows('money.charge'))->toBe([]);
    } elseif ($via === Transition::T12) {
        expect((string) $fresh->provider_cost_usd)->toBe('0.0688775');
        expect((string) $fresh->charge_usd)->toBe('0');
        expect($fresh->charge_policy)->toBe('absorbed_anomaly');
        expect($fresh->failure_code)->toBe($setup['failure_code']);
        expect(evidenceRows('money.charge'))->toHaveCount(1);
        expect(evidenceRows('audit.anomaly'))->toHaveCount(1);
    } elseif ($to === Status::Succeeded) {
        expect((string) $fresh->provider_cost_usd)->toBe('0.0688775');
        expect((string) $fresh->charge_usd)->toBe('0.086096875');
        expect($fresh->charge_policy)->toBe('standard');
        expect($fresh->failure_code)->toBeNull();
        expect($fresh->failure_source)->toBeNull();
        expect(evidenceRows('money.charge'))->toHaveCount(1);
        expect(evidenceRows('audit.anomaly'))->toBe([]);
    } else {
        expect($fresh->provider_cost_usd)->toBeNull();
        expect($fresh->charge_usd)->toBeNull();
        expect($fresh->failure_code)->toBeNull();
        expect($fresh->failure_source)->toBeNull();
        expect(evidenceRows('money.charge'))->toBe([]);
    }
})->with(function () {
    $gf = FailureCode::GenerationFailed;
    $pi = FailureCode::ProviderInternal;
    $rows = [
        'T1 pending>submitting' => [Status::Pending, Transition::T1, Status::Submitting, null, [], 'system'],
        'T2 pending>failed(daily_limit)' => [Status::Pending, Transition::T2, Status::Failed, FailureCode::DailyLimit, [], 'system'],
        'T3 submitting>pending' => [Status::Submitting, Transition::T3, Status::Pending, null, [], 'system'],
        'T5 submitting>failed(provider_busy)' => [Status::Submitting, Transition::T5, Status::Failed, FailureCode::ProviderBusy, [], 'system'],
        'T5 submitting>failed(content_policy)' => [Status::Submitting, Transition::T5, Status::Failed, FailureCode::ContentPolicy, [], 'system'],
        'T5 submitting>failed(daily_limit)' => [Status::Submitting, Transition::T5, Status::Failed, FailureCode::DailyLimit, [], 'system'],
        'T6 submitting>unconfirmed' => [Status::Submitting, Transition::T6, Status::Unconfirmed, null, [], 'system'],
        'T7 unconfirmed>submitting' => [Status::Unconfirmed, Transition::T7, Status::Submitting, null, [], 'system'],
        'T9 unconfirmed>failed(app_error)' => [Status::Unconfirmed, Transition::T9, Status::Failed, FailureCode::AppError, [], 'owner:7'],
        'T11 processing>succeeded' => [Status::Processing, Transition::T11, Status::Succeeded, null, [], 'system'],
        'T11 processing>failed(generation_failed)' => [Status::Processing, Transition::T11, Status::Failed, $gf, [], 'system'],
        'T11 processing>failed(provider_internal)' => [Status::Processing, Transition::T11, Status::Failed, $pi, [], 'system'],
    ];
    foreach (['T4' => Status::Submitting, 'T8' => Status::Unconfirmed] as $name => $from) {
        foreach ([Status::Queued, Status::Processing, Status::Succeeded] as $to) {
            $rows["{$name} {$from->value}>{$to->value}"] = [$from, Transition::from($name), $to, null, [], 'system'];
        }
        foreach ([$gf, $pi] as $code) {
            $rows["{$name} {$from->value}>failed({$code->value})"] = [$from, Transition::from($name), Status::Failed, $code, [], 'system'];
        }
    }
    foreach ([Status::Processing, Status::Succeeded] as $to) {
        $rows["T10 queued>{$to->value}"] = [Status::Queued, Transition::T10, $to, null, [], 'system'];
    }
    foreach ([$gf, $pi] as $code) {
        $rows["T10 queued>failed({$code->value})"] = [Status::Queued, Transition::T10, Status::Failed, $code, [], 'system'];
    }
    foreach ([FailureCode::ProviderBusy, FailureCode::ContentPolicy, FailureCode::DailyLimit, FailureCode::AppError] as $code) {
        $rows["T12 failed({$code->value})>succeeded"] = [Status::Failed, Transition::T12, Status::Succeeded, null, ['failure_code' => $code, 'failure_source' => 'local', 'provider_cost_usd' => '0', 'charge_usd' => '0'], 'system'];
    }

    return $rows;
});

test('the_well_formed_request_list_is_complete', function () {
    expect(count(wellFormedRequests()))->toBe(27);
});

test('forbidden_transitions_are_ignored_and_recorded', function (Status $from, Transition $via, Status $to, ?FailureCode $code) {
    $setup = $from === Status::Failed ? ['failure_code' => FailureCode::GenerationFailed, 'failure_source' => 'provider'] : [];
    $row = transitionRow($from, $setup);
    $actor = $via === Transition::T9 ? 'owner:7' : 'system';
    $object = $to === Status::Succeeded ? succeededObject() : null;

    $result = applyTransition($row, $via, $to, $code, $object, $actor);

    expectIgnored($row, $result, $via, $to, $code, 'status_mismatch', $actor);
})->with(function () {
    $rows = [];
    foreach (Status::cases() as $from) {
        foreach (wellFormedRequests() as [$via, $to, $code]) {
            if (in_array("{$from->value}>{$to->value}", allowedPairs(), true)) {
                continue;
            }
            $rows["{$from->value} {$via->value}>{$to->value}".($code ? "({$code->value})" : '')] = [$from, $via, $to, $code];
        }
    }

    return $rows;
});

test('an_allowed_pair_through_the_wrong_row_is_refused', function (Status $from, Transition $via, Status $to, ?FailureCode $code) {
    $row = transitionRow($from);
    $object = $to === Status::Succeeded ? succeededObject() : null;

    $result = applyTransition($row, $via, $to, $code, $object);

    expectIgnored($row, $result, $via, $to, $code, 'status_mismatch');
})->with([
    'pending>submitting via T7' => [Status::Pending, Transition::T7, Status::Submitting, null],
    'submitting>queued via T8' => [Status::Submitting, Transition::T8, Status::Queued, null],
    'submitting>succeeded via T10' => [Status::Submitting, Transition::T10, Status::Succeeded, null],
    'unconfirmed>succeeded via T4' => [Status::Unconfirmed, Transition::T4, Status::Succeeded, null],
    'unconfirmed>submitting via T1' => [Status::Unconfirmed, Transition::T1, Status::Submitting, null],
    'queued>succeeded via T11' => [Status::Queued, Transition::T11, Status::Succeeded, null],
    'processing>failed via T10' => [Status::Processing, Transition::T10, Status::Failed, FailureCode::GenerationFailed],
    'pending>failed via T5' => [Status::Pending, Transition::T5, Status::Failed, FailureCode::DailyLimit],
    'submitting>failed via T2' => [Status::Submitting, Transition::T2, Status::Failed, FailureCode::DailyLimit],
]);

test('terminal_provider_states_never_change', function (Transition $via, Status $to, ?FailureCode $code) {
    $row = transitionRow(Status::Succeeded);
    $actor = $via === Transition::T9 ? 'owner:7' : 'system';
    $object = $to === Status::Succeeded ? succeededObject() : null;

    $result = applyTransition($row, $via, $to, $code, $object, $actor);

    expectIgnored($row, $result, $via, $to, $code, 'status_mismatch', $actor);
})->with(fn () => wellFormedRequests());

test('failed_with_a_provider_code_never_becomes_succeeded', function (FailureCode $code) {
    $row = transitionRow(Status::Failed, ['failure_code' => $code, 'failure_source' => 'provider', 'provider_cost_usd' => null, 'charge_usd' => null]);

    $result = applyTransition($row, Transition::T12, Status::Succeeded, null, succeededObject());

    expectIgnored($row, $result, Transition::T12, Status::Succeeded, null, 'not_local_failure');
    expect(Generation::query()->findOrFail($row->id)->failure_code)->toBe($code);
})->with([FailureCode::GenerationFailed, FailureCode::ProviderInternal]);

test('t12_only_from_local_failure_codes', function () {
    $local = transitionRow(Status::Failed, ['failure_code' => FailureCode::AppError, 'failure_source' => 'local']);
    $provider = transitionRow(Status::Failed, ['failure_code' => FailureCode::ProviderInternal, 'failure_source' => 'provider']);

    $allowed = applyTransition($local, Transition::T12, Status::Succeeded, null, succeededObject());
    $ignored = applyTransition($provider, Transition::T12, Status::Succeeded, null, succeededObject());

    expect($allowed->wasIgnored)->toBeFalse();
    expect(Generation::query()->findOrFail($local->id)->status)->toBe(Status::Succeeded);
    expect($ignored->wasIgnored)->toBeTrue();
    expect(Generation::query()->findOrFail($provider->id)->status)->toBe(Status::Failed);
    expect(evidenceRows('generation.ignored_stale'))->toHaveCount(1);
    expect(evidenceRows('generation.ignored_stale')[0]['reason'])->toBe('not_local_failure');
});

test('t9_is_refused_unless_the_actor_is_an_owner', function () {
    $row = transitionRow(Status::Unconfirmed);

    $result = applyTransition($row, Transition::T9, Status::Failed, FailureCode::AppError);

    expectIgnored($row, $result, Transition::T9, Status::Failed, FailureCode::AppError, 'not_owner');
});

test('t3_and_t5_are_refused_while_the_attempt_is_uncertain', function (Transition $via, Status $to, ?FailureCode $code) {
    $row = transitionRow(Status::Submitting, ['uncertain_attempt' => true]);

    $result = applyTransition($row, $via, $to, $code);

    expectIgnored($row, $result, $via, $to, $code, 'uncertain_attempt');
})->with([
    'T3' => [Transition::T3, Status::Pending, null],
    'T5 provider_busy' => [Transition::T5, Status::Failed, FailureCode::ProviderBusy],
    'T5 content_policy' => [Transition::T5, Status::Failed, FailureCode::ContentPolicy],
    'T5 daily_limit' => [Transition::T5, Status::Failed, FailureCode::DailyLimit],
]);

test('an_uncertain_attempt_still_goes_unconfirmed', function () {
    $row = transitionRow(Status::Submitting, ['uncertain_attempt' => true]);

    $result = applyTransition($row, Transition::T6, Status::Unconfirmed);

    expect($result->wasIgnored)->toBeFalse();
    expect(Generation::query()->findOrFail($row->id)->status)->toBe(Status::Unconfirmed);
});

test('malformed_requests_throw_and_change_nothing', function (Status $from, Transition $via, Status $to, ?FailureCode $code, string $actor, array $attributes) {
    $row = transitionRow($from);

    expect(fn () => applyTransition($row, $via, $to, $code, succeededObject(), $actor, $attributes))->toThrow(IllegalTransition::class);

    $fresh = Generation::query()->findOrFail($row->id);
    expect($fresh->status)->toBe($from);
    expect($fresh->pixelforge_id)->toBeNull();
    expect($fresh->rates)->toBeNull();
    expect(DB::table('audit_events')->count())->toBe(0);
})->with([
    'T4 to pending' => [Status::Submitting, Transition::T4, Status::Pending, null, 'system', []],
    'T4 to unconfirmed' => [Status::Submitting, Transition::T4, Status::Unconfirmed, null, 'system', []],
    'T1 to queued' => [Status::Pending, Transition::T1, Status::Queued, null, 'system', []],
    'T11 to queued' => [Status::Processing, Transition::T11, Status::Queued, null, 'system', []],
    'T10 to queued' => [Status::Queued, Transition::T10, Status::Queued, null, 'system', []],
    'T12 to failed' => [Status::Failed, Transition::T12, Status::Failed, FailureCode::AppError, 'system', []],
    'T9 to succeeded' => [Status::Unconfirmed, Transition::T9, Status::Succeeded, null, 'owner:7', []],
    'T5 with a provider code' => [Status::Submitting, Transition::T5, Status::Failed, FailureCode::GenerationFailed, 'system', []],
    'T5 with app_error' => [Status::Submitting, Transition::T5, Status::Failed, FailureCode::AppError, 'system', []],
    'T2 without daily_limit' => [Status::Pending, Transition::T2, Status::Failed, FailureCode::ProviderBusy, 'system', []],
    'T2 without a code' => [Status::Pending, Transition::T2, Status::Failed, null, 'system', []],
    'T4 failed without a code' => [Status::Submitting, Transition::T4, Status::Failed, null, 'system', []],
    'T4 failed with a local code' => [Status::Submitting, Transition::T4, Status::Failed, FailureCode::ContentPolicy, 'system', []],
    'T8 failed with a local code' => [Status::Unconfirmed, Transition::T8, Status::Failed, FailureCode::ProviderBusy, 'system', []],
    'T10 failed with a local code' => [Status::Queued, Transition::T10, Status::Failed, FailureCode::DailyLimit, 'system', []],
    'T11 failed with app_error' => [Status::Processing, Transition::T11, Status::Failed, FailureCode::AppError, 'system', []],
    'T9 with a provider code' => [Status::Unconfirmed, Transition::T9, Status::Failed, FailureCode::GenerationFailed, 'owner:7', []],
    'a code on a non-failed target' => [Status::Submitting, Transition::T4, Status::Queued, FailureCode::GenerationFailed, 'system', []],
    'a code on T12' => [Status::Failed, Transition::T12, Status::Succeeded, FailureCode::AppError, 'system', []],
    'an unknown actor' => [Status::Pending, Transition::T1, Status::Submitting, null, 'root', []],
    'an owner without an id' => [Status::Unconfirmed, Transition::T9, Status::Failed, FailureCode::AppError, 'owner:', []],
    'an actor with a prefix' => [Status::Pending, Transition::T1, Status::Submitting, null, 'xsystem', []],
    'an actor with a suffix' => [Status::Pending, Transition::T1, Status::Submitting, null, 'system ', []],
    'an owner actor with a prefix' => [Status::Unconfirmed, Transition::T9, Status::Failed, FailureCode::AppError, 'xowner:7', []],
    'an owner actor with a newline' => [Status::Unconfirmed, Transition::T9, Status::Failed, FailureCode::AppError, "owner:7\n", []],
    'an attribute setting status' => [Status::Pending, Transition::T1, Status::Submitting, null, 'system', ['status' => 'succeeded']],
    'an attribute setting charge_usd' => [Status::Pending, Transition::T1, Status::Submitting, null, 'system', ['charge_usd' => '0']],
    'an attribute setting provider_cost_usd' => [Status::Pending, Transition::T1, Status::Submitting, null, 'system', ['provider_cost_usd' => '0']],
    'an attribute setting charge_policy' => [Status::Pending, Transition::T1, Status::Submitting, null, 'system', ['charge_policy' => 'absorbed_anomaly']],
    'an attribute setting failure_code' => [Status::Pending, Transition::T1, Status::Submitting, null, 'system', ['failure_code' => 'app_error']],
    'an attribute setting failure_source' => [Status::Pending, Transition::T1, Status::Submitting, null, 'system', ['failure_source' => 'local']],
    'an attribute setting markup' => [Status::Pending, Transition::T1, Status::Submitting, null, 'system', ['markup' => '0']],
    'an attribute setting the id' => [Status::Pending, Transition::T1, Status::Submitting, null, 'system', ['id' => '0b6f2c52-3f0e-4d3c-9d55-6a1f6f7b6a11']],
    'an attribute setting the user' => [Status::Pending, Transition::T1, Status::Submitting, null, 'system', ['user_id' => 1]],
    'an attribute setting rates' => [Status::Pending, Transition::T1, Status::Submitting, null, 'system', ['rates' => ['output_tokens' => '40.00']]],
    'an attribute setting usage' => [Status::Pending, Transition::T1, Status::Submitting, null, 'system', ['usage' => ['output_tokens' => 1]]],
    'an attribute setting pixelforge_id' => [Status::Pending, Transition::T1, Status::Submitting, null, 'system', ['pixelforge_id' => 'gen_forged']],
    'an attribute setting image_url' => [Status::Pending, Transition::T1, Status::Submitting, null, 'system', ['image_url' => 'https://img.pixelforge.example/forged.png']],
    'an attribute setting image_url_expires_at' => [Status::Pending, Transition::T1, Status::Submitting, null, 'system', ['image_url_expires_at' => '2026-11-27T23:00:00Z']],
    'an attribute setting submitted_at' => [Status::Pending, Transition::T1, Status::Submitting, null, 'system', ['submitted_at' => '2026-11-27T00:00:00Z']],
    'an attribute setting started_at' => [Status::Pending, Transition::T1, Status::Submitting, null, 'system', ['started_at' => '2026-11-27T00:00:00Z']],
    'an attribute setting completed_at' => [Status::Pending, Transition::T1, Status::Submitting, null, 'system', ['completed_at' => '2026-11-27T00:00:00Z']],
    'an attribute setting provider_error_code' => [Status::Pending, Transition::T1, Status::Submitting, null, 'system', ['provider_error_code' => 'internal_error']],
    'an attribute setting provider_error_message' => [Status::Pending, Transition::T1, Status::Submitting, null, 'system', ['provider_error_message' => 'forged']],
    'an attribute setting parked_at' => [Status::Pending, Transition::T1, Status::Submitting, null, 'system', ['parked_at' => '2026-11-27T00:00:00Z']],
    'an attribute setting unconfirmed_since' => [Status::Pending, Transition::T1, Status::Submitting, null, 'system', ['unconfirmed_since' => '2026-11-27T00:00:00Z']],
    'an attribute setting cycle_started_at' => [Status::Pending, Transition::T1, Status::Submitting, null, 'system', ['cycle_started_at' => '2026-11-27T00:00:00Z']],
    'an attribute setting prompt' => [Status::Pending, Transition::T1, Status::Submitting, null, 'system', ['prompt' => 'forged']],
    'an attribute setting api_key_label' => [Status::Pending, Transition::T1, Status::Submitting, null, 'system', ['api_key_label' => 'prod']],
    'an attribute setting created_at' => [Status::Pending, Transition::T1, Status::Submitting, null, 'system', ['created_at' => '2026-11-27T00:00:00Z']],
    'an attribute setting estimate_max_usd' => [Status::Pending, Transition::T1, Status::Submitting, null, 'system', ['estimate_max_usd' => '0']],
    'an attribute clearing uncertain_attempt' => [Status::Pending, Transition::T1, Status::Submitting, null, 'system', ['uncertain_attempt' => false]],
    'an attribute setting uncertain_attempt to a truthy non-bool' => [Status::Pending, Transition::T1, Status::Submitting, null, 'system', ['uncertain_attempt' => 1]],
    'an allowed attribute next to a forbidden one' => [Status::Pending, Transition::T1, Status::Submitting, null, 'system', ['attempts' => 1, 'parked_at' => null]],
]);

test('owner_actors_with_any_id_may_use_t9', function (string $actor) {
    $row = transitionRow(Status::Unconfirmed);

    $result = applyTransition($row, Transition::T9, Status::Failed, FailureCode::AppError, null, $actor);

    expect($result->wasIgnored)->toBeFalse();
    expect(evidenceRows('generation.transition')[0]['actor'])->toBe($actor);
})->with(['owner:7', 'owner:12345']);

test('a_missing_row_throws', function () {
    app(TransitionService::class)->apply('0b6f2c52-3f0e-4d3c-9d55-6a1f6f7b6a11', new TransitionRequest(Status::Submitting, Transition::T1));
})->throws(ModelNotFoundException::class);

test('the_row_is_locked_for_update', function () {
    $row = transitionRow(Status::Pending);
    $sql = [];
    DB::listen(function ($query) use (&$sql) {
        $sql[] = $query->sql;
    });

    applyTransition($row, Transition::T1, Status::Submitting);

    $locks = array_values(array_filter($sql, fn (string $s) => str_contains($s, 'from "generations"')));
    expect($locks[0])->toContain('for update');
    $lockIndex = array_search($locks[0], $sql, true);
    $chainIndex = array_search('select pg_advisory_xact_lock(?)', $sql, true);
    expect($lockIndex)->toBeLessThan($chainIndex);
});

test('cycle_started_at_is_set_on_t1_t3_and_t7', function (Status $from, Transition $via, Status $to) {
    $this->travelTo(CarbonImmutable::parse('2026-11-27T10:00:00Z'));
    $row = transitionRow($from, ['cycle_started_at' => '2026-11-27T09:00:00Z']);

    applyTransition($row, $via, $to);

    expect(Generation::query()->findOrFail($row->id)->cycle_started_at->toIso8601ZuluString())->toBe('2026-11-27T10:00:00Z');
})->with([
    'T1' => [Status::Pending, Transition::T1, Status::Submitting],
    'T3' => [Status::Submitting, Transition::T3, Status::Pending],
    'T7' => [Status::Unconfirmed, Transition::T7, Status::Submitting],
]);

test('cycle_started_at_is_kept_by_other_transitions', function (Status $from, Transition $via, Status $to, ?FailureCode $code) {
    $this->travelTo(CarbonImmutable::parse('2026-11-27T10:00:00Z'));
    $row = transitionRow($from, ['cycle_started_at' => '2026-11-27T09:00:00Z']);

    applyTransition($row, $via, $to, $code);

    expect(Generation::query()->findOrFail($row->id)->cycle_started_at->toIso8601ZuluString())->toBe('2026-11-27T09:00:00Z');
})->with([
    'T6' => [Status::Submitting, Transition::T6, Status::Unconfirmed, null],
    'T4 queued' => [Status::Submitting, Transition::T4, Status::Queued, null],
    'T5' => [Status::Submitting, Transition::T5, Status::Failed, FailureCode::ProviderBusy],
    'T2' => [Status::Pending, Transition::T2, Status::Failed, FailureCode::DailyLimit],
]);

test('a_refused_t1_does_not_restart_the_cycle', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-27T10:00:00Z'));
    $row = transitionRow(Status::Queued, ['cycle_started_at' => '2026-11-27T09:00:00Z']);

    applyTransition($row, Transition::T1, Status::Submitting);

    expect(Generation::query()->findOrFail($row->id)->cycle_started_at->toIso8601ZuluString())->toBe('2026-11-27T09:00:00Z');
});

test('sticky_fields_survive_t6_and_t7', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-28T10:00:00Z'));
    $row = transitionRow(Status::Unconfirmed, [
        'parked_at' => '2026-11-28T09:00:00Z',
        'unconfirmed_since' => '2026-11-27T09:00:00Z',
        'uncertain_attempt' => true,
    ]);

    applyTransition($row, Transition::T7, Status::Submitting);
    $afterT7 = Generation::query()->findOrFail($row->id);
    applyTransition($row, Transition::T6, Status::Unconfirmed);
    $afterT6 = Generation::query()->findOrFail($row->id);

    foreach ([$afterT7, $afterT6] as $fresh) {
        expect($fresh->parked_at->toIso8601ZuluString())->toBe('2026-11-28T09:00:00Z');
        expect($fresh->unconfirmed_since->toIso8601ZuluString())->toBe('2026-11-27T09:00:00Z');
        expect($fresh->uncertain_attempt)->toBeTrue();
    }
    expect($afterT6->status)->toBe(Status::Unconfirmed);
});

test('sticky_fields_clear_when_pixelforge_reports_a_status', function (Status $from, Transition $via, Status $to, ?FailureCode $code) {
    $row = transitionRow($from, [
        'parked_at' => '2026-11-28T09:00:00Z',
        'unconfirmed_since' => '2026-11-27T09:00:00Z',
        'uncertain_attempt' => true,
    ]);

    applyTransition($row, $via, $to, $code, $to === Status::Succeeded ? succeededObject() : ['id' => 'gen_sticky', 'status' => $to->value]);

    $fresh = Generation::query()->findOrFail($row->id);
    expect($fresh->status)->toBe($to);
    expect($fresh->parked_at)->toBeNull();
    expect($fresh->unconfirmed_since)->toBeNull();
    expect($fresh->uncertain_attempt)->toBeFalse();
})->with([
    'T4 queued' => [Status::Submitting, Transition::T4, Status::Queued, null],
    'T4 failed' => [Status::Submitting, Transition::T4, Status::Failed, FailureCode::GenerationFailed],
    'T8 processing' => [Status::Unconfirmed, Transition::T8, Status::Processing, null],
    'T8 succeeded' => [Status::Unconfirmed, Transition::T8, Status::Succeeded, null],
]);

test('sticky_fields_are_kept_by_every_other_transition', function (Status $from, Transition $via, Status $to, ?FailureCode $code, string $actor, bool $ignored) {
    $row = transitionRow($from, [
        'parked_at' => '2026-11-28T09:00:00Z',
        'unconfirmed_since' => '2026-11-27T09:00:00Z',
        'uncertain_attempt' => true,
    ]);

    $result = applyTransition($row, $via, $to, $code, null, $actor);

    $fresh = Generation::query()->findOrFail($row->id);
    expect($fresh->parked_at->toIso8601ZuluString())->toBe('2026-11-28T09:00:00Z');
    expect($fresh->unconfirmed_since->toIso8601ZuluString())->toBe('2026-11-27T09:00:00Z');
    expect($fresh->uncertain_attempt)->toBeTrue();
    expect($result->wasIgnored)->toBe($ignored);
})->with([
    'T9' => [Status::Unconfirmed, Transition::T9, Status::Failed, FailureCode::AppError, 'owner:7', false],
    'T10' => [Status::Queued, Transition::T10, Status::Processing, null, 'system', false],
    'refused T4' => [Status::Queued, Transition::T4, Status::Processing, null, 'system', true],
]);

test('unconfirmed_since_is_set_on_t6_only_when_null', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-27T10:00:00Z'));
    $fresh = transitionRow(Status::Submitting);
    $known = transitionRow(Status::Submitting, ['unconfirmed_since' => '2026-11-26T08:00:00Z']);

    applyTransition($fresh, Transition::T6, Status::Unconfirmed);
    applyTransition($known, Transition::T6, Status::Unconfirmed);

    expect(Generation::query()->findOrFail($fresh->id)->unconfirmed_since->toIso8601ZuluString())->toBe('2026-11-27T10:00:00Z');
    expect(Generation::query()->findOrFail($known->id)->unconfirmed_since->toIso8601ZuluString())->toBe('2026-11-26T08:00:00Z');
});

test('unconfirmed_since_is_not_set_by_other_transitions', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-27T10:00:00Z'));
    $row = transitionRow(Status::Pending);
    $refused = transitionRow(Status::Queued);

    applyTransition($row, Transition::T1, Status::Submitting);
    applyTransition($refused, Transition::T6, Status::Unconfirmed);

    expect(Generation::query()->findOrFail($row->id)->unconfirmed_since)->toBeNull();
    expect(Generation::query()->findOrFail($refused->id)->unconfirmed_since)->toBeNull();
});

test('merge_happens_even_when_refused', function () {
    $row = transitionRow(Status::Processing);
    $late202 = [
        'id' => 'gen_01JDKQLATE202',
        'status' => 'queued',
        'rates' => [
            'input_text_tokens' => '5.00',
            'input_image_tokens' => '10.00',
            'output_tokens' => '40.00',
            'reasoning_tokens' => '12.50',
        ],
        'created_at' => '2026-11-27T09:59:58Z',
    ];

    $result = applyTransition($row, Transition::T4, Status::Queued, null, $late202);

    $fresh = Generation::query()->findOrFail($row->id);
    expect($result->wasIgnored)->toBeTrue();
    expect($result->pixelforge_id)->toBe('gen_01JDKQLATE202');
    expect($fresh->status)->toBe(Status::Processing);
    expect($fresh->pixelforge_id)->toBe('gen_01JDKQLATE202');
    expect(keySorted($fresh->rates))->toBe(keySorted($late202['rates']));
    expect($fresh->submitted_at->toIso8601ZuluString())->toBe('2026-11-27T09:59:58Z');
    expect(evidenceRows('generation.ignored_stale'))->toHaveCount(1);
});

test('rates_are_stored_as_json_strings', function () {
    $row = transitionRow(Status::Submitting);

    applyTransition($row, Transition::T4, Status::Queued, null, ['id' => 'gen_strings', 'status' => 'queued', 'rates' => succeededObject()['rates']]);

    $types = DB::table('generations')->where('id', $row->id)
        ->selectRaw("jsonb_typeof(rates->'output_tokens') as output, rates->>'reasoning_tokens' as reasoning")->first();
    expect($types->output)->toBe('string');
    expect($types->reasoning)->toBe('12.50');
});

test('merge_maps_every_provider_field', function () {
    $row = transitionRow(Status::Processing);
    $object = succeededObject([
        'image_url_expires_at' => '2026-11-27T23:59:59Z',
        'started_at' => '2026-11-27T01:00:31+01:00',
    ]);

    applyTransition($row, Transition::T11, Status::Succeeded, null, $object);

    $fresh = Generation::query()->findOrFail($row->id);
    expect($fresh->pixelforge_id)->toBe('gen_01JDKQ8Z5YTABLE');
    expect(keySorted($fresh->rates))->toBe(keySorted($object['rates']));
    expect(keySorted($fresh->usage))->toBe(keySorted($object['usage']));
    expect($fresh->image_url)->toBe('https://img.pixelforge.example/gen_01JDKQ8Z5YTABLE.png?sig=abc');
    expect($fresh->image_url_expires_at->toIso8601ZuluString())->toBe('2026-11-27T23:59:59Z');
    expect($fresh->submitted_at->toIso8601ZuluString())->toBe('2026-11-26T23:59:20Z');
    expect($fresh->started_at->toIso8601ZuluString())->toBe('2026-11-27T00:00:31Z');
    expect($fresh->completed_at->toIso8601ZuluString())->toBe('2026-11-26T23:59:59Z');
});

test('merge_stores_the_provider_error', function () {
    $row = transitionRow(Status::Processing);

    applyTransition($row, Transition::T11, Status::Failed, FailureCode::ProviderInternal, [
        'id' => 'gen_err',
        'status' => 'failed',
        'error' => ['code' => 'internal_error', 'message' => 'Something went wrong.'],
        'completed_at' => '2026-11-27T00:00:10Z',
    ]);

    $fresh = Generation::query()->findOrFail($row->id);
    expect($fresh->provider_error_code)->toBe('internal_error');
    expect($fresh->provider_error_message)->toBe('Something went wrong.');
    expect($fresh->failure_code)->toBe(FailureCode::ProviderInternal);
    expect($fresh->failure_source)->toBe('provider');
    expect($fresh->completed_at->toIso8601ZuluString())->toBe('2026-11-27T00:00:10Z');
});

test('merge_never_nulls_known_values', function (array $object) {
    $known = [
        'pixelforge_id' => 'gen_known',
        'rates' => succeededObject()['rates'],
        'usage' => succeededObject()['usage'],
        'image_url' => 'https://img.pixelforge.example/known.png',
        'image_url_expires_at' => '2026-11-27T23:00:00Z',
        'submitted_at' => '2026-11-26T22:00:00Z',
        'started_at' => '2026-11-26T22:00:05Z',
        'completed_at' => '2026-11-26T22:00:30Z',
        'provider_error_code' => 'internal_error',
        'provider_error_message' => 'Known message.',
    ];
    $row = transitionRow(Status::Processing, $known);

    applyTransition($row, Transition::T10, Status::Processing, null, $object);
    applyTransition($row, Transition::T11, Status::Failed, FailureCode::GenerationFailed, $object);

    $fresh = Generation::query()->findOrFail($row->id);
    expect($fresh->pixelforge_id)->toBe('gen_known');
    expect(keySorted($fresh->rates))->toBe(keySorted($known['rates']));
    expect(keySorted($fresh->usage))->toBe(keySorted($known['usage']));
    expect($fresh->image_url)->toBe('https://img.pixelforge.example/known.png');
    expect($fresh->image_url_expires_at->toIso8601ZuluString())->toBe('2026-11-27T23:00:00Z');
    expect($fresh->submitted_at->toIso8601ZuluString())->toBe('2026-11-26T22:00:00Z');
    expect($fresh->started_at->toIso8601ZuluString())->toBe('2026-11-26T22:00:05Z');
    expect($fresh->completed_at->toIso8601ZuluString())->toBe('2026-11-26T22:00:30Z');
    expect($fresh->provider_error_code)->toBe('internal_error');
    expect($fresh->provider_error_message)->toBe('Known message.');
})->with([
    'missing keys' => [['status' => 'processing']],
    'explicit nulls' => [[
        'id' => null, 'status' => 'processing', 'rates' => null, 'usage' => null, 'image_url' => null,
        'image_url_expires_at' => null, 'created_at' => null, 'started_at' => null, 'completed_at' => null, 'error' => null,
    ]],
    'an error without fields' => [['status' => 'failed', 'error' => ['code' => null, 'message' => null]]],
]);

test('known_values_are_replaced_by_newer_known_values', function () {
    $row = transitionRow(Status::Queued, ['image_url' => 'https://img.pixelforge.example/old.png', 'started_at' => '2026-11-26T22:00:05Z']);

    applyTransition($row, Transition::T10, Status::Processing, null, ['id' => 'gen_new', 'status' => 'processing', 'image_url' => 'https://img.pixelforge.example/new.png', 'started_at' => '2026-11-26T22:00:06Z']);

    $fresh = Generation::query()->findOrFail($row->id);
    expect($fresh->image_url)->toBe('https://img.pixelforge.example/new.png');
    expect($fresh->started_at->toIso8601ZuluString())->toBe('2026-11-26T22:00:06Z');
    expect($fresh->pixelforge_id)->toBe('gen_new');
});

test('a_refusal_without_a_provider_object_changes_no_column', function () {
    $row = transitionRow(Status::Queued, ['pixelforge_id' => 'gen_same']);
    $before = DB::table('generations')->where('id', $row->id)->first();

    applyTransition($row, Transition::T1, Status::Submitting, null, null, 'system', ['attempts' => 4]);

    expect(DB::table('generations')->where('id', $row->id)->first())->toEqual($before);
});

test('attributes_apply_only_with_an_accepted_transition', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-27T10:00:00Z'));
    $accepted = transitionRow(Status::Submitting);
    $refused = transitionRow(Status::Queued);
    $attributes = ['attempts' => 3, 'uncertain_cause' => 'timeout', 'next_check_at' => '2026-11-27T10:03:00Z'];

    applyTransition($accepted, Transition::T6, Status::Unconfirmed, null, null, 'system', $attributes);
    applyTransition($refused, Transition::T6, Status::Unconfirmed, null, null, 'system', $attributes);

    $a = Generation::query()->findOrFail($accepted->id);
    $r = Generation::query()->findOrFail($refused->id);
    expect($a->attempts)->toBe(3);
    expect($a->uncertain_cause)->toBe('timeout');
    expect($a->next_check_at->toIso8601ZuluString())->toBe('2026-11-27T10:03:00Z');
    expect($r->attempts)->toBe(0);
    expect($r->uncertain_cause)->toBeNull();
    expect($r->next_check_at)->toBeNull();
});

test('a_new_failure_records_its_source', function (FailureCode $code, string $source) {
    expect($code->source())->toBe($source);
})->with([
    [FailureCode::GenerationFailed, 'provider'],
    [FailureCode::ProviderInternal, 'provider'],
    [FailureCode::ProviderBusy, 'local'],
    [FailureCode::ContentPolicy, 'local'],
    [FailureCode::DailyLimit, 'local'],
    [FailureCode::AppError, 'local'],
]);

test('a_failed_row_without_a_code_never_becomes_succeeded', function () {
    $row = transitionRow(Status::Failed);

    $result = applyTransition($row, Transition::T12, Status::Succeeded, null, succeededObject());

    expectIgnored($row, $result, Transition::T12, Status::Succeeded, null, 'not_local_failure');
});

test('every_allowlisted_attribute_applies', function () {
    $row = transitionRow(Status::Submitting);

    applyTransition($row, Transition::T6, Status::Unconfirmed, null, null, 'system', [
        'attempts' => 5,
        'resend_count' => 2,
        'uncertain_cause' => 'network',
        'last_activity_at' => '2026-11-27T10:01:00Z',
        'next_check_at' => '2026-11-27T10:02:00Z',
        'sent_at' => '2026-11-27T10:00:30Z',
        'uncertain_attempt' => true,
    ]);

    $fresh = Generation::query()->findOrFail($row->id);
    expect($fresh->attempts)->toBe(5);
    expect($fresh->resend_count)->toBe(2);
    expect($fresh->uncertain_cause)->toBe('network');
    expect($fresh->last_activity_at->toIso8601ZuluString())->toBe('2026-11-27T10:01:00Z');
    expect($fresh->next_check_at->toIso8601ZuluString())->toBe('2026-11-27T10:02:00Z');
    expect($fresh->sent_at->toIso8601ZuluString())->toBe('2026-11-27T10:00:30Z');
    expect($fresh->uncertain_attempt)->toBeTrue();
});

test('a_different_pixelforge_id_merges_nothing_and_is_recorded', function () {
    $row = transitionRow(Status::Queued, ['pixelforge_id' => 'gen_known']);

    $result = applyTransition($row, Transition::T10, Status::Succeeded, null, succeededObject(['id' => 'gen_other']));

    $fresh = Generation::query()->findOrFail($row->id);
    expect($result->wasIgnored)->toBeTrue();
    expect($fresh->status)->toBe(Status::Queued);
    expect($fresh->pixelforge_id)->toBe('gen_known');
    expect($fresh->rates)->toBeNull();
    expect($fresh->usage)->toBeNull();
    expect($fresh->image_url)->toBeNull();
    expect($fresh->submitted_at)->toBeNull();
    expect($fresh->started_at)->toBeNull();
    expect($fresh->completed_at)->toBeNull();
    expect($fresh->charge_usd)->toBeNull();
    expect(evidenceRows('generation.transition'))->toBe([]);
    expect(evidenceRows('money.charge'))->toBe([]);
    expect(evidenceRows('generation.ignored_stale'))->toBe([[
        'actor' => 'system',
        'failure_code' => null,
        'from' => 'queued',
        'reason' => 'pixelforge_id_mismatch',
        'to' => 'succeeded',
        'via' => 'T10',
    ]]);
    expect(evidenceRows('audit.anomaly'))->toBe([[
        'kind' => 'pixelforge_id_mismatch',
        'known_pixelforge_id' => 'gen_known',
        'reported_pixelforge_id' => 'gen_other',
    ]]);
    expect(DB::table('audit_events')->where('type', 'audit.anomaly')->value('generation_id'))->toBe($row->id);
});

test('a_mismatched_id_is_refused_even_when_the_status_fits_nothing_else', function () {
    $row = transitionRow(Status::Succeeded, ['pixelforge_id' => 'gen_known']);

    $result = applyTransition($row, Transition::T11, Status::Succeeded, null, succeededObject(['id' => 'gen_other']));

    expect($result->wasIgnored)->toBeTrue();
    expect(evidenceRows('generation.ignored_stale')[0]['reason'])->toBe('pixelforge_id_mismatch');
    expect(evidenceRows('audit.anomaly'))->toHaveCount(1);
});

test('the_same_pixelforge_id_merges_normally', function () {
    $row = transitionRow(Status::Queued, ['pixelforge_id' => 'gen_01JDKQ8Z5YTABLE']);

    $result = applyTransition($row, Transition::T10, Status::Succeeded, null, succeededObject());

    expect($result->wasIgnored)->toBeFalse();
    expect(Generation::query()->findOrFail($row->id)->status)->toBe(Status::Succeeded);
    expect(evidenceRows('audit.anomaly'))->toBe([]);
});

test('an_object_without_an_id_merges_on_a_known_row', function () {
    $row = transitionRow(Status::Queued, ['pixelforge_id' => 'gen_known']);

    applyTransition($row, Transition::T10, Status::Processing, null, ['status' => 'processing', 'started_at' => '2026-11-27T00:00:31Z']);

    $fresh = Generation::query()->findOrFail($row->id);
    expect($fresh->status)->toBe(Status::Processing);
    expect($fresh->started_at->toIso8601ZuluString())->toBe('2026-11-27T00:00:31Z');
    expect(evidenceRows('audit.anomaly'))->toBe([]);
});

test('completed_at_is_frozen_once_succeeded', function () {
    $row = transitionRow(Status::Processing);
    applyTransition($row, Transition::T11, Status::Succeeded, null, succeededObject());

    applyTransition($row, Transition::T11, Status::Succeeded, null, succeededObject(['completed_at' => '2026-11-27T05:00:00Z']));

    expect(Generation::query()->findOrFail($row->id)->completed_at->toIso8601ZuluString())->toBe('2026-11-26T23:59:59Z');
});

test('a_refreshed_image_url_is_stored_but_the_expiry_stays_as_first_known', function () {
    $row = transitionRow(Status::Succeeded, [
        'pixelforge_id' => 'gen_01JDKQ8Z5YTABLE',
        'image_url' => 'https://img.pixelforge.example/old.png?sig=1',
        'image_url_expires_at' => '2026-11-27T23:59:59Z',
    ]);

    applyTransition($row, Transition::T11, Status::Succeeded, null, succeededObject([
        'image_url' => 'https://img.pixelforge.example/new.png?sig=2',
        'image_url_expires_at' => '2026-11-28T10:00:00Z',
    ]));

    $fresh = Generation::query()->findOrFail($row->id);
    expect($fresh->image_url)->toBe('https://img.pixelforge.example/new.png?sig=2');
    expect($fresh->image_url_expires_at->toIso8601ZuluString())->toBe('2026-11-27T23:59:59Z');
});

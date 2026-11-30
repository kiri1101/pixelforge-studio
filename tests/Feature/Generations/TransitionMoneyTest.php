<?php

use App\Generations\FailureCode;
use App\Generations\Generation;
use App\Generations\IllegalTransition;
use App\Generations\Status;
use App\Generations\Transition;
use App\Generations\TransitionRequest;
use App\Generations\TransitionService;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

covers(TransitionService::class);

function moneyRow(Status $status, array $attributes = []): Generation
{
    return Generation::factory()->create(array_merge(['status' => $status], $attributes));
}

function moneyApply(Generation $row, Transition $via, Status $to, ?array $object, ?FailureCode $code = null): Generation
{
    return app(TransitionService::class)->apply($row->id, new TransitionRequest($to, $via, $object, $code));
}

function moneySorted(array $map): array
{
    ksort($map);

    return array_map(fn ($v) => is_array($v) ? moneySorted($v) : $v, $map);
}

function moneyEvidence(string $type): array
{
    return DB::table('audit_events')->where('type', $type)->orderBy('id')->get()
        ->map(fn ($row) => moneySorted(json_decode($row->payload, true)))->all();
}

function moneyRates(): array
{
    return [
        'input_text_tokens' => '5.00',
        'input_image_tokens' => '10.00',
        'output_tokens' => '40.00',
        'reasoning_tokens' => '12.50',
    ];
}

function moneyObject(array $overrides = []): array
{
    return array_merge([
        'id' => 'gen_01JDKQ8Z5YMONEY',
        'status' => 'succeeded',
        'prompt' => 'A lighthouse at dawn, oil on canvas',
        'size' => '1024x1024',
        'quality' => 'medium',
        'reference_images' => ['https://example.com/ref.png'],
        'rates' => moneyRates(),
        'usage' => [
            'input_text_tokens' => 103,
            'input_image_tokens' => 765,
            'output_tokens' => 1100,
            'reasoning_tokens' => 1337,
        ],
        'image_url' => 'https://img.pixelforge.example/gen_01JDKQ8Z5YMONEY.png?sig=abc',
        'metadata' => ['local_id' => '0b6f2c52-3f0e-4d3c-9d55-6a1f6f7b6a11'],
        'created_at' => '2026-11-26T23:59:20Z',
        'started_at' => '2026-11-26T23:59:31Z',
        'completed_at' => '2026-11-26T23:59:59Z',
        'error' => null,
    ], $overrides);
}

function storedMoney(string $id): object
{
    return DB::table('generations')->where('id', $id)
        ->selectRaw('provider_cost_usd::text as cost, charge_usd::text as charge, charge_policy')->first();
}

test('charge_is_applied_once_for_two_successes', function () {
    $row = moneyRow(Status::Submitting);

    $first = moneyApply($row, Transition::T4, Status::Succeeded, moneyObject());
    $second = moneyApply($row, Transition::T8, Status::Succeeded, moneyObject());
    $third = moneyApply($row, Transition::T11, Status::Succeeded, moneyObject(['usage' => [
        'input_text_tokens' => 1, 'input_image_tokens' => 0, 'output_tokens' => 1, 'reasoning_tokens' => 0,
    ]]));

    expect($first->wasIgnored)->toBeFalse();
    expect($second->wasIgnored)->toBeTrue();
    expect($third->wasIgnored)->toBeTrue();
    expect((string) $first->provider_cost_usd)->toBe('0.0688775');
    expect((string) $first->charge_usd)->toBe('0.086096875');
    expect(storedMoney($row->id))->toEqual((object) ['cost' => '0.0688775', 'charge' => '0.086096875', 'charge_policy' => 'standard']);
    expect(Generation::query()->findOrFail($row->id)->usage['input_text_tokens'])->toBe(103);
    expect(moneyEvidence('money.charge'))->toBe([moneySorted([
        'charge_policy' => 'standard',
        'charge_usd' => '0.086096875',
        'markup' => '1.25',
        'provider_cost_usd' => '0.0688775',
        'rates' => moneyRates(),
        'usage' => moneyObject()['usage'],
        'via' => 'T4',
    ])]);
    expect(moneyEvidence('generation.ignored_stale'))->toHaveCount(2);
});

test('the_charge_uses_the_markup_stored_on_the_row', function () {
    config(['pixelforge.markup' => '9.99']);
    $row = moneyRow(Status::Queued, ['markup' => '1.30']);

    $result = moneyApply($row, Transition::T10, Status::Succeeded, moneyObject());

    expect($result->charge_usd->isEqualTo(BigDecimal::of('0.08954075')))->toBeTrue();
    expect(storedMoney($row->id)->charge)->toBe('0.089540750');
});

test('the_charge_uses_rates_and_usage_already_on_the_row', function () {
    $row = moneyRow(Status::Processing, [
        'rates' => moneyRates(),
        'usage' => ['input_text_tokens' => 40, 'input_image_tokens' => 0, 'output_tokens' => 280, 'reasoning_tokens' => 0],
    ]);

    moneyApply($row, Transition::T11, Status::Succeeded, ['id' => 'gen_bare', 'status' => 'succeeded', 'completed_at' => '2026-11-27T00:00:00Z']);

    expect(storedMoney($row->id))->toEqual((object) ['cost' => '0.0114', 'charge' => '0.014250', 'charge_policy' => 'standard']);
});

test('failure_costs_nothing', function (Status $from, Transition $via, FailureCode $code) {
    $row = moneyRow($from);

    moneyApply($row, $via, Status::Failed, moneyObject(['status' => 'failed', 'error' => ['code' => 'generation_failed', 'message' => 'Failed.']]), $code);

    expect(storedMoney($row->id))->toEqual((object) ['cost' => '0', 'charge' => '0', 'charge_policy' => 'standard']);
    expect(moneyEvidence('money.charge'))->toBe([]);
    expect(moneyEvidence('audit.anomaly'))->toBe([]);
})->with([
    'T4 provider' => [Status::Submitting, Transition::T4, FailureCode::GenerationFailed],
    'T11 provider' => [Status::Processing, Transition::T11, FailureCode::ProviderInternal],
    'T5 local' => [Status::Submitting, Transition::T5, FailureCode::ContentPolicy],
]);

test('t12_records_provider_cost_and_zero_charge', function () {
    $row = moneyRow(Status::Failed, [
        'failure_code' => FailureCode::ProviderBusy,
        'failure_source' => 'local',
        'provider_cost_usd' => '0',
        'charge_usd' => '0',
    ]);
    $object = moneyObject(['usage' => ['input_text_tokens' => 40, 'input_image_tokens' => 0, 'output_tokens' => 280, 'reasoning_tokens' => 0]]);

    $result = moneyApply($row, Transition::T12, Status::Succeeded, $object);

    expect($result->status)->toBe(Status::Succeeded);
    expect(storedMoney($row->id))->toEqual((object) ['cost' => '0.0114', 'charge' => '0', 'charge_policy' => 'absorbed_anomaly']);
    expect(moneyEvidence('money.charge'))->toBe([moneySorted([
        'charge_policy' => 'absorbed_anomaly',
        'charge_usd' => '0',
        'markup' => '1.25',
        'provider_cost_usd' => '0.0114',
        'rates' => moneyRates(),
        'usage' => $object['usage'],
        'via' => 'T12',
    ])]);
    expect(moneyEvidence('audit.anomaly'))->toBe([[
        'failure_code' => 'provider_busy',
        'kind' => 'contract_anomaly',
        'pixelforge_id' => 'gen_01JDKQ8Z5YMONEY',
        'provider_cost_usd' => '0.0114',
    ]]);
});

test('completed_at_comes_from_provider_object_not_receipt_time', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-27T00:03:00Z'));
    $row = moneyRow(Status::Processing);

    moneyApply($row, Transition::T11, Status::Succeeded, moneyObject(['completed_at' => '2026-11-26T23:59:59Z']));

    expect(Generation::query()->findOrFail($row->id)->completed_at->toIso8601ZuluString())->toBe('2026-11-26T23:59:59Z');
    expect(DB::table('generations')->where('id', $row->id)->selectRaw("to_char(completed_at at time zone 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS') as c")->value('c'))->toBe('2026-11-26T23:59:59');
});

test('a_success_without_completed_at_leaves_it_unknown', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-27T00:03:00Z'));
    $row = moneyRow(Status::Processing);
    $object = moneyObject();
    unset($object['completed_at']);

    moneyApply($row, Transition::T11, Status::Succeeded, $object);

    expect(Generation::query()->findOrFail($row->id)->completed_at)->toBeNull();
});

test('a_float_rate_throws_and_rolls_back', function (string $type) {
    $row = moneyRow(Status::Submitting);
    $rates = moneyRates();
    $rates[$type] = 5.0;

    expect(fn () => moneyApply($row, Transition::T4, Status::Succeeded, moneyObject(['rates' => $rates])))
        ->toThrow(InvalidArgumentException::class);

    $fresh = Generation::query()->findOrFail($row->id);
    expect($fresh->status)->toBe(Status::Submitting);
    expect($fresh->rates)->toBeNull();
    expect($fresh->pixelforge_id)->toBeNull();
    expect(storedMoney($row->id))->toEqual((object) ['cost' => null, 'charge' => null, 'charge_policy' => 'standard']);
    expect(DB::table('audit_events')->count())->toBe(0);
})->with(['input_text_tokens', 'input_image_tokens', 'output_tokens', 'reasoning_tokens']);

test('a_float_rate_is_never_stored_even_without_a_charge', function () {
    $row = moneyRow(Status::Submitting);

    expect(fn () => moneyApply($row, Transition::T4, Status::Queued, ['id' => 'gen_float', 'status' => 'queued', 'rates' => array_merge(moneyRates(), ['output_tokens' => 40.0])]))
        ->toThrow(InvalidArgumentException::class);

    expect(Generation::query()->findOrFail($row->id)->rates)->toBeNull();
});

test('non_integer_usage_throws_and_rolls_back', function (mixed $tokens) {
    $row = moneyRow(Status::Processing);
    $object = moneyObject();
    $object['usage']['output_tokens'] = $tokens;

    expect(fn () => moneyApply($row, Transition::T11, Status::Succeeded, $object))->toThrow(InvalidArgumentException::class);

    expect(Generation::query()->findOrFail($row->id)->status)->toBe(Status::Processing);
    expect(DB::table('audit_events')->count())->toBe(0);
})->with(['float' => [1100.0], 'string' => ['1100']]);

test('a_success_without_rates_or_usage_throws_and_rolls_back', function (string $missing) {
    $row = moneyRow(Status::Processing);
    $object = moneyObject();
    unset($object[$missing]);

    expect(fn () => moneyApply($row, Transition::T11, Status::Succeeded, $object))->toThrow(IllegalTransition::class);

    expect(Generation::query()->findOrFail($row->id)->status)->toBe(Status::Processing);
    expect(storedMoney($row->id)->charge)->toBeNull();
    expect(DB::table('audit_events')->count())->toBe(0);
})->with(['rates', 'usage']);

test('a_refused_success_charges_nothing', function () {
    $row = moneyRow(Status::Pending);

    $result = moneyApply($row, Transition::T4, Status::Succeeded, moneyObject());

    expect($result->wasIgnored)->toBeTrue();
    expect(storedMoney($row->id))->toEqual((object) ['cost' => null, 'charge' => null, 'charge_policy' => 'standard']);
    expect(moneyEvidence('money.charge'))->toBe([]);
});

test('money_columns_are_unscaled_numeric', function () {
    $types = collect(DB::select("select column_name, data_type, numeric_scale from information_schema.columns where table_name = 'generations' and column_name in ('markup', 'estimate_min_usd', 'estimate_max_usd', 'provider_cost_usd', 'charge_usd') order by column_name"))
        ->map(fn ($c) => [$c->column_name, $c->data_type, $c->numeric_scale])->all();

    expect($types)->toBe([
        ['charge_usd', 'numeric', null],
        ['estimate_max_usd', 'numeric', null],
        ['estimate_min_usd', 'numeric', null],
        ['markup', 'numeric', null],
        ['provider_cost_usd', 'numeric', null],
    ]);
});

test('success_charges_exactly_once', function () {
    $fixture = json_decode((string) file_get_contents(base_path('tests/Fixtures/pixelforge/get_succeeded.json')), true, 512, JSON_THROW_ON_ERROR);
    $object = $fixture['body'];
    $row = moneyRow(Status::Processing);

    $first = moneyApply($row, Transition::T11, Status::Succeeded, $object);
    $second = moneyApply($row, Transition::T11, Status::Succeeded, $object);

    expect($first->wasIgnored)->toBeFalse();
    expect($second->wasIgnored)->toBeTrue();
    expect($first->pixelforge_id)->toBe($object['id']);
    expect($first->provider_cost_usd->isEqualTo(BigDecimal::of('0.0118675')))->toBeTrue();
    expect($first->charge_usd->isEqualTo(BigDecimal::of('0.014834375')))->toBeTrue();
    $stored = Generation::query()->findOrFail($row->id);
    expect($stored->charge_usd->isEqualTo(BigDecimal::of('0.014834375')))->toBeTrue();
    expect(moneyEvidence('money.charge'))->toHaveCount(1);
});

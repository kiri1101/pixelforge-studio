<?php

use App\Generations\Generation;
use App\Generations\Status;
use App\Generations\Transition;
use App\Generations\TransitionRequest;
use App\Generations\TransitionService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;

uses(DatabaseMigrations::class);

covers(TransitionService::class);

beforeEach(function () {
    $this->succeeded = fn (array $rates) => [
        'id' => 'gen_01JDKQ8Z5YROLLBACK',
        'status' => 'succeeded',
        'rates' => $rates,
        'usage' => ['input_text_tokens' => 103, 'input_image_tokens' => 765, 'output_tokens' => 1100, 'reasoning_tokens' => 1337],
        'image_url' => 'https://img.pixelforge.example/gen_01JDKQ8Z5YROLLBACK.png?sig=abc',
        'completed_at' => '2026-11-26T23:59:59Z',
    ];
    $this->rates = ['input_text_tokens' => '5.00', 'input_image_tokens' => '10.00', 'output_tokens' => '40.00', 'reasoning_tokens' => '12.50'];
});

afterEach(function () {
    DB::unprepared('DROP TRIGGER IF EXISTS refuse_money_charge ON audit_events; DROP FUNCTION IF EXISTS refuse_money_charge();');
});

test('a_failure_after_the_row_is_saved_rolls_everything_back', function () {
    $row = Generation::factory()->create(['status' => Status::Submitting]);
    DB::unprepared(<<<'SQL'
CREATE FUNCTION refuse_money_charge() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF NEW.type = 'money.charge' THEN
        RAISE EXCEPTION 'money.charge refused by test trigger';
    END IF;
    RETURN NEW;
END
$$;
CREATE TRIGGER refuse_money_charge BEFORE INSERT ON audit_events FOR EACH ROW EXECUTE FUNCTION refuse_money_charge();
SQL);
    expect(DB::transactionLevel())->toBe(0);

    $thrown = null;
    try {
        app(TransitionService::class)->apply($row->id, new TransitionRequest(Status::Succeeded, Transition::T4, ($this->succeeded)($this->rates)));
    } catch (Throwable $e) {
        $thrown = $e;
    }

    expect(DB::transactionLevel())->toBe(0);
    $stored = DB::table('generations')->where('id', $row->id)->first();
    expect($stored->status)->toBe('submitting');
    expect($stored->charge_usd)->toBeNull();
    expect($stored->provider_cost_usd)->toBeNull();
    expect($stored->pixelforge_id)->toBeNull();
    expect($stored->rates)->toBeNull();
    expect(DB::table('audit_events')->count())->toBe(0);

    expect($thrown)->toBeInstanceOf(QueryException::class);
    expect($thrown->getMessage())->toContain('money.charge refused by test trigger');
});

test('without_the_trigger_the_same_request_commits', function () {
    $row = Generation::factory()->create(['status' => Status::Submitting]);

    app(TransitionService::class)->apply($row->id, new TransitionRequest(Status::Succeeded, Transition::T4, ($this->succeeded)($this->rates)));

    expect(DB::table('generations')->where('id', $row->id)->selectRaw('status, charge_usd::text as charge')->first())
        ->toEqual((object) ['status' => 'succeeded', 'charge' => '0.086096875']);
    expect(DB::table('audit_events')->orderBy('id')->pluck('type')->all())->toBe(['generation.transition', 'money.charge']);
});

test('a_float_rate_in_the_object_is_rejected_before_any_write', function () {
    $row = Generation::factory()->create(['status' => Status::Submitting]);
    $rates = array_merge($this->rates, ['output_tokens' => 40.0]);

    expect(fn () => app(TransitionService::class)->apply($row->id, new TransitionRequest(Status::Succeeded, Transition::T4, ($this->succeeded)($rates))))
        ->toThrow(InvalidArgumentException::class);

    $stored = DB::table('generations')->where('id', $row->id)->first();
    expect($stored->status)->toBe('submitting');
    expect($stored->charge_usd)->toBeNull();
    expect($stored->rates)->toBeNull();
    expect(DB::table('audit_events')->count())->toBe(0);
});

test('a_float_rate_already_stored_is_rejected_before_any_write', function () {
    $row = Generation::factory()->create(['status' => Status::Processing]);
    DB::table('generations')->where('id', $row->id)->update(['rates' => '{"input_text_tokens": 5.00, "input_image_tokens": "10.00", "output_tokens": "40.00", "reasoning_tokens": "12.50"}']);
    $object = ($this->succeeded)($this->rates);
    unset($object['rates']);

    expect(fn () => app(TransitionService::class)->apply($row->id, new TransitionRequest(Status::Succeeded, Transition::T11, $object)))
        ->toThrow(InvalidArgumentException::class);

    $stored = DB::table('generations')->where('id', $row->id)->first();
    expect($stored->status)->toBe('processing');
    expect($stored->charge_usd)->toBeNull();
    expect($stored->pixelforge_id)->toBeNull();
    expect(DB::table('audit_events')->count())->toBe(0);
});

<?php

namespace App\Generations;

use App\Audit\AuditLog;
use App\Money\CostCalculator;
use App\Money\Decimal;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class TransitionService
{
    private const CALLER_ATTRIBUTES = [
        'attempts', 'resend_count', 'uncertain_cause', 'last_activity_at',
        'next_check_at', 'sent_at', 'uncertain_attempt',
    ];

    private const PROVIDER_EXPIRY_FIELD = 'image_url_expires_at';

    public function __construct(private readonly CostCalculator $calculator) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function submit(array $attributes): Generation
    {
        return DB::transaction(function () use ($attributes): Generation {
            $generation = new Generation;
            $generation->forceFill($attributes + ['status' => Status::Pending]);
            $generation->save();

            AuditLog::evidence('generation.transition', [
                'from' => null,
                'to' => Status::Pending->value,
                'via' => 'submit',
                'prompt' => $generation->prompt,
                'reference_images' => $generation->reference_images,
            ], $generation->id);

            return $generation;
        });
    }

    public function apply(string $generationId, TransitionRequest $r): Generation
    {
        $this->assertWellFormed($r);

        return DB::transaction(function () use ($generationId, $r): Generation {
            $generation = Generation::query()->lockForUpdate()->findOrFail($generationId);
            $from = $generation->status;

            $reported = $r->providerObject['id'] ?? null;
            $known = $generation->pixelforge_id;
            $mismatch = $known !== null && $reported !== null && $reported !== $known;

            if (! $mismatch) {
                $this->merge($generation, $r->providerObject);
            }

            $reason = $mismatch ? 'pixelforge_id_mismatch' : $this->refusal($generation, $r);
            if ($reason !== null) {
                $generation->save();
                $generation->wasIgnored = true;
                AuditLog::evidence('generation.ignored_stale', $this->payload($from, $r) + ['reason' => $reason], $generation->id);
                if ($mismatch) {
                    AuditLog::evidence('audit.anomaly', [
                        'kind' => 'pixelforge_id_mismatch',
                        'known_pixelforge_id' => $known,
                        'reported_pixelforge_id' => $reported,
                    ], $generation->id);
                }

                return $generation;
            }

            $generation->fill($r->attributes);
            $this->applyEffects($generation, $r);
            $charged = $r->to === Status::Succeeded;
            if ($charged) {
                $this->charge($generation, $r->via);
            }
            $generation->save();

            AuditLog::evidence('generation.transition', $this->payload($from, $r), $generation->id);
            if ($charged) {
                $this->recordCharge($generation, $r->via);
            }

            return $generation;
        });
    }

    private static function fromStatus(Transition $via): Status
    {
        return match ($via) {
            Transition::T1, Transition::T2 => Status::Pending,
            Transition::T3, Transition::T4, Transition::T5, Transition::T6 => Status::Submitting,
            Transition::T7, Transition::T8, Transition::T9 => Status::Unconfirmed,
            Transition::T10 => Status::Queued,
            Transition::T11 => Status::Processing,
            Transition::T12 => Status::Failed,
        };
    }

    /**
     * @return list<Status>
     */
    private static function targets(Transition $via): array
    {
        return match ($via) {
            Transition::T1, Transition::T7 => [Status::Submitting],
            Transition::T2, Transition::T5, Transition::T9 => [Status::Failed],
            Transition::T3 => [Status::Pending],
            Transition::T4, Transition::T8 => [Status::Queued, Status::Processing, Status::Succeeded, Status::Failed],
            Transition::T6 => [Status::Unconfirmed],
            Transition::T10 => [Status::Processing, Status::Succeeded, Status::Failed],
            Transition::T11 => [Status::Succeeded, Status::Failed],
            Transition::T12 => [Status::Succeeded],
        };
    }

    /**
     * @return list<FailureCode>
     */
    private static function failureCodes(Transition $via): array
    {
        return match ($via) {
            Transition::T2 => [FailureCode::DailyLimit],
            Transition::T4, Transition::T8, Transition::T10, Transition::T11 => [FailureCode::GenerationFailed, FailureCode::ProviderInternal],
            Transition::T5 => [FailureCode::ProviderBusy, FailureCode::ContentPolicy, FailureCode::DailyLimit],
            Transition::T9 => [FailureCode::AppError],
            default => [],
        };
    }

    private function assertWellFormed(TransitionRequest $r): void
    {
        if (! in_array($r->to, self::targets($r->via), true)) {
            throw new IllegalTransition("{$r->via->value} cannot lead to {$r->to->value}.");
        }

        $codes = $r->to === Status::Failed ? self::failureCodes($r->via) : [];
        if ($r->failureCode === null ? $codes !== [] : ! in_array($r->failureCode, $codes, true)) {
            throw new IllegalTransition("{$r->via->value} to {$r->to->value} does not take that failure code.");
        }

        if (preg_match('/\A(system|owner:[0-9]+)\z/', $r->actor) !== 1) {
            throw new IllegalTransition('Unknown actor.');
        }

        if (array_diff(array_keys($r->attributes), self::CALLER_ATTRIBUTES) !== []) {
            throw new IllegalTransition('Callers may only set the retry-tracking attributes.');
        }

        if (array_key_exists('uncertain_attempt', $r->attributes) && $r->attributes['uncertain_attempt'] !== true) {
            throw new IllegalTransition('Callers may only raise uncertain_attempt.');
        }
    }

    private function refusal(Generation $generation, TransitionRequest $r): ?string
    {
        return match (true) {
            $generation->status !== self::fromStatus($r->via) => 'status_mismatch',
            $r->via === Transition::T12 && $generation->failure_code?->source() !== 'local' => 'not_local_failure',
            in_array($r->via, [Transition::T3, Transition::T5], true) && $generation->uncertain_attempt => 'uncertain_attempt',
            $r->via === Transition::T9 && ! str_starts_with($r->actor, 'owner:') => 'not_owner',
            default => null,
        };
    }

    private function applyEffects(Generation $generation, TransitionRequest $r): void
    {
        $generation->status = $r->to;

        if ($r->failureCode !== null) {
            $generation->failure_code = $r->failureCode;
            $generation->failure_source = $r->failureCode->source();
            $generation->provider_cost_usd = BigDecimal::zero();
            $generation->charge_usd = BigDecimal::zero();
        }

        if (in_array($r->via, [Transition::T1, Transition::T3, Transition::T7], true)) {
            $generation->cycle_started_at = CarbonImmutable::now('UTC');
        }

        if ($r->via === Transition::T6 && $generation->unconfirmed_since === null) {
            $generation->unconfirmed_since = CarbonImmutable::now('UTC');
        }

        if (in_array($r->via, [Transition::T4, Transition::T8], true)) {
            $generation->parked_at = null;
            $generation->unconfirmed_since = null;
            $generation->uncertain_attempt = false;
        }
    }

    private function charge(Generation $generation, Transition $via): void
    {
        if ($generation->rates === null || $generation->usage === null) {
            throw new IllegalTransition('A success needs the rates and the usage.');
        }

        $cost = $this->calculator->providerCost($generation->usage, $generation->rates);
        $absorbed = $via === Transition::T12;

        $generation->provider_cost_usd = $cost;
        $generation->charge_usd = $absorbed ? BigDecimal::zero() : $this->calculator->charge($cost, $generation->markup);
        $generation->charge_policy = $absorbed ? 'absorbed_anomaly' : 'standard';
    }

    private function recordCharge(Generation $generation, Transition $via): void
    {
        $stored = $generation->getAttributes();

        AuditLog::evidence('money.charge', [
            'via' => $via->value,
            'provider_cost_usd' => $stored['provider_cost_usd'],
            'charge_usd' => $stored['charge_usd'],
            'markup' => $stored['markup'],
            'charge_policy' => $generation->charge_policy,
            'rates' => $generation->rates,
            'usage' => $generation->usage,
        ], $generation->id);

        if ($via === Transition::T12) {
            AuditLog::evidence('audit.anomaly', [
                'kind' => 'contract_anomaly',
                'failure_code' => $stored['failure_code'],
                'pixelforge_id' => $generation->pixelforge_id,
                'provider_cost_usd' => $stored['provider_cost_usd'],
            ], $generation->id);
        }
    }

    /**
     * @return array<string, string|null>
     */
    private function payload(Status $from, TransitionRequest $r): array
    {
        return [
            'via' => $r->via->value,
            'from' => $from->value,
            'to' => $r->to->value,
            'failure_code' => $r->failureCode?->value,
            'actor' => $r->actor,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $object
     */
    private function merge(Generation $generation, ?array $object): void
    {
        if ($object === null) {
            return;
        }

        foreach ($this->providerFields($object, $generation) as $column => $value) {
            if ($value !== null) {
                $generation->{$column} = $value;
            }
        }
    }

    /**
     * @param  array<string, mixed>  $object
     * @return array<string, mixed>
     */
    private function providerFields(array $object, Generation $generation): array
    {
        $error = is_array($object['error'] ?? null) ? $object['error'] : [];
        $open = $generation->status !== Status::Succeeded;

        return [
            'pixelforge_id' => $object['id'] ?? null,
            'rates' => $open ? $this->rates($object['rates'] ?? null) : null,
            'usage' => $open ? $this->usage($object['usage'] ?? null) : null,
            'image_url' => $object['image_url'] ?? null,
            'image_url_expires_at' => $generation->image_url_expires_at === null ? $this->time($object[self::PROVIDER_EXPIRY_FIELD] ?? null) : null,
            'submitted_at' => $this->time($object['created_at'] ?? null),
            'started_at' => $this->time($object['started_at'] ?? null),
            'completed_at' => $open ? $this->time($object['completed_at'] ?? null) : null,
            'provider_error_code' => $error['code'] ?? null,
            'provider_error_message' => $error['message'] ?? null,
        ];
    }

    /**
     * @return array<string, string|int>|null
     */
    private function rates(mixed $rates): ?array
    {
        if (! is_array($rates)) {
            return null;
        }

        foreach ($rates as $rate) {
            Decimal::of($rate);
        }

        return $rates;
    }

    /**
     * @return array<string, int>|null
     */
    private function usage(mixed $usage): ?array
    {
        if (! is_array($usage)) {
            return null;
        }

        foreach ($usage as $tokens) {
            if (! is_int($tokens)) {
                throw new InvalidArgumentException('Token counts must be integers.');
            }
        }

        return $usage;
    }

    private function time(mixed $value): ?CarbonImmutable
    {
        return is_string($value) ? CarbonImmutable::parse($value)->utc() : null;
    }
}

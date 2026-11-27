<?php

namespace App\Generations;

use App\Flags\AppFlags;
use App\Jobs\SubmitGeneration;
use Illuminate\Support\Facades\DB;

final class Dispatcher
{
    private const GATE_NAMESPACE = 1_100_000_100;

    private const SLOTS = 3;

    public function __construct(
        private readonly TransitionService $transitions,
        private readonly AppFlags $flags,
    ) {}

    public function run(?string $label = null): int
    {
        $labels = Generation::query()
            ->where('status', Status::Pending->value)
            ->when($label !== null, fn ($query) => $query->where('api_key_label', $label))
            ->distinct()
            ->orderBy('api_key_label')
            ->pluck('api_key_label');

        $granted = 0;
        foreach ($labels as $name) {
            $granted += DB::transaction(fn (): int => $this->fill($name));
        }

        return $granted;
    }

    public function grantResend(string $id): bool
    {
        $label = Generation::query()->whereKey($id)->value('api_key_label');
        if ($label === null) {
            return false;
        }

        return DB::transaction(function () use ($id, $label): bool {
            $this->lock($label);

            $parked = Generation::query()
                ->whereKey($id)
                ->where('status', Status::Unconfirmed->value)
                ->whereNotNull('parked_at')
                ->exists();

            if (! $parked || ! $this->open($label)) {
                return false;
            }

            return $this->grant($id, Transition::T7);
        });
    }

    private function fill(string $label): int
    {
        $this->lock($label);

        $granted = 0;
        while ($this->open($label)) {
            $id = Generation::query()
                ->where('api_key_label', $label)
                ->where('status', Status::Pending->value)
                ->orderBy('created_at')
                ->orderBy('id')
                ->value('id');

            if ($id === null) {
                break;
            }

            if ($this->grant($id, Transition::T1)) {
                $granted++;
            }
        }

        return $granted;
    }

    private function grant(string $id, Transition $via): bool
    {
        $row = $this->transitions->apply($id, new TransitionRequest(Status::Submitting, $via));
        if ($row->wasIgnored) {
            return false;
        }

        SubmitGeneration::dispatch($id)->afterCommit();

        return true;
    }

    private function lock(string $label): void
    {
        DB::select('select pg_advisory_xact_lock(?::int, hashtext(?))', [self::GATE_NAMESPACE, $label]);
    }

    private function open(string $label): bool
    {
        return Generation::query()->where('api_key_label', $label)->slot()->count() < self::SLOTS
            && ! $this->flags->isActive("paused:{$label}")
            && ! $this->flags->isActive("daily_block:{$label}");
    }
}

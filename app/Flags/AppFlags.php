<?php

namespace App\Flags;

use App\Audit\AuditLog;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class AppFlags
{
    private const TIME_FORMAT = 'Y-m-d H:i:s.uP';

    public function isActive(string $key): bool
    {
        return $this->active($key)->exists();
    }

    public function set(string $key, ?CarbonImmutable $expiresAt, string $actor): void
    {
        $now = CarbonImmutable::now('UTC');

        DB::transaction(function () use ($key, $expiresAt, $actor, $now): void {
            DB::table('app_flags')->insert([
                'key' => $key,
                'set_at' => $now->format(self::TIME_FORMAT),
                'expires_at' => $expiresAt?->utc()->format(self::TIME_FORMAT),
            ]);

            AuditLog::evidence('flag.set', [
                'key' => $key,
                'expires_at' => $expiresAt?->utc()->format(self::TIME_FORMAT),
                'actor' => $actor,
            ]);
        });
    }

    public function clear(string $key, string $actor): void
    {
        $now = CarbonImmutable::now('UTC');

        DB::transaction(function () use ($key, $actor, $now): void {
            $cleared = $this->active($key)->update([
                'cleared_at' => $now->format(self::TIME_FORMAT),
                'cleared_by' => $actor,
            ]);

            if ($cleared > 0) {
                AuditLog::evidence('flag.clear', ['key' => $key, 'actor' => $actor]);
            }
        });
    }

    private function active(string $key): Builder
    {
        $now = CarbonImmutable::now('UTC')->format(self::TIME_FORMAT);

        return DB::table('app_flags')
            ->where('key', $key)
            ->whereNull('cleared_at')
            ->where(function (Builder $expiry) use ($now) {
                $expiry->whereNull('expires_at')->orWhere('expires_at', '>', $now);
            });
    }
}

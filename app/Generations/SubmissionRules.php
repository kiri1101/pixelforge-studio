<?php

namespace App\Generations;

use App\Flags\AppFlags;
use App\Models\User;
use App\Pricing\PricingSnapshot;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\RateLimiter;

final class SubmissionRules
{
    public const USER_LOCK = 1_100_000_200;

    public const PAUSED = 'Generation is temporarily unavailable.';

    public const DAILY_BLOCK = "Today's capacity is used up; it resets at 00:00 UTC.";

    public const RESERVE = "Today's capacity is reserved; it resets at 00:00 UTC.";

    public const DAILY_CAP = "You've reached today's limit of 20 images.";

    public const ACTIVE_CAP = 'You have 2 images in progress…';

    public const RATE = "You're sending too fast…";

    public const NO_PRICING = 'Prices are loading. Please try again in a moment.';

    private const TIME_FORMAT = 'Y-m-d H:i:s.uP';

    private const RESERVE_LIMIT = 400;

    private const DAILY_LIMIT = 20;

    private const ACTIVE_LIMIT = 2;

    private const RATE_LIMIT = 10;

    private const RATE_WINDOW_SECONDS = 60;

    public function __construct(private readonly AppFlags $flags) {}

    public function check(User $user, string $label): ?string
    {
        return match (true) {
            ! PricingSnapshot::query()->exists() => self::NO_PRICING,
            $this->flags->isActive("paused:{$label}") => self::PAUSED,
            $this->flags->isActive("daily_block:{$label}") => self::DAILY_BLOCK,
            ! $user->is_operator && $this->sentToday($label) >= self::RESERVE_LIMIT => self::RESERVE,
            $this->createdToday($user) >= self::DAILY_LIMIT => self::DAILY_CAP,
            $this->active($user) >= self::ACTIVE_LIMIT => self::ACTIVE_CAP,
            RateLimiter::tooManyAttempts($this->rateKey($user), self::RATE_LIMIT) => self::RATE,
            default => null,
        };
    }

    public function recordAccepted(User $user): void
    {
        RateLimiter::hit($this->rateKey($user), self::RATE_WINDOW_SECONDS);
    }

    private function sentToday(string $label): int
    {
        [$start, $end] = $this->today();

        return Generation::query()
            ->where('api_key_label', $label)
            ->where('sent_at', '>=', $start)
            ->where('sent_at', '<', $end)
            ->count();
    }

    private function createdToday(User $user): int
    {
        [$start, $end] = $this->today();

        return Generation::query()
            ->where('user_id', $user->id)
            ->where('created_at', '>=', $start)
            ->where('created_at', '<', $end)
            ->count();
    }

    private function active(User $user): int
    {
        return Generation::query()->active()->where('user_id', $user->id)->count();
    }

    private function rateKey(User $user): string
    {
        return "submissions:{$user->id}";
    }

    /**
     * @return array{string, string}
     */
    private function today(): array
    {
        $start = CarbonImmutable::now('UTC')->startOfDay();

        return [$start->format(self::TIME_FORMAT), $start->addDay()->format(self::TIME_FORMAT)];
    }
}

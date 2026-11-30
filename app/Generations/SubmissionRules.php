<?php

namespace App\Generations;

use App\Models\User;

final class SubmissionRules
{
    public const USER_LOCK = 1_100_000_200;

    public const PAUSED = '';

    public const DAILY_BLOCK = '';

    public const RESERVE = '';

    public const DAILY_CAP = '';

    public const ACTIVE_CAP = '';

    public const RATE = '';

    public const NO_PRICING = '';

    public function check(User $user, string $label): ?string
    {
        return null;
    }
}

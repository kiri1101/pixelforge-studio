<?php

namespace App\Generations;

enum FailureCode: string
{
    case GenerationFailed = 'generation_failed';
    case ProviderInternal = 'provider_internal';
    case ProviderBusy = 'provider_busy';
    case ContentPolicy = 'content_policy';
    case DailyLimit = 'daily_limit';
    case AppError = 'app_error';

    public function source(): string
    {
        return match ($this) {
            self::GenerationFailed, self::ProviderInternal => 'provider',
            default => 'local',
        };
    }
}

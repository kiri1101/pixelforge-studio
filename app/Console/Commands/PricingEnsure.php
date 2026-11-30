<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('pricing:ensure')]
#[Description('Fetch pricing once at startup when no snapshot exists')]
class PricingEnsure extends Command
{
    public const TIMEOUT_SECONDS = 5;

    public function handle(): int
    {
        return self::SUCCESS;
    }
}

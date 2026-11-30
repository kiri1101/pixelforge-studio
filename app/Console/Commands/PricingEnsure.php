<?php

namespace App\Console\Commands;

use App\Audit\OperationalLogger;
use App\Pixelforge\PricingRefresher;
use App\Pricing\PricingSnapshot;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('pricing:ensure')]
#[Description('Fetch pricing once at startup when no snapshot exists')]
class PricingEnsure extends Command
{
    public const TIMEOUT_SECONDS = 5;

    public function handle(PricingRefresher $refresher, OperationalLogger $logger): int
    {
        try {
            if (! PricingSnapshot::query()->exists()) {
                $refresher->refresh(self::TIMEOUT_SECONDS);
            }
        } catch (Throwable $e) {
            $logger->log('pricing.startup_fetch_failed', ['reason' => class_basename($e)]);
        }

        return self::SUCCESS;
    }
}

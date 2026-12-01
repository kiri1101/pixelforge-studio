<?php

namespace App\Pixelforge;

use App\Pricing\PricingSnapshot;
use Carbon\CarbonImmutable;
use RuntimeException;

final class PricingRefresher
{
    public function __construct(private readonly PixelforgeClient $client) {}

    public function refresh(?int $timeoutSeconds = null): void
    {
        $response = $this->client->pricing($timeoutSeconds);

        if ($response->kind !== ResponseKind::Found || $response->body === null) {
            throw new RuntimeException("Pricing refresh failed with status {$response->httpStatus}.");
        }

        PricingSnapshot::query()->create([
            'fetched_at' => CarbonImmutable::now('UTC'),
            'body' => $response->body,
        ]);
    }
}

<?php

namespace App\Pixelforge;

final readonly class ProviderResponse
{
    /**
     * @param  array<array-key, mixed>|null  $body
     */
    public function __construct(
        public ResponseKind $kind,
        public int $httpStatus,
        public ?array $body,
        public ?int $retryAfter,
        public ?int $rateLimitLimit,
        public ?int $rateLimitRemaining,
        public bool $replayed,
    ) {}
}

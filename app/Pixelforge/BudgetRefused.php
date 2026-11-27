<?php

namespace App\Pixelforge;

use RuntimeException;

final class BudgetRefused extends RuntimeException
{
    public function __construct(
        public readonly string $label,
        public readonly string $purpose,
        public readonly int $retryAfterSeconds,
    ) {
        parent::__construct("Request budget refused {$purpose} for label {$label}; available in {$retryAfterSeconds}s.");
    }
}

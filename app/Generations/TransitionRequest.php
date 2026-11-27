<?php

namespace App\Generations;

final readonly class TransitionRequest
{
    /**
     * @param  array<string, mixed>|null  $providerObject
     * @param  array<string, mixed>  $attributes
     */
    public function __construct(
        public Status $to,
        public Transition $via,
        public ?array $providerObject = null,
        public ?FailureCode $failureCode = null,
        public array $attributes = [],
        public string $actor = 'system',
    ) {}
}

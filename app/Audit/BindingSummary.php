<?php

namespace App\Audit;

final class BindingSummary
{
    /**
     * @param  array<array-key, mixed>  $bindings
     * @return list<array<string, mixed>>
     */
    public static function of(array $bindings): array
    {
        return array_values(array_map(
            fn (mixed $value): array => is_string($value)
                ? ['type' => 'string', 'length' => strlen($value), 'sha256' => hash('sha256', $value)]
                : ['type' => get_debug_type($value)],
            $bindings,
        ));
    }
}

<?php

namespace App\Pixelforge;

use JsonException;

final class NumberPreservingJson
{
    /**
     * @return array<array-key, mixed>|null
     */
    public static function decode(string $json): ?array
    {
        $quoted = preg_replace_callback(
            '/"(?:[^"\\\\]|\\\\.)*"(*SKIP)(*FAIL)|-?\d+(?:\.\d+(?:[eE][+-]?\d+)?|[eE][+-]?\d+)/',
            fn (array $m) => '"'.$m[0].'"',
            $json,
        );

        if ($quoted === null) {
            return null;
        }

        try {
            $value = json_decode($quoted, true, 512, JSON_BIGINT_AS_STRING | JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        return is_array($value) ? $value : null;
    }
}

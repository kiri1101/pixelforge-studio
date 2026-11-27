<?php

namespace Scripts;

use Closure;
use RuntimeException;

final class Scrubber
{
    private const ID = '/(gen|evt)_[A-Za-z0-9]+/u';

    private const URL_TAIL = '#(https?://[^\s?\#"\']*)[?\#][^\s"\']*#u';

    private const GUARD = '/(gen|evt)_[A-Za-z0-9]{8,}/';

    /** @var array<string, string> */
    private array $placeholders = [];

    /** @var array<string, int> */
    private array $counters = [];

    /**
     * @param  array<array-key, mixed>  $recording
     * @return array<array-key, mixed>
     */
    public static function scrub(array $recording): array
    {
        $scrubbed = (new self)->walk($recording);

        if (preg_match(self::GUARD, json_encode($scrubbed, JSON_THROW_ON_ERROR)) === 1) {
            throw new RuntimeException('Scrubbed recording still contains an id.');
        }

        return $scrubbed;
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    private function walk(array $values): array
    {
        foreach ($values as $key => $value) {
            if (is_array($value)) {
                $values[$key] = $this->walk($value);
            } elseif (is_string($value)) {
                $values[$key] = $this->string($value);
            }
        }

        return $values;
    }

    private function string(string $value): string
    {
        $value = $this->replace(self::URL_TAIL, fn (array $match): string => $match[1], $value);

        return $this->replace(
            self::ID,
            fn (array $match): string => $this->placeholders[$match[0]] ??= sprintf(
                '%s_FIXTURE_%d',
                $match[1],
                $this->counters[$match[1]] = ($this->counters[$match[1]] ?? 0) + 1,
            ),
            $value,
        );
    }

    private function replace(string $pattern, Closure $with, string $value): string
    {
        return preg_replace_callback($pattern, $with, $value)
            ?? throw new RuntimeException('Scrubber could not process a string value.');
    }
}

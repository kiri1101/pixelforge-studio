<?php

namespace App\Audit;

final class Redactor
{
    private const REPLACEMENT = '[redacted]';

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    public function redact(array $data): array
    {
        $out = [];

        foreach ($data as $key => $value) {
            if (is_string($key) && in_array(strtolower($key), self::removedKeys(), true)) {
                continue;
            }

            $out[$key] = $this->value($key, $value);
        }

        return $out;
    }

    private function value(int|string $key, mixed $value): mixed
    {
        if (is_array($value)) {
            return $this->redact($value);
        }

        if (! is_string($value)) {
            return $value;
        }

        $value = preg_replace('/whsec_[^\s"\'`,;&]+/', self::REPLACEMENT, $value);

        if (is_string($key) && strtolower($key) === 'image_url') {
            return $this->stripUrl($value);
        }

        return preg_replace_callback(
            '#https?://[^\s"\'`<>]+#i',
            fn (array $m) => $this->stripUrl($m[0]),
            $value,
        );
    }

    private function stripUrl(string $url): string
    {
        $parts = parse_url($url);

        if (! isset($parts['scheme'], $parts['host'])) {
            return self::REPLACEMENT;
        }

        return $parts['scheme'].'://'.$parts['host'].($parts['path'] ?? '');
    }

    /**
     * @return list<string>
     */
    private static function removedKeys(): array
    {
        return ['authorization', 'cookie', 'set-cookie', 'api_key', 'secret', 'token', 'password', 'invite', 'two_factor_secret', 'app_key', 'two_factor_recovery_codes', 'remember_token', 'password_confirmation', 'current_password', 'webhook_secret'];
    }
}

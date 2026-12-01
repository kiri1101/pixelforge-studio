<?php

declare(strict_types=1);

namespace Scripts;

use Closure;
use JsonException;
use RuntimeException;
use stdClass;

final class Scrubber
{
    public const FIXTURES = [
        'pricing', 'create_202', 'create_202_replayed', 'create_429_concurrency', 'create_429_rate',
        'create_503', 'create_400_policy', 'get_succeeded', 'get_failed', 'list_page', 'usage',
        'webhook_processing', 'webhook_succeeded', 'webhook_failed', 'webhook_ping',
    ];

    public const TEST_SECRET = 'whsec_test_fixture';

    private const ID = '/(gen|evt)_[A-Za-z0-9]+/u';

    private const URL_TAIL = '#(https?://[^\s?\#"\']*)[?\#][^\s"\']*#u';

    private const GUARD = '/(gen|evt)_[A-Za-z0-9]{8,}/';

    private const STRING_TOKEN = '/"[^"\\\\]*+(?:\\\\.[^"\\\\]*+)*+"/su';

    private const URL_GUARD = '#https?:\\\\?/\\\\?/[^\s"\']*[?\#]#';

    private const IDENTIFIER_GUARD = '/[a-z]{2,10}_[A-Za-z0-9]{12,}|(gen|evt)_[A-Za-z0-9]{8,}/';

    private const RESPONSE_HEADERS = '/^(content-type|retry-after|x-ratelimit-[a-z]+|idempotent-replayed)$/i';

    private const WEBHOOK_HEADERS = '/^(content-type|pixelforge-(event-id|event-type|delivery-attempt|signature))$/i';

    private const SIGNATURE_HEADER = 'pixelforge-signature';

    private const TIMESTAMP = '/(?:^|,)t=(\d+)(?:,|$)/';

    private const TOKEN_JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;

    private const FILE_JSON = self::TOKEN_JSON | JSON_PRESERVE_ZERO_FRACTION | JSON_PRETTY_PRINT;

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

    public static function sign(string $rawBody, int $timestamp): string
    {
        return sprintf('t=%d,v1=%s', $timestamp, hash_hmac('sha256', $timestamp.'.'.$rawBody, self::TEST_SECRET));
    }

    /**
     * @param  array<string, array{status?: int|null, headers?: array<string, string|list<string>>, raw_body?: string}>  $recordings
     * @param  array<string, mixed>  $environment
     * @param  array<string, int>  $counters
     * @param  list<string>|null  $only
     * @return array<string, array{status: int|null, headers: array<string, string>, body: mixed, raw_body: string}>
     */
    public static function fixtures(array $recordings, array $environment = [], array $counters = [], ?array $only = null): array
    {
        ksort($recordings);

        $scrubber = new self;
        $scrubber->counters = $counters;
        $fixtures = [];

        foreach ($recordings as $name => $recording) {
            $fixture = $scrubber->fixture($name, $recording);

            if (in_array($name, self::FIXTURES, true) && ($only === null || in_array($name, $only, true))) {
                $fixtures[$name] = $fixture;
            }
        }

        $secrets = self::secrets($environment);

        foreach ($fixtures as $name => $fixture) {
            self::guard($name, $fixture, $secrets);
        }

        return $fixtures;
    }

    /**
     * @param  list<string>  $arguments
     * @param  array<string, mixed>  $environment
     */
    public static function run(array $arguments, array $environment): int
    {
        if (count($arguments) !== 2 || ! is_dir($arguments[0])) {
            echo 'usage: php scripts/scrub.php <raw-dir> <fixture-dir>'.PHP_EOL;

            return 2;
        }

        [$rawDir, $outDir] = $arguments;

        if (realpath($rawDir) === realpath($outDir)) {
            echo 'refusing: the fixture directory is the raw directory'.PHP_EOL;

            return 2;
        }

        $recordings = [];

        foreach (glob($rawDir.'/*.json') ?: [] as $path) {
            try {
                $recordings[basename($path, '.json')] = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                echo 'refusing: '.basename($path).' is not valid JSON.'.PHP_EOL;

                return 1;
            }
        }

        try {
            $fixtures = self::fixtures($recordings, $environment, self::highest($outDir), self::named($environment['RECORD_ONLY'] ?? null));
        } catch (RuntimeException $e) {
            echo 'refusing: '.$e->getMessage().PHP_EOL;

            return 1;
        }

        if (! is_dir($outDir)) {
            mkdir($outDir, recursive: true);
        }

        foreach ($fixtures as $name => $fixture) {
            file_put_contents("$outDir/$name.json", json_encode($fixture, self::FILE_JSON)."\n");
            echo "wrote $name.json".PHP_EOL;
        }

        $named = self::named($environment['RECORD_ONLY'] ?? null);
        $expected = $named === null ? self::FIXTURES : array_intersect(self::FIXTURES, $named);

        if ($named !== null) {
            $skipped = array_diff(self::FIXTURES, $named);
            echo 'not in this run: '.($skipped === [] ? 'none' : implode(', ', $skipped)).'.'.PHP_EOL;
        }

        $missing = array_diff($expected, array_keys($fixtures));
        echo 'missing: '.($missing === [] ? 'none' : implode(', ', $missing)).'.'.PHP_EOL;

        $checked = array_keys(self::secrets($environment));
        echo 'environment values checked: '.($checked === [] ? 'none' : implode(', ', $checked)).'.'.PHP_EOL;

        return 0;
    }

    /**
     * @return array<string, int>
     */
    private static function highest(string $dir): array
    {
        $highest = [];

        foreach (glob($dir.'/*.json') ?: [] as $path) {
            preg_match_all('/(gen|evt)_FIXTURE_(\d+)/', (string) file_get_contents($path), $matches, PREG_SET_ORDER);

            foreach ($matches as [, $prefix, $number]) {
                $highest[$prefix] = max($highest[$prefix] ?? 0, (int) $number);
            }
        }

        return $highest;
    }

    /**
     * @return list<string>|null
     */
    private static function named(mixed $value): ?array
    {
        $names = is_string($value) ? array_values(array_filter(array_map('trim', explode(',', $value)), fn (string $name): bool => $name !== '')) : [];

        return $names === [] ? null : $names;
    }

    /**
     * @param  array{status?: int|null, headers?: array<string, string|list<string>>, raw_body?: string}  $recording
     * @return array{status: int|null, headers: array<string, string>, body: mixed, raw_body: string}
     */
    private function fixture(string $name, array $recording): array
    {
        $webhook = str_starts_with($name, 'webhook_');
        $allowed = $webhook ? self::WEBHOOK_HEADERS : self::RESPONSE_HEADERS;
        $headers = [];

        foreach ($recording['headers'] ?? [] as $header => $value) {
            if (preg_match($allowed, $header) === 1) {
                $headers[$header] = $this->string(is_array($value) ? implode(', ', $value) : $value);
            }
        }

        $rawBody = $this->text($recording['raw_body'] ?? '');

        if ($webhook) {
            $headers = self::resign($name, $headers, $rawBody);
        }

        return [
            'status' => $recording['status'] ?? null,
            'headers' => $headers,
            'body' => json_validate($rawBody) ? json_decode($rawBody) : $rawBody,
            'raw_body' => $rawBody,
        ];
    }

    private function text(string $raw): string
    {
        if (! json_validate($raw)) {
            return $this->string($raw);
        }

        return $this->replace(self::STRING_TOKEN, function (array $match): string {
            $value = json_decode($match[0], flags: JSON_THROW_ON_ERROR);
            $scrubbed = $this->string($value);

            return $scrubbed === $value ? $match[0] : json_encode($scrubbed, self::TOKEN_JSON);
        }, $raw);
    }

    /**
     * @param  array<string, string>  $headers
     * @return array<string, string>
     */
    private static function resign(string $name, array $headers, string $rawBody): array
    {
        $signed = false;

        foreach ($headers as $header => $value) {
            if (strtolower($header) === self::SIGNATURE_HEADER && preg_match(self::TIMESTAMP, $value, $match) === 1) {
                $headers[$header] = self::sign($rawBody, (int) $match[1]);
                $signed = true;
            }
        }

        if (! $signed) {
            throw new RuntimeException("$name has no Pixelforge-Signature timestamp.");
        }

        return $headers;
    }

    /**
     * @param  array<string, mixed>  $environment
     * @return array<string, string>
     */
    private static function secrets(array $environment): array
    {
        $value = fn (string $name): string => is_string($environment[$name] ?? null) ? $environment[$name] : '';
        $key = $value('PIXELFORGE_DEV_KEY');
        $tunnel = $value('RECORD_TUNNEL_URL');

        return array_filter([
            'PIXELFORGE_DEV_KEY' => $key,
            'the last 8 characters of PIXELFORGE_DEV_KEY' => substr($key, -8),
            'PIXELFORGE_DEV_SECRET' => $value('PIXELFORGE_DEV_SECRET'),
            'the RECORD_TUNNEL_URL host' => parse_url(str_contains($tunnel, '://') ? $tunnel : "https://$tunnel", PHP_URL_HOST) ?: '',
        ], fn (string $secret): bool => $secret !== '');
    }

    /**
     * @param  array<string, string>  $secrets
     */
    private static function guard(string $path, mixed $value, array $secrets): void
    {
        if ($value instanceof stdClass) {
            $value = get_object_vars($value);
        }

        if (is_array($value)) {
            foreach ($value as $key => $child) {
                self::guard("$path.$key", $child, $secrets);
            }
        } elseif (is_string($value)) {
            self::check($path, $value, $secrets);
        }
    }

    /**
     * @param  array<string, string>  $secrets
     */
    private static function check(string $path, string $value, array $secrets): void
    {
        foreach ($secrets as $label => $secret) {
            if (str_contains($value, $secret)) {
                throw new RuntimeException("Scrubbed fixtures still contain $label at $path.");
            }
        }

        if (preg_match(self::URL_GUARD, $value) === 1) {
            throw new RuntimeException("Scrubbed fixtures still contain a URL query or fragment at $path.");
        }

        if (preg_match(self::IDENTIFIER_GUARD, $value) === 1) {
            throw new RuntimeException("Scrubbed fixtures still contain an unrecognised identifier at $path.");
        }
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
            } elseif ($value instanceof stdClass) {
                $values[$key] = (object) $this->walk(get_object_vars($value));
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

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    exit(Scrubber::run(array_values(array_slice((array) ($_SERVER['argv'] ?? []), 1)), getenv()));
}

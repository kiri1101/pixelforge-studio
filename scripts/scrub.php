<?php

declare(strict_types=1);

namespace Scripts;

use Closure;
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

    private const DROPPED_HEADERS = ['authorization', 'cookie', 'set-cookie', 'content-length', 'content-encoding', 'transfer-encoding'];

    private const WEBHOOK_HEADERS = '/^(content-type|user-agent|pixelforge-.+)$/i';

    private const SIGNATURE_HEADER = 'pixelforge-signature';

    private const TIMESTAMP = '/(?:^|,)t=(\d+)(?:,|$)/';

    private const BODY_JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

    private const FILE_JSON = self::BODY_JSON | JSON_PRETTY_PRINT;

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
     * @return array<string, array<string, mixed>>
     */
    public static function fixtures(array $recordings): array
    {
        ksort($recordings);

        $prepared = [];

        foreach ($recordings as $name => $recording) {
            $prepared[$name] = self::prepare($name, $recording);
        }

        $fixtures = [];

        foreach (self::scrub($prepared) as $name => $fixture) {
            if (! in_array($name, self::FIXTURES, true)) {
                continue;
            }

            $fixtures[$name] = str_starts_with($name, 'webhook_') ? self::resign($name, $fixture) : $fixture;
        }

        return $fixtures;
    }

    /**
     * @param  list<string>  $arguments
     */
    public static function run(array $arguments): int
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
            $recordings[basename($path, '.json')] = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        }

        $fixtures = self::fixtures($recordings);

        if (! is_dir($outDir)) {
            mkdir($outDir, recursive: true);
        }

        foreach ($fixtures as $name => $fixture) {
            file_put_contents("$outDir/$name.json", json_encode($fixture, self::FILE_JSON)."\n");
            echo "wrote $name.json".PHP_EOL;
        }

        $missing = array_diff(self::FIXTURES, array_keys($fixtures));
        echo 'missing: '.($missing === [] ? 'none' : implode(', ', $missing)).'.'.PHP_EOL;

        return 0;
    }

    /**
     * @param  array{status?: int|null, headers?: array<string, string|list<string>>, raw_body?: string}  $recording
     * @return array<string, mixed>
     */
    private static function prepare(string $name, array $recording): array
    {
        $webhook = str_starts_with($name, 'webhook_');
        $headers = [];

        foreach ($recording['headers'] ?? [] as $header => $value) {
            $keep = $webhook
                ? preg_match(self::WEBHOOK_HEADERS, $header) === 1
                : ! in_array(strtolower($header), self::DROPPED_HEADERS, true);

            if ($keep) {
                $headers[$header] = is_array($value) ? implode(', ', $value) : $value;
            }
        }

        $raw = $recording['raw_body'] ?? '';
        $body = json_decode($raw);

        return [
            'status' => $recording['status'] ?? null,
            'headers' => $headers,
            'body' => json_last_error() === JSON_ERROR_NONE ? $body : $raw,
        ];
    }

    /**
     * @param  array<string, mixed>  $fixture
     * @return array<string, mixed>
     */
    private static function resign(string $name, array $fixture): array
    {
        $headers = $fixture['headers'];
        $rawBody = json_encode($fixture['body'], self::BODY_JSON);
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

        return [...$fixture, 'headers' => $headers, 'raw_body' => $rawBody];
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
    exit(Scrubber::run(array_values(array_slice((array) ($_SERVER['argv'] ?? []), 1))));
}

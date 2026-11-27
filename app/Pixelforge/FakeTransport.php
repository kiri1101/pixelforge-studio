<?php

namespace App\Pixelforge;

use RuntimeException;

final class FakeTransport
{
    /** @var list<string> */
    private array $script = [];

    public function script(string ...$fixtures): void
    {
        $this->script = array_values($fixtures);
    }

    /**
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    public function send(string $method, string $path): array
    {
        $name = array_shift($this->script) ?? self::defaultFixture($method, $path);
        $file = base_path("tests/Fixtures/pixelforge/{$name}.json");

        if (! is_file($file)) {
            throw new RuntimeException("Pixelforge fixture [{$name}] does not exist.");
        }

        $fixture = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        $headers = [];
        foreach ($fixture['headers'] as $header => $value) {
            $headers[(string) $header] = is_array($value) ? (string) $value[0] : (string) $value;
        }

        return ['status' => (int) $fixture['status'], 'headers' => $headers, 'body' => (string) $fixture['raw_body']];
    }

    private static function defaultFixture(string $method, string $path): string
    {
        return match (true) {
            $method === 'POST' => 'create_202',
            $path === '/v1/pricing' => 'pricing_200',
            $path === '/v1/usage' => 'usage_200',
            $path === '/v1/generations' => 'list_200',
            default => 'get_200',
        };
    }
}

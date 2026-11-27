<?php

namespace Tests\Support;

final class RawRecording
{
    /**
     * @param  array<string, string>  $extraHeaders
     * @return array<string, mixed>
     */
    public static function webhook(string $rawBody, array $extraHeaders = []): array
    {
        return [
            'source' => 'webhook',
            'status' => 200,
            'method' => 'POST',
            'path' => '/webhooks/pixelforge/dev',
            'headers' => [
                'Host' => 'owner-tunnel.example.test',
                'Content-Type' => 'application/json',
                'Content-Length' => '999',
                'User-Agent' => 'Pixelforge-Webhooks/1.0',
                'Cf-Connecting-Ip' => '203.0.113.9',
                'X-Forwarded-For' => '203.0.113.9',
                'Pixelforge-Event-Id' => 'evt_realEvent0001',
                'Pixelforge-Event-Type' => 'generation.succeeded',
                'Pixelforge-Delivery-Attempt' => '1',
                'Pixelforge-Signature' => 't=1764201600,v1=deadbeef',
                ...$extraHeaders,
            ],
            'raw_body' => $rawBody,
            'received_at' => 1764201601.25,
        ];
    }

    /**
     * @param  array<string, list<string>>  $headers
     * @return array<string, mixed>
     */
    public static function response(int $status, string $rawBody, array $headers = []): array
    {
        return [
            'source' => 'api',
            'call' => '[succeed] create',
            'request' => [
                'method' => 'POST',
                'path' => '/v1/generations',
                'headers' => ['Authorization' => 'Bearer pf_fake_live_key_0000'],
                'idempotency_key' => 'b3f0c0de-0000-4000-8000-000000000000',
                'json' => ['prompt' => '[succeed] A plain red cube'],
            ],
            'status' => $status,
            'headers' => $headers,
            'raw_body' => $rawBody,
        ];
    }

    /**
     * @return array{string, string}
     */
    public static function dirs(): array
    {
        $root = sys_get_temp_dir().'/scrub-'.bin2hex(random_bytes(6));
        mkdir($root.'/raw/webhooks', 0777, true);

        return [$root.'/raw', $root.'/out'];
    }
}

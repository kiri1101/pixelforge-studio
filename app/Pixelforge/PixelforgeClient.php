<?php

namespace App\Pixelforge;

use App\Audit\AuditLog;
use App\Generations\Generation;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class PixelforgeClient
{
    private const TIMEOUT_SECONDS = 10;

    private const RECORDED_HEADERS = ['retry-after', 'x-ratelimit-limit', 'x-ratelimit-remaining', 'idempotent-replayed'];

    public function __construct(
        private readonly RequestBudget $budget,
        private readonly FakeTransport $fake,
    ) {}

    public function create(Generation $generation): ProviderResponse
    {
        $payload = [
            'prompt' => $generation->prompt,
            'size' => $generation->size,
            'quality' => $generation->quality,
            ...($generation->reference_images === [] ? [] : ['reference_images' => $generation->reference_images]),
            'metadata' => ['local_id' => $generation->id],
        ];

        return $this->authenticated($generation->api_key_label, 'submit', 'POST', '/v1/generations', [], $payload, $generation->id);
    }

    public function get(string $label, string $pixelforgeId, string $purpose = 'reconcile'): ProviderResponse
    {
        return $this->authenticated($label, $purpose, 'GET', "/v1/generations/{$pixelforgeId}", [], null, null);
    }

    public function list(string $label, int $limit = 100, ?string $cursor = null, string $purpose = 'reconcile'): ProviderResponse
    {
        $query = ['limit' => $limit, ...($cursor === null ? [] : ['cursor' => $cursor])];

        return $this->authenticated($label, $purpose, 'GET', '/v1/generations', $query, null, null);
    }

    public function usage(string $label, string $start, string $end): ProviderResponse
    {
        return $this->authenticated($label, 'usage', 'GET', '/v1/usage', ['start' => $start, 'end' => $end], null, null);
    }

    public function pricing(?int $timeoutSeconds = null): ProviderResponse
    {
        return $this->send('GET', '/v1/pricing', [], null, null, null, $timeoutSeconds);
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>|null  $payload
     */
    private function authenticated(string $label, string $purpose, string $method, string $path, array $query, ?array $payload, ?string $generationId): ProviderResponse
    {
        $key = config("pixelforge.labels.{$label}.key");

        if (! is_string($key) || $key === '') {
            throw new RuntimeException("No Pixelforge API key configured for label [{$label}].");
        }

        if (! $this->budget->acquire($label, $purpose)) {
            throw new BudgetRefused($label, $purpose, $this->budget->secondsUntilAvailable($label, $purpose));
        }

        DB::transaction(fn () => AuditLog::evidence('provider.request', [
            'label' => $label,
            'purpose' => $purpose,
            'method' => $method,
            'path' => $path,
            'query' => $query,
            'body' => $payload,
        ], $generationId));

        $response = $this->send($method, $path, $query, $payload, $key, $generationId);
        $this->budget->record($label, $response);

        DB::transaction(fn () => AuditLog::evidence('provider.response', [
            'label' => $label,
            'status' => $response->httpStatus,
            'kind' => $response->kind->value,
            'headers' => array_filter([
                'retry_after' => $response->retryAfter,
                'ratelimit_limit' => $response->rateLimitLimit,
                'ratelimit_remaining' => $response->rateLimitRemaining,
                'replayed' => $response->replayed,
            ], fn ($value) => $value !== null),
            'body' => $response->body,
        ], $generationId));

        return $response;
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>|null  $payload
     */
    private function send(string $method, string $path, array $query, ?array $payload, ?string $key, ?string $idempotencyKey, ?int $timeoutSeconds = null): ProviderResponse
    {
        if (config('pixelforge.fake')) {
            $raw = $this->fake->send($method, $path);

            return $this->interpret($method, $raw['status'], array_change_key_case($raw['headers']), $raw['body']);
        }

        $request = Http::timeout($timeoutSeconds ?? self::TIMEOUT_SECONDS)->acceptJson()->withoutRedirecting();

        if ($key !== null) {
            $request = $request->withToken($key);
        }

        if ($idempotencyKey !== null) {
            $request = $request->withHeaders(['Idempotency-Key' => $idempotencyKey]);
        }

        $url = rtrim(config()->string('pixelforge.base_url'), '/').$path;

        try {
            $reply = $method === 'POST' ? $request->post($url, $payload) : $request->get($url, $query);
        } catch (ConnectionException) {
            return new ProviderResponse(ResponseKind::Uncertain, 0, null, null, null, null, false);
        }

        $headers = [];
        foreach (self::RECORDED_HEADERS as $name) {
            if ($reply->hasHeader($name)) {
                $headers[$name] = $reply->header($name);
            }
        }

        return $this->interpret($method, $reply->status(), $headers, $reply->body());
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function interpret(string $method, int $status, array $headers, string $rawBody): ProviderResponse
    {
        $body = NumberPreservingJson::decode($rawBody);
        $error = $body['error'] ?? null;
        $code = is_array($error) ? ($error['code'] ?? null) : null;

        return new ProviderResponse(
            self::classify($method, $status, $code),
            $status,
            $body,
            self::integer($headers['retry-after'] ?? null),
            self::integer($headers['x-ratelimit-limit'] ?? null),
            self::integer($headers['x-ratelimit-remaining'] ?? null),
            array_key_exists('idempotent-replayed', $headers) && strtolower($headers['idempotent-replayed']) === 'true',
        );
    }

    private static function classify(string $method, int $status, mixed $code): ResponseKind
    {
        return match (true) {
            $method === 'POST' && $status === 202 => ResponseKind::Accepted,
            $method === 'GET' && $status === 200 => ResponseKind::Found,
            $method === 'GET' && $status === 404 => ResponseKind::NotFound,
            $status === 401 => ResponseKind::Unauthorized,
            $status === 400 => ResponseKind::PolicyRefusal,
            $status === 429 && $code === 'daily_limit_exceeded' => ResponseKind::DailyLimit,
            $status === 429, $status === 503 => ResponseKind::TemporaryRefusal,
            $status === 409, $status === 422 => ResponseKind::SuspectedBug,
            default => ResponseKind::Uncertain,
        };
    }

    private static function integer(?string $value): ?int
    {
        $parsed = $value === null ? false : filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);

        return $parsed === false ? null : $parsed;
    }
}

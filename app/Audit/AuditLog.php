<?php

namespace App\Audit;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

final class AuditLog
{
    public const CHAIN_LOCK = 5_200_000_001;

    public const GENESIS_HASH = '0000000000000000000000000000000000000000000000000000000000000000';

    public const TIME_FORMAT = 'Y-m-d\TH:i:s.uP';

    /**
     * @param  array<array-key, mixed>  $payload
     */
    public static function evidence(string $type, array $payload, ?string $generationId = null): void
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Audit evidence must be written inside the caller\'s transaction.');
        }

        if ($generationId !== null) {
            $generationId = strtolower($generationId);
            if (! Str::isUuid($generationId)) {
                throw new InvalidArgumentException('Invalid generation id.');
            }
        }

        DB::select('select pg_advisory_xact_lock(?)', [self::CHAIN_LOCK]);

        $previous = DB::table('audit_events')->orderByDesc('id')->value('hash') ?? self::GENESIS_HASH;
        $payload = (new Redactor)->redact($payload);
        $occurredAt = CarbonImmutable::now('UTC')->format(self::TIME_FORMAT);
        $requestId = Context::get('request_id');

        DB::table('audit_events')->insert([
            'occurred_at' => $occurredAt,
            'type' => $type,
            'request_id' => $requestId,
            'generation_id' => $generationId,
            'payload' => CanonicalJson::encode($payload),
            'prev_hash' => $previous,
            'hash' => self::hash($previous, $occurredAt, $type, $requestId, $generationId, $payload),
        ]);
    }

    /**
     * @param  array<array-key, mixed>  $payload
     */
    public static function hash(string $previous, string $occurredAt, string $type, ?string $requestId, ?string $generationId, array $payload): string
    {
        return hash('sha256', $previous.CanonicalJson::encode([
            'occurred_at' => $occurredAt,
            'type' => $type,
            'request_id' => $requestId,
            'generation_id' => $generationId,
            'payload' => $payload,
        ]));
    }
}

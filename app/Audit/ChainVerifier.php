<?php

namespace App\Audit;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class ChainVerifier
{
    public function firstBrokenId(): ?int
    {
        $expectedPrevious = AuditLog::GENESIS_HASH;

        foreach (DB::table('audit_events')->orderBy('id')->cursor() as $row) {
            $recomputed = AuditLog::hash(
                $row->prev_hash,
                CarbonImmutable::parse($row->occurred_at)->utc()->format(AuditLog::TIME_FORMAT),
                $row->type,
                $row->request_id,
                $row->generation_id,
                json_decode($row->payload, true),
            );

            if ($row->prev_hash !== $expectedPrevious || $row->hash !== $recomputed) {
                return $row->id;
            }

            $expectedPrevious = $row->hash;
        }

        return null;
    }
}

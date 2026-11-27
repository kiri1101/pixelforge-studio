<?php

namespace App\Audit;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\Context;

final class OperationalLogger
{
    public function __construct(private readonly Redactor $redactor, private readonly Closure $writer) {}

    /**
     * @param  array<array-key, mixed>  $fields
     */
    public function log(string $type, array $fields): void
    {
        $line = $this->redactor->redact($fields);
        $line['ts'] = CarbonImmutable::now('UTC')->format(AuditLog::TIME_FORMAT);
        $line['type'] = $type;
        $line['request_id'] = Context::get('request_id');

        ($this->writer)(json_encode($line, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }
}

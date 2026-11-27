<?php

namespace App\Pixelforge;

use Carbon\CarbonImmutable;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Support\Facades\Redis;
use InvalidArgumentException;

final class RequestBudget
{
    private const PURPOSES = ['submit' => 5, 'image' => 10, 'reconcile' => 0, 'usage' => 0, 'probe' => 0];

    private const STATE = <<<'LUA'
local log = KEYS[1]
local st = KEYS[2]
local now = tonumber(ARGV[1])
local threshold = tonumber(ARGV[2])
redis.call('ZREMRANGEBYSCORE', log, '-inf', now - 60000)
local cap = tonumber(redis.call('HGET', st, 'limit')) or 10
local count = redis.call('ZCARD', log)
local remaining = cap - count
local wait = 0
if remaining <= threshold then
  local index = count - cap + threshold
  local oldest = redis.call('ZRANGE', log, index, index, 'WITHSCORES')
  wait = 60000
  if oldest[2] then
    wait = tonumber(oldest[2]) + 60000 - now
  end
end
local header = tonumber(redis.call('HGET', st, 'remaining'))
local headerAt = tonumber(redis.call('HGET', st, 'remaining_at'))
if header and headerAt and now - headerAt < 60000 then
  local adjusted = header - tonumber(redis.call('HGET', st, 'since') or '0')
  if adjusted < remaining then
    remaining = adjusted
  end
  if adjusted <= threshold then
    wait = math.max(wait, headerAt + 60000 - now)
  end
end
local blocked = tonumber(redis.call('HGET', st, 'blocked_until'))
if blocked and blocked > now then
  remaining = 0
  wait = math.max(wait, blocked - now)
end
LUA;

    private const ACQUIRE = self::STATE.<<<'LUA'

if remaining > threshold then
  local seq = redis.call('HINCRBY', st, 'seq', 1)
  redis.call('ZADD', log, now, seq)
  redis.call('HINCRBY', st, 'since', 1)
  redis.call('PEXPIRE', log, 120000)
  return 1
end
return 0
LUA;

    private const AVAILABILITY = self::STATE.<<<'LUA'

if remaining > threshold then
  return 0
end
return wait
LUA;

    public function acquire(string $label, string $purpose): bool
    {
        return $this->connection()->command('eval', [self::ACQUIRE, [$this->key($label, 'log'), $this->key($label, 'state'), $this->nowMs(), $this->threshold($purpose)], 2]) === 1;
    }

    public function record(string $label, ProviderResponse $response): void
    {
        $now = $this->nowMs();
        $fields = [];

        if ($response->rateLimitLimit !== null) {
            $fields['limit'] = $response->rateLimitLimit;
        }

        if ($response->rateLimitRemaining !== null) {
            $fields['remaining'] = $response->rateLimitRemaining;
            $fields['remaining_at'] = $now;
            $fields['since'] = 0;
        }

        if ($response->retryAfter !== null && in_array($response->httpStatus, [429, 503], true)) {
            $fields['blocked_until'] = $now + $response->retryAfter * 1000;
        }

        if ($fields !== []) {
            $this->connection()->hmset($this->key($label, 'state'), $fields);
        }
    }

    public function secondsUntilAvailable(string $label, ?string $purpose = null): int
    {
        $threshold = $purpose === null ? 0 : $this->threshold($purpose);

        $waitMs = (int) $this->connection()->command('eval', [self::AVAILABILITY, [$this->key($label, 'log'), $this->key($label, 'state'), $this->nowMs(), $threshold], 2]);

        return intdiv($waitMs + 999, 1000);
    }

    private function threshold(string $purpose): int
    {
        return self::PURPOSES[$purpose] ?? throw new InvalidArgumentException("Unknown budget purpose [{$purpose}].");
    }

    private function connection(): Connection
    {
        return Redis::connection('pixelforge');
    }

    private function key(string $label, string $part): string
    {
        return "pixelforge:budget:{$label}:{$part}";
    }

    private function nowMs(): int
    {
        return CarbonImmutable::now()->getTimestampMs();
    }
}

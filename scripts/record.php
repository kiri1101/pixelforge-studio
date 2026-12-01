<?php

declare(strict_types=1);

namespace Scripts;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

require __DIR__.'/../vendor/autoload.php';
require_once __DIR__.'/scrub.php';

final class Recorder
{
    private const CAPTURE_PORT = 8081;

    private const CAPTURE_PATH = '/webhooks/pixelforge/dev';

    private const MIN_GAP_SECONDS = 1.5;

    private const MAX_RETRIES = 5;

    private const MAX_GENERATIONS = 20;

    private const POLL_SECONDS = 6;

    private const FINAL_DEADLINE_SECONDS = 180;

    private const CONCURRENCY_CREATES = 4;

    private const RATE_BURST_REQUESTS = 70;

    private const WEBHOOK_WAIT_SECONDS = 120;

    private const PING_GRACE_SECONDS = 20;

    private const SYNTHETIC = ['create_401', 'create_409', 'create_422', 'create_429_daily'];

    private int $generations = 0;

    private int $requests = 0;

    private float $lastRequestAt = 0.0;

    /** @var array<string, string> */
    private array $results = [];

    /** @var resource|null */
    private $capture = null;

    private string $rawDir;

    private string $captureDir;

    /** @var list<string>|null */
    private ?array $only = null;

    public function __construct(string $root)
    {
        $this->rawDir = $root.'/storage/recordings/raw';
        $this->captureDir = $this->rawDir.'/webhooks';
    }

    public function run(): int
    {
        $unknown = $this->selectFixtures((string) getenv('RECORD_ONLY'));

        if ($unknown !== []) {
            $this->line('Unknown RECORD_ONLY fixture(s): '.implode(', ', $unknown).'.');
            $this->line('Valid fixtures: '.implode(', ', Scrubber::FIXTURES).'.');

            return 2;
        }

        try {
            $this->preflight();
            $this->prepareDirectories();
            $this->startCapture();
            $this->probeTunnel();
            $this->record();
        } catch (Throwable $e) {
            $this->line('STOPPED: '.$e->getMessage());
            $this->summary();

            return 1;
        } finally {
            $this->stopCapture();
        }

        return $this->summary();
    }

    /**
     * @return list<string>
     */
    private function selectFixtures(string $value): array
    {
        $names = array_values(array_filter(array_map('trim', explode(',', $value)), fn (string $name): bool => $name !== ''));
        $this->only = $names === [] ? null : $names;

        return array_values(array_diff($names, Scrubber::FIXTURES));
    }

    private function wants(string ...$fixtures): bool
    {
        return $this->only === null || array_intersect($fixtures, $this->only) !== [];
    }

    private function record(): void
    {
        if ($this->wants('pricing')) {
            $this->pricing();
        }

        $succeedId = null;
        $failId = null;
        $duplicateId = null;
        $blockedId = null;
        $overloadedId = null;

        if ($this->wants('create_202', 'create_202_replayed', 'get_succeeded', 'webhook_processing', 'webhook_succeeded')) {
            $succeedBody = $this->generationBody('[succeed] A plain red cube on a white table');
            $succeedKey = (string) Str::uuid();
            $succeed = $this->create('[succeed] create', $succeedBody, $succeedKey);
            $this->expect('create_202', '[succeed] create', $succeed, fn (array $r): bool => $r['status'] === 202);
            $succeedId = $this->generationId($succeed);

            if ($this->wants('create_202_replayed')) {
                $replay = $this->create('[succeed] replay (same key, same body)', $succeedBody, $succeedKey);
                $this->expect('create_202_replayed', 'replay', $replay, fn (array $r): bool => $r['status'] === 202);
                $this->line(sprintf(
                    '  replay: Idempotent-Replayed header = %s; same generation as the original: %s',
                    $this->header($replay, 'Idempotent-Replayed') ?? '(absent)',
                    $succeedId !== null && $this->generationId($replay) === $succeedId ? 'yes' : 'no',
                ));
            }
        }

        if ($this->wants('get_failed', 'webhook_failed')) {
            $fail = $this->create('[fail] create', $this->generationBody('[fail] A plain blue sphere'), (string) Str::uuid());
            $this->save('call_fail_create', $fail);
            $failId = $this->generationId($fail);
            $this->line('  [fail] create: '.$this->describe($fail));
        }

        if ($this->only === null) {
            $duplicate = $this->create('[duplicate] create', $this->generationBody('[duplicate] A plain green cone'), (string) Str::uuid());
            $this->save('call_duplicate_create', $duplicate);
            $duplicateId = $this->generationId($duplicate);
            $this->line('  [duplicate] create: '.$this->describe($duplicate));
        }

        if ($this->wants('create_400_policy')) {
            $blocked = $this->create('[blocked] create', $this->generationBody('[blocked] A plain yellow cylinder'), (string) Str::uuid());
            $this->expect('create_400_policy', '[blocked] create', $blocked, fn (array $r): bool => $r['status'] === 400);
            $blockedId = $this->generationId($blocked);
        }

        if ($this->wants('create_503')) {
            $overloaded = $this->create('[overloaded] create', $this->generationBody('[overloaded] A plain white torus'), (string) Str::uuid(), retry503: false);
            $this->expect('create_503', '[overloaded] create', $overloaded, fn (array $r): bool => $r['status'] === 503);
            $overloadedId = $this->generationId($overloaded);
        }

        $tracked = array_filter([
            'succeed' => $succeedId,
            'fail' => $failId,
            'duplicate' => $duplicateId,
            'blocked' => $blockedId,
            'overloaded' => $overloadedId,
        ]);
        $finals = $this->waitForFinal($tracked);

        if ($this->wants('get_succeeded')) {
            $this->expectFinal('get_succeeded', 'succeed', 'succeeded', $finals);
        }

        if ($this->wants('get_failed')) {
            $this->expectFinal('get_failed', 'fail', 'failed', $finals);
        }

        foreach ($finals as $label => $final) {
            $this->save("call_get_$label", $final);
        }

        if ($this->wants('create_429_concurrency')) {
            $this->concurrency();
        }

        if ($this->wants('list_page')) {
            $list = $this->call('list page', 'GET', '/v1/generations', query: ['limit' => 5]);
            $this->expect('list_page', 'GET /v1/generations?limit=5', $list, fn (array $r): bool => $r['status'] === 200);
        }

        if ($this->wants('usage')) {
            $usageQuery = $this->usageQuery();
            $usage = $this->call('usage', 'GET', '/v1/usage', query: $usageQuery);
            $this->expect('usage', 'GET /v1/usage'.($usageQuery === [] ? '' : '?'.http_build_query($usageQuery)), $usage, fn (array $r): bool => $r['status'] === 200);
        }

        if ($this->wants('create_429_rate')) {
            $this->rateBurst();
        }

        if ($this->wants('webhook_processing', 'webhook_succeeded', 'webhook_failed', 'webhook_ping')) {
            $this->webhooks($succeedId, $failId);
        }
    }

    private function preflight(): void
    {
        if (config('pixelforge.fake')) {
            throw new RuntimeException('PIXELFORGE_FAKE is true. Set PIXELFORGE_FAKE=false.');
        }

        if (empty(config('pixelforge.labels.dev.key'))) {
            throw new RuntimeException('PIXELFORGE_DEV_KEY is empty.');
        }

        $socket = @fsockopen('127.0.0.1', self::CAPTURE_PORT, $errno, $error, 1.0);

        if ($socket !== false) {
            fclose($socket);

            throw new RuntimeException('Port '.self::CAPTURE_PORT.' is already in use in this container.');
        }
    }

    private function prepareDirectories(): void
    {
        if (is_dir($this->rawDir) && count((array) scandir($this->rawDir)) > 2) {
            $previous = dirname($this->rawDir).'/previous-'.gmdate('Ymd\THis\Z');
            rename($this->rawDir, $previous);
            $this->line('Moved the previous raw recordings to storage/recordings/'.basename($previous));
        }

        if (! is_dir($this->captureDir) && ! mkdir($this->captureDir, recursive: true)) {
            throw new RuntimeException('Cannot create '.$this->captureDir);
        }
    }

    private function startCapture(): void
    {
        $docroot = sys_get_temp_dir().'/record-capture-docroot';

        if (! is_dir($docroot)) {
            mkdir($docroot);
        }

        $log = $this->rawDir.'/capture.log';
        $process = proc_open(
            [PHP_BINARY, '-S', '0.0.0.0:'.self::CAPTURE_PORT, '-t', $docroot, __DIR__.'/capture.php'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
            $pipes,
            null,
            [...getenv(), 'RECORD_CAPTURE_DIR' => $this->captureDir],
        );

        if ($process === false) {
            throw new RuntimeException('Cannot start the capture listener.');
        }

        $this->capture = $process;

        for ($i = 0; $i < 50; $i++) {
            $socket = @fsockopen('127.0.0.1', self::CAPTURE_PORT, $errno, $error, 0.2);

            if ($socket !== false) {
                fclose($socket);
                $this->line('Capture listener on 0.0.0.0:'.self::CAPTURE_PORT.' (POST '.self::CAPTURE_PATH.' only).');
                $this->probe('http://127.0.0.1:'.self::CAPTURE_PORT, 'local');

                return;
            }

            usleep(100_000);
        }

        throw new RuntimeException('The capture listener did not start; see storage/recordings/raw/capture.log.');
    }

    private function stopCapture(): void
    {
        if ($this->capture !== null) {
            proc_terminate($this->capture);
            proc_close($this->capture);
            $this->capture = null;
        }
    }

    private function probeTunnel(): void
    {
        $url = rtrim((string) getenv('RECORD_TUNNEL_URL'), '/');

        if ($url === '') {
            $this->line('RECORD_TUNNEL_URL is not set: the tunnel is not checked end to end. Waiting 10 s for cloudflared to connect.');
            sleep(10);

            return;
        }

        $this->probe($url, 'tunnel');
    }

    private function probe(string $base, string $what): void
    {
        $token = 'probe-'.bin2hex(random_bytes(8));
        $deadline = microtime(true) + 20;

        do {
            try {
                Http::timeout(10)->connectTimeout(5)->withBody(json_encode(['probe' => $token], JSON_THROW_ON_ERROR), 'application/json')
                    ->post($base.self::CAPTURE_PATH);
            } catch (Throwable) {
                sleep(2);

                continue;
            }

            foreach ($this->deliveries() as $path => $delivery) {
                if (str_contains($delivery['raw_body'], $token)) {
                    unlink($path);
                    $this->line("Capture probe ($what) arrived.");

                    return;
                }
            }

            sleep(2);
        } while (microtime(true) < $deadline);

        throw new RuntimeException("The $what probe never reached the capture listener (check the Cloudflare ingress target http://app:8081 and that no other container answers to the alias app).");
    }

    private function pricing(): void
    {
        $pricing = $this->call('pricing', 'GET', '/v1/pricing', authenticated: false);
        $this->expect('pricing', 'GET /v1/pricing (no key)', $pricing, fn (array $r): bool => $r['status'] === 200);

        $paths = [];
        $this->find765($this->decoded($pricing), '', $paths);
        $this->line($paths === []
            ? 'OQ-B2: the pricing body contains no value 765 (top-level keys: '.implode(', ', array_keys((array) $this->decoded($pricing))).').'
            : 'OQ-B2: the pricing body contains 765 at: '.implode(', ', $paths).'.');
    }

    /**
     * @param  list<string>  $paths
     */
    private function find765(mixed $value, string $path, array &$paths): void
    {
        if (is_array($value)) {
            foreach ($value as $key => $child) {
                $this->find765($child, $path === '' ? (string) $key : "$path.$key", $paths);
            }
        } elseif ($value === 765 || $value === '765' || $value === 765.0) {
            $paths[] = $path;
        }
    }

    private function concurrency(): void
    {
        for ($i = 1; $i <= self::CONCURRENCY_CREATES; $i++) {
            $label = "[slow] concurrency create $i";
            $created = $this->create($label, $this->generationBody("[slow] A plain grey pyramid $i"), (string) Str::uuid(), retry429: false);
            $this->line("  $label: ".$this->describe($created));

            if ($created['status'] === 429) {
                $this->expect('create_429_concurrency', $label, $created, fn (array $r): bool => $this->errorCode($r) === 'concurrency_limit_exceeded');

                return;
            }

            if ($created['status'] !== 202) {
                $this->save("call_concurrency_$i", $created);
            }
        }

        $this->results['create_429_concurrency'] = 'NOT produced: '.self::CONCURRENCY_CREATES.' slow creates were all accepted or rejected without a 429.';
    }

    private function rateBurst(): void
    {
        $count = self::RATE_BURST_REQUESTS;
        $baseUrl = (string) config('pixelforge.base_url');
        $results = Http::pool(function (Pool $pool) use ($count, $baseUrl): array {
            $requests = [];

            for ($i = 0; $i < $count; $i++) {
                $requests[] = $this->configure($pool->as((string) $i)->baseUrl($baseUrl), true)->get('/v1/generations', ['limit' => 1]);
            }

            return $requests;
        });
        $this->requests += $count;
        $this->lastRequestAt = microtime(true);

        $limited = 0;
        $failed = 0;
        $overloaded = [];
        $first = null;

        for ($i = 0; $i < $count; $i++) {
            $result = $results[$i] ?? null;

            if (! $result instanceof Response) {
                $failed++;

                continue;
            }

            if ($result->status() === 503) {
                $overloaded[$i] = $result;

                continue;
            }

            if ($result->status() !== 429) {
                continue;
            }

            $limited++;
            $recording = $this->recording("rate burst request $i", 'GET', '/v1/generations', ['limit' => 1], null, null, $result, 1);

            if ($first === null && $this->errorCode($recording) === 'rate_limit_exceeded') {
                $first = [$i, $recording];
            }
        }

        $this->line("  rate burst: sent $count concurrent requests, $limited returned 429, ".count($overloaded)." returned 503, $failed failed without a response.");

        foreach ($first === null ? $overloaded : [] as $i => $result) {
            $first = $this->retryBurstRequest($i, $result);

            if ($first !== null) {
                break;
            }
        }

        if ($first === null) {
            $this->results['create_429_rate'] = "NOT produced: no rate_limit_exceeded 429 among $count concurrent list requests.";

            return;
        }

        [$index, $response] = $first;
        $this->expect('create_429_rate', "rate burst request $index", $response, fn (array $r): bool => $this->errorCode($r) === 'rate_limit_exceeded');
        $wait = $this->retryAfter($response, 0);
        $this->line("  waiting $wait s (Retry-After).");
        sleep($wait);
    }

    /**
     * @return array{int, array<string, mixed>}|null
     */
    private function retryBurstRequest(int $index, Response $result): ?array
    {
        $recording = $this->recording("rate burst request $index", 'GET', '/v1/generations', ['limit' => 1], null, null, $result, 1);

        for ($attempt = 0; $attempt < self::MAX_RETRIES && $recording['status'] === 503; $attempt++) {
            $wait = $this->retryAfter($recording, $attempt);
            $this->line("  rate burst request $index: HTTP 503 (".$this->errorCode($recording)."), retrying in $wait s.");
            sleep($wait);

            $this->requests++;

            try {
                $response = $this->client(true, null)->get('/v1/generations', ['limit' => 1]);
            } catch (Throwable) {
                return null;
            }

            $recording = $this->recording("rate burst request $index", 'GET', '/v1/generations', ['limit' => 1], null, null, $response, $attempt + 2);
        }

        return $recording['status'] === 429 && $this->errorCode($recording) === 'rate_limit_exceeded' ? [$index, $recording] : null;
    }

    private function webhooks(?string $succeedId, ?string $failId): void
    {
        $this->line('Waiting up to '.self::WEBHOOK_WAIT_SECONDS.' s for webhook deliveries. If the Pixelforge dashboard can send a test (ping) delivery to this webhook, send one now.');
        $deadline = time() + self::WEBHOOK_WAIT_SECONDS;
        $requiredAt = null;
        $core = array_values(array_filter(['webhook_processing', 'webhook_succeeded', 'webhook_failed'], fn (string $fixture): bool => $this->wants($fixture)));
        $pingWanted = $this->wants('webhook_ping');

        do {
            $chosen = $this->chooseWebhooks($succeedId, $failId);
            $required = array_all($core, fn (string $fixture): bool => isset($chosen[$fixture]));
            $requiredAt ??= $required ? time() : null;
            $pingDone = ! $pingWanted || isset($chosen['webhook_ping']) || ($core !== [] && $required && time() >= $requiredAt + self::PING_GRACE_SECONDS);

            if ($required && $pingDone) {
                break;
            }

            sleep(2);
        } while (time() < $deadline);

        $chosen = $this->chooseWebhooks($succeedId, $failId);
        $secret = (string) config('pixelforge.labels.dev.secret');
        $counts = array_count_values(array_map(fn (array $d): string => $this->eventType($d), $this->deliveries()));
        ksort($counts);
        $this->line('  captured deliveries by type: '.($counts === [] ? 'none' : http_build_query($counts, arg_separator: ', ')));

        foreach (['webhook_processing' => 'generation.processing', 'webhook_succeeded' => 'generation.succeeded', 'webhook_failed' => 'generation.failed', 'webhook_ping' => 'ping'] as $fixture => $type) {
            if (! $this->wants($fixture)) {
                continue;
            }

            if (! isset($chosen[$fixture])) {
                $this->results[$fixture] = "NOT produced: no $type delivery for the tracked generation captured.";

                continue;
            }

            [$delivery, $note] = $chosen[$fixture];
            $this->save($fixture, $delivery);
            $verified = $secret === '' ? 'not checked (PIXELFORGE_DEV_SECRET not set)' : ($this->verifies($delivery, $secret) ? 'yes' : 'NO');
            $this->results[$fixture] = "produced by a $type delivery$note; signature verifies with the Dev secret: $verified.";
        }
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    private function chooseWebhooks(?string $succeedId, ?string $failId): array
    {
        $wanted = [
            'webhook_processing' => ['generation.processing', $succeedId],
            'webhook_succeeded' => ['generation.succeeded', $succeedId],
            'webhook_failed' => ['generation.failed', $failId],
            'webhook_ping' => ['ping', null],
        ];
        $chosen = [];

        foreach ($wanted as $fixture => [$type, $id]) {
            foreach ($this->deliveries() as $delivery) {
                if ($this->eventType($delivery) !== $type) {
                    continue;
                }

                if ($fixture === 'webhook_ping' || ($id !== null && data_get($this->decoded($delivery), 'data.object.id') === $id)) {
                    $chosen[$fixture] = [$delivery, ''];

                    continue 2;
                }
            }
        }

        return $chosen;
    }

    /**
     * @return array<string, array<string, mixed>&array{raw_body: string}>
     */
    private function deliveries(): array
    {
        $deliveries = [];
        $paths = glob($this->captureDir.'/*.json') ?: [];
        sort($paths);

        foreach ($paths as $path) {
            $delivery = json_decode((string) file_get_contents($path), true);

            if (is_array($delivery) && is_string($delivery['raw_body'] ?? null)) {
                $deliveries[$path] = $delivery;
            }
        }

        return $deliveries;
    }

    /**
     * @param  array<string, mixed>  $delivery
     */
    private function eventType(array $delivery): string
    {
        return $this->header($delivery, 'Pixelforge-Event-Type')
            ?? (string) data_get($this->decoded($delivery), 'type', 'unknown');
    }

    /**
     * @param  array<string, mixed>  $delivery
     */
    private function verifies(array $delivery, string $secret): bool
    {
        $signature = (string) $this->header($delivery, 'Pixelforge-Signature');

        if (preg_match('/(?:^|,)t=(\d+)(?:,|$)/', $signature, $t) !== 1 || preg_match_all('/(?:^|,)v1=([0-9a-f]+)/', $signature, $v1) < 1) {
            return false;
        }

        $expected = hash_hmac('sha256', $t[1].'.'.$delivery['raw_body'], $secret);

        return array_any($v1[1], fn (string $candidate): bool => hash_equals($expected, $candidate));
    }

    /**
     * @param  array<string, string>  $tracked
     * @return array<string, array<string, mixed>>
     */
    private function waitForFinal(array $tracked): array
    {
        $finals = [];
        $deadline = time() + self::FINAL_DEADLINE_SECONDS;
        $this->line('Polling '.count($tracked).' generation(s) until succeeded or failed (up to '.self::FINAL_DEADLINE_SECONDS.' s).');

        while ($tracked !== [] && time() < $deadline) {
            sleep(self::POLL_SECONDS);

            foreach ($tracked as $label => $id) {
                $polled = $this->call("poll $label", 'GET', "/v1/generations/$id");
                $status = data_get($this->decoded($polled), 'status');

                if ($polled['status'] !== 200 || in_array($status, ['succeeded', 'failed'], true)) {
                    $finals[$label] = $polled;
                    unset($tracked[$label]);
                    $this->line("  $label: ".$this->describe($polled).', status '.(is_string($status) ? $status : 'unknown'));
                }
            }
        }

        foreach (array_keys($tracked) as $label) {
            $this->line("  $label: still not final after ".self::FINAL_DEADLINE_SECONDS.' s.');
        }

        return $finals;
    }

    /**
     * @param  array<string, array<string, mixed>>  $finals
     */
    private function expectFinal(string $fixture, string $label, string $status, array $finals): void
    {
        if (! isset($finals[$label])) {
            $this->results[$fixture] = "NOT produced: no final GET for the [$label] generation.";

            return;
        }

        $this->expect($fixture, "GET of the [$label] generation", $finals[$label], fn (array $r): bool => $r['status'] === 200 && data_get($this->decoded($r), 'status') === $status);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function create(string $label, array $body, string $key, bool $retry429 = true, bool $retry503 = true): array
    {
        if ($this->generations >= self::MAX_GENERATIONS) {
            throw new RuntimeException('Generation cap reached ('.self::MAX_GENERATIONS.") before $label.");
        }

        $created = $this->call($label, 'POST', '/v1/generations', json: $body, idempotencyKey: $key, retry429: $retry429, retry503: $retry503);

        if ($created['status'] === 202 && strtolower((string) $this->header($created, 'Idempotent-Replayed')) !== 'true') {
            $this->generations++;
        }

        return $created;
    }

    /**
     * @return array<string, mixed>
     */
    private function generationBody(string $prompt): array
    {
        return [
            'prompt' => $prompt,
            'size' => '1024x1024',
            'quality' => 'low',
            'metadata' => ['source' => 'make-record'],
        ];
    }

    /**
     * @param  array<array-key, mixed>  $query
     * @param  array<string, mixed>|null  $json
     * @return array<string, mixed>
     */
    private function call(
        string $label,
        string $method,
        string $path,
        array $query = [],
        ?array $json = null,
        ?string $idempotencyKey = null,
        bool $authenticated = true,
        bool $retry429 = true,
        bool $pace = true,
        bool $retry503 = true,
    ): array {
        $options = array_filter(['query' => $query, 'json' => $json], fn (?array $value): bool => $value !== null && $value !== []);

        for ($attempt = 0; ; $attempt++) {
            if ($pace) {
                $this->pace();
            }

            $this->requests++;
            $this->lastRequestAt = microtime(true);

            try {
                $response = $this->client($authenticated, $idempotencyKey)->send($method, $path, $options);
            } catch (Throwable $e) {
                $created = $method === 'POST' ? ' A generation may have been created.' : '';

                throw new RuntimeException("$label: no response (".get_class($e).").$created");
            }

            $recording = $this->recording($label, $method, $path, $query, $json, $idempotencyKey, $response, $attempt + 1);

            $status = $response->status();
            $retryable = ($status === 429 && $retry429) || ($status === 503 && $retry503);

            if (! $retryable || $attempt >= self::MAX_RETRIES) {
                return $recording;
            }

            $wait = $this->retryAfter($recording, $attempt);
            $this->line("  $label: HTTP $status (".$this->errorCode($recording)."), retrying with the same Idempotency-Key in $wait s.");
            sleep($wait);
        }
    }

    private function client(bool $authenticated, ?string $idempotencyKey): PendingRequest
    {
        $client = $this->configure(Http::baseUrl((string) config('pixelforge.base_url')), $authenticated);

        return $idempotencyKey === null ? $client : $client->withHeaders(['Idempotency-Key' => $idempotencyKey]);
    }

    private function configure(PendingRequest $client, bool $authenticated): PendingRequest
    {
        $client = $client->acceptJson()->timeout(15)->connectTimeout(5);

        return $authenticated ? $client->withToken((string) config('pixelforge.labels.dev.key')) : $client;
    }

    /**
     * @param  array<array-key, mixed>  $query
     * @param  array<string, mixed>|null  $json
     * @return array<string, mixed>
     */
    private function recording(string $label, string $method, string $path, array $query, ?array $json, ?string $idempotencyKey, Response $response, int $attempts): array
    {
        return [
            'source' => 'api',
            'call' => $label,
            'recorded_at' => gmdate(DATE_ATOM),
            'attempts' => $attempts,
            'request' => ['method' => $method, 'path' => $path, 'query' => $query, 'idempotency_key' => $idempotencyKey, 'json' => $json],
            'status' => $response->status(),
            'headers' => $response->headers(),
            'raw_body' => $response->body(),
        ];
    }

    private function pace(): void
    {
        $wait = $this->lastRequestAt + self::MIN_GAP_SECONDS - microtime(true);

        if ($wait > 0) {
            usleep((int) ($wait * 1_000_000));
        }
    }

    /**
     * @param  array<string, mixed>  $recording
     */
    private function retryAfter(array $recording, int $attempt): int
    {
        return max(1, (int) $this->header($recording, 'Retry-After'), 2 ** $attempt);
    }

    /**
     * @return array<int|string, string>
     */
    private function usageQuery(): array
    {
        parse_str(str_replace('{today}', gmdate('Y-m-d'), (string) getenv('RECORD_USAGE_QUERY')), $query);

        return array_map(fn (mixed $value): string => is_scalar($value) ? (string) $value : '', $query);
    }

    /**
     * @param  array<string, mixed>  $recording
     */
    private function expect(string $fixture, string $label, array $recording, callable $matches): void
    {
        if ($matches($recording)) {
            $this->save($fixture, $recording);
            $this->results[$fixture] = "produced by $label (".$this->describe($recording).').';

            return;
        }

        $this->save("unexpected_$fixture", $recording);
        $this->results[$fixture] = "NOT produced: $label returned ".$this->describe($recording)." (saved as unexpected_$fixture.json).";
    }

    /**
     * @param  array<string, mixed>  $recording
     */
    private function save(string $name, array $recording): void
    {
        file_put_contents(
            "{$this->rawDir}/$name.json",
            json_encode($recording, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)."\n",
        );
    }

    /**
     * @param  array<string, mixed>  $recording
     */
    private function header(array $recording, string $name): ?string
    {
        foreach ((array) ($recording['headers'] ?? []) as $header => $value) {
            if (strcasecmp((string) $header, $name) === 0) {
                return is_array($value) ? implode(', ', array_map(strval(...), $value)) : (string) $value;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $recording
     */
    private function decoded(array $recording): mixed
    {
        return json_decode((string) ($recording['raw_body'] ?? ''), true);
    }

    /**
     * @param  array<string, mixed>  $recording
     */
    private function generationId(array $recording): ?string
    {
        $id = data_get($this->decoded($recording), 'id');

        return $recording['status'] === 202 && is_string($id) ? $id : null;
    }

    /**
     * @param  array<string, mixed>  $recording
     */
    private function errorCode(array $recording): string
    {
        $code = data_get($this->decoded($recording), 'error.code');

        return is_string($code) ? $code : 'none';
    }

    /**
     * @param  array<string, mixed>  $recording
     */
    private function describe(array $recording): string
    {
        return sprintf('HTTP %d, error code %s', (int) $recording['status'], $this->errorCode($recording));
    }

    private function summary(): int
    {
        $this->line('');
        $this->line('Expected fixtures:');
        $missing = 0;

        foreach ($this->only === null ? Scrubber::FIXTURES : array_intersect(Scrubber::FIXTURES, $this->only) as $fixture) {
            $result = $this->results[$fixture] ?? 'NOT produced: not reached.';
            $missing += str_starts_with($result, 'NOT') ? 1 : 0;
            $this->line("  $fixture: $result");
        }

        if ($this->only === null) {
            $this->line('  synthetic, not recorded: '.implode(', ', self::SYNTHETIC));
        } else {
            $this->line('  not in this run: '.implode(', ', array_diff(Scrubber::FIXTURES, $this->only)).'.');
        }

        $this->line(sprintf('Generations created: %d (cap %d). Requests sent: %d.', $this->generations, self::MAX_GENERATIONS, $this->requests));
        $this->line('Raw recordings: storage/recordings/raw/ (git-ignored; real IDs and signed URLs). Next: make scrub.');

        return $missing === 0 ? 0 : 3;
    }

    private function line(string $text): void
    {
        echo $text.PHP_EOL;
    }
}

$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

exit((new Recorder(dirname(__DIR__)))->run());

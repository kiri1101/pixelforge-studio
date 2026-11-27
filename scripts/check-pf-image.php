<?php

namespace Scripts;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

require __DIR__.'/../vendor/autoload.php';

$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

const SIZES = ['1024x1024', '1536x1024', '1024x1536'];
const POLL_SECONDS = 5;
const GIVE_UP_SECONDS = 180;
const MAX_429_RETRIES = 5;
const GIGABYTE = 1073741824;
const FIFTY_MEGABYTES = 52428800;
const DAILY_CAP = 500;

function stop(string $message): never
{
    fwrite(STDERR, $message.PHP_EOL);
    exit(1);
}

function client(): PendingRequest
{
    return Http::baseUrl((string) config('pixelforge.base_url'))
        ->withToken((string) config('pixelforge.labels.dev.key'))
        ->acceptJson()
        ->timeout(10)
        ->connectTimeout(5);
}

function describe(Response $response): string
{
    return sprintf('HTTP %d, error code: %s', $response->status(), data_get($response->json(), 'error.code', 'none'));
}

function send(callable $request, string $what): Response
{
    for ($attempt = 0; $attempt <= MAX_429_RETRIES; $attempt++) {
        try {
            $response = $request();
        } catch (Throwable $e) {
            stop("$what failed: ".get_class($e));
        }

        if ($response->status() !== 429) {
            return $response;
        }

        sleep(max(1, (int) $response->header('Retry-After')));
    }

    stop("$what kept returning 429: ".describe($response));
}

function measure(string $size): int
{
    $created = send(
        fn () => client()->withHeaders(['Idempotency-Key' => (string) Str::uuid()])->post('/v1/generations', [
            'prompt' => 'A plain red cube on a white table',
            'size' => $size,
            'quality' => 'high',
        ]),
        "create $size",
    );

    if ($created->status() !== 202) {
        stop("create $size rejected: ".describe($created).($created->status() === 401 ? ' (the Bearer assumption may be wrong)' : ''));
    }

    $id = (string) $created->json('id');
    $deadline = time() + GIVE_UP_SECONDS;

    do {
        sleep(POLL_SECONDS);
        $polled = send(fn () => client()->get("/v1/generations/$id"), "poll $size");

        if ($polled->status() !== 200) {
            stop("poll $size rejected: ".describe($polled));
        }

        $status = (string) $polled->json('status');
    } while (! in_array($status, ['succeeded', 'failed'], true) && time() < $deadline);

    if ($status !== 'succeeded') {
        stop("$size ended as '$status' for $id");
    }

    try {
        $image = Http::timeout(10)->connectTimeout(5)->get((string) $polled->json('image_url'));
    } catch (Throwable $e) {
        stop("download $size failed: ".get_class($e));
    }

    if (! $image->successful()) {
        stop("download $size failed: HTTP ".$image->status());
    }

    return strlen($image->body());
}

if (config('pixelforge.fake')) {
    stop('Refusing to run: PIXELFORGE_FAKE is true. Set PIXELFORGE_FAKE=false.');
}

if (empty(config('pixelforge.labels.dev.key'))) {
    stop('Refusing to run: PIXELFORGE_DEV_KEY is empty.');
}

$bytes = [];

foreach (SIZES as $size) {
    $bytes[$size] = measure($size);
    echo "$size high: {$bytes[$size]} bytes".PHP_EOL;
}

$max = max($bytes);
$entry = sprintf(
    '**F-IMG** (image sizes): measured %s (UTC), quality `high`, one image per size: %s. Max: %d bytes.',
    gmdate('Y-m-d'),
    implode('; ', array_map(fn (string $size, int $count) => "`$size` = $count bytes", array_keys($bytes), $bytes)),
    $max,
);

$path = __DIR__.'/../docs/facts.md';
$lines = explode("\n", (string) file_get_contents($path));
$replaced = false;

foreach ($lines as $index => $line) {
    if (str_starts_with($line, '**F-IMG**')) {
        $lines[$index] = $entry;
        $replaced = true;
    }
}

if (! $replaced) {
    stop('No line starting with **F-IMG** in docs/facts.md; nothing written.');
}

file_put_contents($path, implode("\n", $lines));

$needed = $max * DAILY_CAP + FIFTY_MEGABYTES;
$budget = (int) (GIGABYTE * 0.8);
printf('D-Q3 arithmetic (1 GB = %d bytes, 50 MB = %d bytes):%s', GIGABYTE, FIFTY_MEGABYTES, PHP_EOL);
printf('(%d x %d) + %d = %d bytes needed vs 80%% of 1 GB = %d bytes%s', $max, DAILY_CAP, FIFTY_MEGABYTES, $needed, $budget, PHP_EOL);
printf('Needed is %s the budget. D-Q3 is yours to decide.%s', $needed <= $budget ? 'within' : 'over', PHP_EOL);

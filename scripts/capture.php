<?php

declare(strict_types=1);

$path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || $path !== '/webhooks/pixelforge/dev') {
    http_response_code(404);

    return;
}

$dir = (string) getenv('RECORD_CAPTURE_DIR');
$name = sprintf('%s/%.6f-%s.json', $dir, microtime(true), bin2hex(random_bytes(4)));

$delivery = [
    'source' => 'webhook',
    'status' => 200,
    'method' => 'POST',
    'path' => $path,
    'headers' => getallheaders(),
    'raw_body' => (string) file_get_contents('php://input'),
    'received_at' => microtime(true),
];

file_put_contents($name.'.tmp', json_encode($delivery, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRETTY_PRINT));
rename($name.'.tmp', $name);

http_response_code(200);
header('Content-Type: text/plain');
echo 'ok';

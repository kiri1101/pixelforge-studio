<?php

namespace App\Http\Middleware;

use App\Audit\OperationalLogger;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class AssignRequestId
{
    public function handle(Request $request, Closure $next): Response
    {
        $header = $request->headers->get('X-Request-Id');
        $requestId = is_string($header) && preg_match('/^[\w-]{1,64}$/D', $header) === 1
            ? $header
            : (string) Str::uuid();

        Context::add('request_id', $requestId);

        $response = $next($request);
        $response->headers->set('X-Request-Id', $requestId);

        app(OperationalLogger::class)->log('http.request', [
            'method' => $request->method(),
            'path' => '/'.ltrim($request->path(), '/'),
            'status' => $response->getStatusCode(),
        ]);

        return $response;
    }
}

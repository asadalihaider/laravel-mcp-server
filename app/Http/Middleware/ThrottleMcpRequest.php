<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Per-session (falling back to per-IP) rate limiting for the HTTP transport.
 *
 * A misbehaving agent can issue tool calls in a tight loop; each one is a database
 * query. The limit is expressed in the MCP config rather than as a route-level
 * `throttle:` string so it sits next to the other transport settings, and the
 * rejection is a well-formed JSON-RPC error so the client's parser stays happy.
 */
class ThrottleMcpRequest
{
    public function handle(Request $request, Closure $next): Response
    {
        $maxAttempts = (int) config('mcp.http.rate_limit.max_attempts', 120);
        $decaySeconds = (int) config('mcp.http.rate_limit.decay_seconds', 60);

        $key = 'mcp:'.sha1(
            (string) ($request->header('Mcp-Session-Id') ?: $request->header('Authorization') ?: $request->ip()),
        );

        if (RateLimiter::tooManyAttempts($key, $maxAttempts)) {
            $retryAfter = RateLimiter::availableIn($key);

            return response()->json([
                'jsonrpc' => '2.0',
                'id' => null,
                'error' => [
                    'code' => -32600,
                    'message' => 'Invalid Request',
                    'data' => [
                        'detail' => sprintf(
                            'Rate limit exceeded: %d requests per %d seconds. Retry in %d seconds.',
                            $maxAttempts,
                            $decaySeconds,
                            $retryAfter,
                        ),
                    ],
                ],
            ], 429, [
                'Retry-After' => (string) $retryAfter,
                'X-RateLimit-Limit' => (string) $maxAttempts,
                'X-RateLimit-Remaining' => '0',
            ]);
        }

        RateLimiter::hit($key, $decaySeconds);

        $response = $next($request);

        $response->headers->set('X-RateLimit-Limit', (string) $maxAttempts);
        $response->headers->set(
            'X-RateLimit-Remaining',
            (string) max(0, RateLimiter::remaining($key, $maxAttempts)),
        );

        return $response;
    }
}

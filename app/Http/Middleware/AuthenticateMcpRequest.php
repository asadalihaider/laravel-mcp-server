<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bearer-token authentication for the HTTP transport.
 *
 * MCP's own authorization spec layers OAuth 2.1 on top of HTTP; a shared bearer
 * token is the honest minimum for a self-hosted server behind a reverse proxy,
 * and it is deliberately fail-closed: if no token is configured, the endpoint
 * refuses every request rather than serving the catalog to the internet.
 */
class AuthenticateMcpRequest
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('mcp.http.token', '');

        if ($expected === '') {
            return $this->deny(
                'This server has no MCP_HTTP_TOKEN configured, so the HTTP transport is refusing all requests.',
                503,
            );
        }

        $presented = $this->bearerToken($request);

        if ($presented === null) {
            return $this->deny('Missing bearer token. Send "Authorization: Bearer <token>".', 401);
        }

        // Constant-time comparison: a timing oracle on a shared secret is cheap to
        // avoid and expensive to explain afterwards.
        if (! hash_equals($expected, $presented)) {
            return $this->deny('Invalid bearer token.', 401);
        }

        return $next($request);
    }

    private function bearerToken(Request $request): ?string
    {
        $header = (string) $request->header('Authorization', '');

        if (preg_match('/^Bearer\s+(\S+)$/i', $header, $matches) !== 1) {
            return null;
        }

        return $matches[1];
    }

    private function deny(string $detail, int $status): Response
    {
        return response()->json([
            'jsonrpc' => '2.0',
            'id' => null,
            'error' => [
                'code' => -32600,
                'message' => 'Invalid Request',
                'data' => ['detail' => $detail],
            ],
        ], $status, $status === 401 ? ['WWW-Authenticate' => 'Bearer realm="mcp"'] : []);
    }
}

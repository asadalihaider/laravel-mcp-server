<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Server identity
    |--------------------------------------------------------------------------
    |
    | Reported back to the client during the `initialize` handshake as the
    | `serverInfo` object, and used in log context for every tool call.
    |
    */

    'name' => env('MCP_SERVER_NAME', 'laravel-mcp-server'),

    'version' => env('MCP_SERVER_VERSION', '1.0.0'),

    /*
    |--------------------------------------------------------------------------
    | Instructions
    |--------------------------------------------------------------------------
    |
    | Optional free-form guidance returned by `initialize`. Clients surface this
    | to the model, so it is a good place to explain domain vocabulary.
    |
    */

    'instructions' => <<<'TXT'
    This server exposes a marine engine spare-parts store: products (with SKUs, stock
    levels and categories), customers, and orders with line items.

    Money is always expressed in minor units (cents) on the wire, alongside a
    pre-formatted display string. Dates are ISO-8601.

    Read tools are always available. The only write tool, `adjust_stock`, is disabled
    unless the server is started with writes enabled, and always requires `confirm: true`.
    TXT,

    /*
    |--------------------------------------------------------------------------
    | Protocol versions
    |--------------------------------------------------------------------------
    |
    | Supported MCP revisions, newest first. During `initialize` the server echoes
    | the client's requested version when it is supported, and otherwise replies
    | with the newest version it does support so the client can decide whether to
    | continue or disconnect.
    |
    */

    'protocol_versions' => [
        '2025-06-18',
        '2025-03-26',
        '2024-11-05',
    ],

    /*
    |--------------------------------------------------------------------------
    | Write protection
    |--------------------------------------------------------------------------
    |
    | Read-only by default. When disabled, destructive tools are still advertised
    | by `tools/list` (so the model can explain why it cannot act) but refuse to
    | execute. Every accepted mutation is written to the `stock_adjustments`
    | audit table.
    |
    */

    'allow_writes' => env('MCP_ALLOW_WRITES', false),

    /*
    |--------------------------------------------------------------------------
    | HTTP transport
    |--------------------------------------------------------------------------
    |
    | The streamable HTTP transport is opt-in. When enabled it is protected by a
    | bearer token and a per-token rate limit. Leave the token empty only if the
    | endpoint is already protected by something else in front of it.
    |
    */

    'http' => [
        'enabled' => env('MCP_HTTP_ENABLED', false),

        'path' => env('MCP_HTTP_PATH', 'mcp'),

        'token' => env('MCP_HTTP_TOKEN'),

        'rate_limit' => [
            'max_attempts' => (int) env('MCP_HTTP_RATE_LIMIT', 120),
            'decay_seconds' => (int) env('MCP_HTTP_RATE_DECAY', 60),
        ],

        // Idle lifetime of a streamable HTTP session, in seconds.
        'session_ttl' => (int) env('MCP_HTTP_SESSION_TTL', 3600),

        // How long an SSE stream is held open before the server closes it cleanly.
        'sse_max_seconds' => (int) env('MCP_SSE_MAX_SECONDS', 30),

        // Heartbeat interval for SSE comments that keep proxies from timing out.
        'sse_keepalive_seconds' => (int) env('MCP_SSE_KEEPALIVE_SECONDS', 10),
    ],

    /*
    |--------------------------------------------------------------------------
    | Logging
    |--------------------------------------------------------------------------
    |
    | The stdio transport owns stdout, so nothing may be written there except
    | protocol frames. This channel must therefore resolve to a file or stderr.
    |
    */

    'log_channel' => env('MCP_LOG_CHANNEL', 'mcp'),

    /*
    |--------------------------------------------------------------------------
    | Result limits
    |--------------------------------------------------------------------------
    */

    'limits' => [
        'default_page_size' => 20,
        'max_page_size' => 100,
    ],

];

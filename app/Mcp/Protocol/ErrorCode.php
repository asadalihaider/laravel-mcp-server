<?php

declare(strict_types=1);

namespace App\Mcp\Protocol;

/**
 * The JSON-RPC 2.0 error codes this server can emit.
 *
 * -32700..-32600 and -32603 are defined by JSON-RPC itself; the -32000 range is
 * reserved for implementation-defined server errors, which MCP leaves to the
 * server to define.
 *
 * @see https://www.jsonrpc.org/specification#error_object
 */
enum ErrorCode: int
{
    case ParseError = -32700;
    case InvalidRequest = -32600;
    case MethodNotFound = -32601;
    case InvalidParams = -32602;
    case InternalError = -32603;

    /** The client called a method before completing the `initialize` handshake. */
    case NotInitialized = -32002;

    public function message(): string
    {
        return match ($this) {
            self::ParseError => 'Parse error',
            self::InvalidRequest => 'Invalid Request',
            self::MethodNotFound => 'Method not found',
            self::InvalidParams => 'Invalid params',
            self::InternalError => 'Internal error',
            self::NotInitialized => 'Server not initialized',
        };
    }
}

<?php

declare(strict_types=1);

namespace App\Mcp\Protocol;

/**
 * A decoded JSON-RPC 2.0 call.
 *
 * A request with no `id` is a *notification*: the peer expects no response, and
 * per the spec the server must stay silent even if handling it fails.
 */
final readonly class JsonRpcRequest
{
    /**
     * @param  array<string, mixed>  $params
     */
    public function __construct(
        public string $method,
        public array $params = [],
        public string|int|null $id = null,
        public bool $isNotification = false,
    ) {}

    /**
     * @param  mixed  $payload  One already-decoded JSON value.
     *
     * @throws JsonRpcException when the payload is not a well-formed request object.
     */
    public static function fromArray(mixed $payload): self
    {
        if (! is_array($payload) || array_is_list($payload)) {
            throw JsonRpcException::invalidRequest('A JSON-RPC request must be a JSON object.');
        }

        if (($payload['jsonrpc'] ?? null) !== '2.0') {
            throw JsonRpcException::invalidRequest('The "jsonrpc" member must be exactly "2.0".');
        }

        $method = $payload['method'] ?? null;

        if (! is_string($method) || $method === '') {
            throw JsonRpcException::invalidRequest('The "method" member must be a non-empty string.');
        }

        $params = $payload['params'] ?? [];

        if (! is_array($params)) {
            throw JsonRpcException::invalidRequest('The "params" member must be an object or array when present.');
        }

        // `id` is absent for notifications. A null id is technically legal JSON-RPC
        // but MCP forbids it, so treat it as invalid rather than as a notification.
        $hasId = array_key_exists('id', $payload);
        $id = $hasId ? $payload['id'] : null;

        if ($hasId && ! is_string($id) && ! is_int($id)) {
            throw JsonRpcException::invalidRequest('The "id" member must be a string or a number.');
        }

        return new self(
            method: $method,
            params: $params,
            id: $id,
            isNotification: ! $hasId,
        );
    }

    public function param(string $key, mixed $default = null): mixed
    {
        return $this->params[$key] ?? $default;
    }
}

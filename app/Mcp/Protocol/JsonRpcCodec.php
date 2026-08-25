<?php

declare(strict_types=1);

namespace App\Mcp\Protocol;

use JsonException;

/**
 * Turns raw frames into requests and responses back into raw frames.
 *
 * Keeping the wire format in one place is what makes the two transports
 * interchangeable: stdio and HTTP differ only in how bytes are moved, never in
 * how they are interpreted.
 */
final class JsonRpcCodec
{
    /**
     * Decode one frame into the requests it contains.
     *
     * JSON-RPC allows a batch (a JSON array of request objects). MCP's 2025-06-18
     * revision removed batching, but decoding it costs nothing and keeps the
     * server usable by older clients, so batches are accepted and answered as a
     * batch of responses.
     *
     * @return array{0: list<JsonRpcRequest>, 1: bool} the requests, and whether the frame was a batch
     *
     * @throws JsonRpcException on malformed JSON or a structurally invalid batch
     */
    public function decode(string $frame): array
    {
        $trimmed = trim($frame);

        if ($trimmed === '') {
            throw JsonRpcException::parseError('Empty frame.');
        }

        try {
            $payload = json_decode($trimmed, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw JsonRpcException::parseError($e->getMessage());
        }

        if (is_array($payload) && array_is_list($payload)) {
            if ($payload === []) {
                throw JsonRpcException::invalidRequest('A batch must contain at least one request.');
            }

            return [array_map(JsonRpcRequest::fromArray(...), $payload), true];
        }

        return [[JsonRpcRequest::fromArray($payload)], false];
    }

    /**
     * Encode responses back into a single frame, or null when every request in the
     * frame was a notification and there is therefore nothing to send.
     *
     * @param  list<JsonRpcResponse>  $responses
     */
    public function encode(array $responses, bool $wasBatch): ?string
    {
        if ($responses === []) {
            return null;
        }

        $payload = $wasBatch
            ? array_map(static fn (JsonRpcResponse $r): array => $r->toArray(), $responses)
            : $responses[0]->toArray();

        return $this->encodeValue($payload);
    }

    /**
     * @param  array<array-key, mixed>|object  $value
     */
    public function encodeValue(array|object $value): string
    {
        $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

        if ($json === false) {
            // Encoding our own response must never fail silently: replacing it with a
            // valid internal-error frame keeps the stream well-formed.
            return '{"jsonrpc":"2.0","id":null,"error":{"code":-32603,"message":"Internal error",'
                .'"data":{"detail":"The response could not be encoded as JSON."}}}';
        }

        return $json;
    }
}

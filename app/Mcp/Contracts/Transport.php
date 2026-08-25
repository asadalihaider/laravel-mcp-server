<?php

declare(strict_types=1);

namespace App\Mcp\Contracts;

/**
 * A byte pipe that carries JSON-RPC frames.
 *
 * The server never knows which transport it is talking over: it pulls frames
 * with receive() until null, and pushes each response through send(). stdio
 * implements this over STDIN/STDOUT; the HTTP transport implements it over one
 * request body plus an SSE or JSON response.
 */
interface Transport
{
    /** Short identifier used in logs and audit records, e.g. `stdio`. */
    public function name(): string;

    /**
     * The session this connection belongs to, if the transport has a notion of
     * one. stdio has a single implicit session; HTTP issues an Mcp-Session-Id.
     */
    public function sessionId(): ?string;

    /** Block until the next frame arrives, or return null once the peer is gone. */
    public function receive(): ?string;

    /** Write one complete JSON-RPC frame back to the peer. */
    public function send(string $frame): void;

    /** Release any underlying handles. Safe to call more than once. */
    public function close(): void;
}

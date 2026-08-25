<?php

declare(strict_types=1);

namespace App\Mcp\Transport;

use App\Mcp\Contracts\Transport;

/**
 * The client half of MCP's streamable HTTP transport.
 *
 * A POST carries exactly one JSON-RPC frame; the controller decides whether to
 * answer with a plain JSON body or to hold an SSE stream open and push the frame
 * (plus any server-initiated messages) as events. Either way the framing rules
 * are identical to stdio, which is the whole point of the Transport seam.
 */
final class StreamableHttpTransport implements Transport
{
    private bool $consumed = false;

    /** @var list<string> */
    private array $outbound = [];

    public function __construct(
        private readonly string $body,
        private readonly ?string $sessionId = null,
    ) {}

    public function name(): string
    {
        return 'http';
    }

    public function sessionId(): ?string
    {
        return $this->sessionId;
    }

    public function receive(): ?string
    {
        if ($this->consumed) {
            return null;
        }

        $this->consumed = true;

        return $this->body;
    }

    public function send(string $frame): void
    {
        $this->outbound[] = $frame;
    }

    /**
     * Frames produced while handling the request, in order.
     *
     * @return list<string>
     */
    public function frames(): array
    {
        return $this->outbound;
    }

    public function close(): void
    {
        $this->consumed = true;
    }
}

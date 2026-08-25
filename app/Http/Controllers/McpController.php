<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Mcp\Server\McpServer;
use App\Mcp\Server\SessionStore;
use App\Mcp\Transport\StreamableHttpTransport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * MCP's streamable HTTP transport.
 *
 * One endpoint, three verbs:
 *
 *   POST   a JSON-RPC frame. Answered either as a plain JSON body or, when the
 *          client says it accepts text/event-stream, as an SSE stream carrying the
 *          same frame as a `message` event.
 *   GET    opens a server-to-client SSE stream for notifications. This server has
 *          nothing unsolicited to push, so the stream is a heartbeat that closes
 *          cleanly after a bounded interval rather than being held open forever.
 *   DELETE ends the session.
 *
 * The session id is minted during `initialize` and returned in `Mcp-Session-Id`;
 * every later request must present it.
 */
class McpController extends Controller
{
    public function __construct(
        private readonly McpServer $server,
        private readonly SessionStore $sessions,
    ) {}

    public function handle(Request $request): Response|JsonResponse|StreamedResponse
    {
        $body = $request->getContent();

        if (trim($body) === '') {
            return $this->protocolError('Request body must contain a JSON-RPC frame.', 400);
        }

        $sessionId = $this->resolveSessionId($request, $body);

        if ($sessionId instanceof JsonResponse) {
            return $sessionId;
        }

        $state = $this->sessions->get($sessionId);

        if ($state === null) {
            return $this->protocolError('Unknown or expired session. Send "initialize" to start a new one.', 404);
        }

        $this->server->restoreSession($state);

        $transport = new StreamableHttpTransport($body, $sessionId);
        $this->server->serve($transport);

        // Persist whatever the handshake changed before the response goes out.
        $this->sessions->put($sessionId, $this->server->session());

        $frames = $transport->frames();

        // Notifications produce no frames; the spec asks for 202 Accepted.
        if ($frames === []) {
            return response()->noContent(202)->withHeaders(['Mcp-Session-Id' => $sessionId]);
        }

        if ($this->wantsEventStream($request)) {
            return $this->stream($frames, $sessionId);
        }

        return response($frames[0], 200, [
            'Content-Type' => 'application/json',
            'Mcp-Session-Id' => $sessionId,
        ]);
    }

    /**
     * Server-to-client stream. Held open for a bounded time with SSE comment
     * heartbeats, then closed so proxies and clients can reconnect predictably.
     */
    public function stream(array $frames = [], ?string $sessionId = null): StreamedResponse
    {
        $maxSeconds = (int) config('mcp.http.sse_max_seconds', 30);
        $keepAlive = max(1, (int) config('mcp.http.sse_keepalive_seconds', 10));

        $response = new StreamedResponse(function () use ($frames, $maxSeconds, $keepAlive): void {
            $id = 0;

            foreach ($frames as $frame) {
                $this->emit('message', $frame, ++$id);
            }

            $deadline = microtime(true) + $maxSeconds;

            while (microtime(true) < $deadline) {
                if (connection_aborted() === 1) {
                    return;
                }

                // An SSE comment: keeps intermediaries from closing an idle stream
                // without being delivered to the client as a message.
                echo ": keep-alive\n\n";
                $this->flush();

                sleep($keepAlive);
            }
        });

        $response->headers->add(array_filter([
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache, no-transform',
            'Connection' => 'keep-alive',
            // Nginx buffers event streams by default, which makes them useless.
            'X-Accel-Buffering' => 'no',
            'Mcp-Session-Id' => $sessionId,
        ]));

        return $response;
    }

    /** Open a standalone notification stream (GET /mcp). */
    public function listen(Request $request): StreamedResponse|JsonResponse
    {
        $sessionId = (string) $request->header('Mcp-Session-Id', '');

        if ($sessionId === '' || ! $this->sessions->exists($sessionId)) {
            return $this->protocolError('A valid Mcp-Session-Id header is required to open a stream.', 404);
        }

        return $this->stream(sessionId: $sessionId);
    }

    /** Explicit session termination (DELETE /mcp). */
    public function terminate(Request $request): Response|JsonResponse
    {
        $sessionId = (string) $request->header('Mcp-Session-Id', '');

        if ($sessionId === '' || ! $this->sessions->exists($sessionId)) {
            return $this->protocolError('A valid Mcp-Session-Id header is required to terminate a session.', 404);
        }

        $this->sessions->forget($sessionId);

        return response()->noContent(204);
    }

    /**
     * An `initialize` frame mints a new session; everything else must present one.
     */
    private function resolveSessionId(Request $request, string $body): string|JsonResponse
    {
        $header = (string) $request->header('Mcp-Session-Id', '');

        if ($header !== '') {
            if (! SessionStore::isWellFormed($header)) {
                return $this->protocolError('Malformed Mcp-Session-Id header.', 400);
            }

            return $header;
        }

        if ($this->isInitialize($body)) {
            return $this->sessions->create();
        }

        return $this->protocolError(
            'Missing Mcp-Session-Id header. Send an "initialize" request first; its response carries the session id.',
            400,
        );
    }

    private function isInitialize(string $body): bool
    {
        $decoded = json_decode($body, true);

        if (is_array($decoded) && array_is_list($decoded)) {
            foreach ($decoded as $entry) {
                if (is_array($entry) && ($entry['method'] ?? null) === 'initialize') {
                    return true;
                }
            }

            return false;
        }

        return is_array($decoded) && ($decoded['method'] ?? null) === 'initialize';
    }

    private function wantsEventStream(Request $request): bool
    {
        $accept = strtolower((string) $request->header('Accept', ''));

        // Only stream when the client asked for SSE *specifically*; a wildcard
        // Accept header means "whatever", and plain JSON is the friendlier default.
        return str_contains($accept, 'text/event-stream');
    }

    private function emit(string $event, string $data, int $id): void
    {
        echo "id: {$id}\n";
        echo "event: {$event}\n";
        echo 'data: '.str_replace(["\r", "\n"], '', $data)."\n\n";

        $this->flush();
    }

    private function flush(): void
    {
        if (ob_get_level() > 0) {
            @ob_flush();
        }

        flush();
    }

    private function protocolError(string $detail, int $status): JsonResponse
    {
        return response()->json([
            'jsonrpc' => '2.0',
            'id' => null,
            'error' => [
                'code' => -32600,
                'message' => 'Invalid Request',
                'data' => ['detail' => $detail],
            ],
        ], $status);
    }
}

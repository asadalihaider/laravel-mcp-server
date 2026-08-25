<?php

declare(strict_types=1);

namespace App\Mcp\Server;

use App\Mcp\Contracts\McpPrompt;
use App\Mcp\Contracts\McpResource;
use App\Mcp\Contracts\Tool;
use App\Mcp\Contracts\Transport;
use App\Mcp\Protocol\ErrorCode;
use App\Mcp\Protocol\JsonRpcCodec;
use App\Mcp\Protocol\JsonRpcException;
use App\Mcp\Protocol\JsonRpcRequest;
use App\Mcp\Protocol\JsonRpcResponse;
use App\Mcp\Registry\PromptRegistry;
use App\Mcp\Registry\ResourceRegistry;
use App\Mcp\Registry\ToolRegistry;
use App\Mcp\Schema\SchemaValidator;
use App\Mcp\Support\ToolCallLogger;
use App\Mcp\Support\ToolContext;
use App\Mcp\Support\ToolResult;
use Illuminate\Contracts\Config\Repository as Config;
use Throwable;

/**
 * The transport-agnostic MCP endpoint.
 *
 * It knows the method table, the handshake, and how to turn a tool/resource/prompt
 * into a JSON-RPC result. It knows nothing about sockets, HTTP or stdin: those
 * live behind the Transport interface, which is what lets the exact same server
 * object be exercised from a unit test, from `mcp:serve`, and from POST /mcp.
 */
final class McpServer
{
    private SessionState $session;

    public function __construct(
        private readonly ToolRegistry $tools,
        private readonly ResourceRegistry $resources,
        private readonly PromptRegistry $prompts,
        private readonly SchemaValidator $validator,
        private readonly JsonRpcCodec $codec,
        private readonly ToolCallLogger $logger,
        private readonly Config $config,
    ) {
        $this->session = new SessionState;
    }

    public function session(): SessionState
    {
        return $this->session;
    }

    public function restoreSession(SessionState $session): void
    {
        $this->session = $session;
    }

    /**
     * Pump frames until the peer goes away. Used by the stdio transport; the HTTP
     * transport feeds a single frame through the same path.
     */
    public function serve(Transport $transport): void
    {
        while (($frame = $transport->receive()) !== null) {
            $response = $this->handleFrame($frame, $transport);

            if ($response !== null) {
                $transport->send($response);
            }
        }
    }

    /**
     * Handle one raw frame and return the raw response frame, or null when the
     * frame contained only notifications.
     */
    public function handleFrame(string $frame, Transport $transport): ?string
    {
        try {
            [$requests, $wasBatch] = $this->codec->decode($frame);
        } catch (JsonRpcException $e) {
            // A frame we cannot parse has no id to correlate against, so the spec
            // requires the response id to be null.
            return $this->codec->encode([JsonRpcResponse::failure(null, $e)], false);
        }

        $responses = [];

        foreach ($requests as $request) {
            $response = $this->handle($request, $transport);

            if ($response !== null) {
                $responses[] = $response;
            }
        }

        return $this->codec->encode($responses, $wasBatch);
    }

    /**
     * Dispatch one request. Returns null for notifications, which by definition
     * never produce a response even when they fail.
     */
    public function handle(JsonRpcRequest $request, Transport $transport): ?JsonRpcResponse
    {
        try {
            $result = $this->dispatch($request, $transport);
        } catch (JsonRpcException $e) {
            return $request->isNotification ? null : JsonRpcResponse::failure($request->id, $e);
        } catch (Throwable $e) {
            // Never let an internal failure escape as a stack trace: log the detail,
            // return a bare -32603.
            $this->logger->protocol('mcp.internal_error', [
                'method' => $request->method,
                'exception' => $e::class,
                'message' => $e->getMessage(),
                'file' => $e->getFile().':'.$e->getLine(),
            ]);

            return $request->isNotification
                ? null
                : JsonRpcResponse::failure($request->id, new JsonRpcException(ErrorCode::InternalError));
        }

        if ($request->isNotification) {
            return null;
        }

        return JsonRpcResponse::success($request->id, $result);
    }

    /**
     * @return array<string, mixed>
     */
    private function dispatch(JsonRpcRequest $request, Transport $transport): array
    {
        // `initialize` and `ping` are the only methods callable before the
        // handshake completes; everything else needs a negotiated session.
        if (! in_array($request->method, ['initialize', 'ping', 'notifications/initialized'], true)) {
            $this->assertInitialized();
        }

        return match ($request->method) {
            'initialize' => $this->initialize($request),
            'notifications/initialized' => $this->markInitialized(),
            'notifications/cancelled' => [],
            'ping' => [],
            'tools/list' => ['tools' => $this->tools->describe()],
            'tools/call' => $this->callTool($request, $transport),
            'resources/list' => ['resources' => $this->resources->describe()],
            'resources/templates/list' => ['resourceTemplates' => []],
            'resources/read' => $this->readResource($request),
            'prompts/list' => ['prompts' => $this->prompts->describe()],
            'prompts/get' => $this->getPrompt($request),
            default => throw JsonRpcException::methodNotFound($request->method),
        };
    }

    /**
     * The `initialize` handshake.
     *
     * Version negotiation per the spec: echo the client's version when supported,
     * otherwise answer with the newest version this server speaks and let the
     * client decide whether to proceed or disconnect.
     *
     * @return array<string, mixed>
     */
    private function initialize(JsonRpcRequest $request): array
    {
        $requested = $request->param('protocolVersion');

        if (! is_string($requested) || $requested === '') {
            throw JsonRpcException::invalidParams('"protocolVersion" is required and must be a string.');
        }

        /** @var list<string> $supported */
        $supported = $this->config->get('mcp.protocol_versions', []);

        $negotiated = in_array($requested, $supported, true) ? $requested : ($supported[0] ?? $requested);

        $clientInfo = $request->param('clientInfo');
        $capabilities = $request->param('capabilities');

        $this->session->protocolVersion = $negotiated;
        $this->session->clientInfo = is_array($clientInfo) ? $clientInfo : null;
        $this->session->clientCapabilities = is_array($capabilities) ? $capabilities : [];

        // Some clients never send notifications/initialized; treating a successful
        // initialize as sufficient keeps the server usable with both.
        $this->session->initialized = true;

        $this->logger->protocol('mcp.initialize', [
            'requested_version' => $requested,
            'negotiated_version' => $negotiated,
            'client' => $this->session->clientName(),
            'writes_allowed' => $this->writesAllowed(),
        ]);

        return [
            'protocolVersion' => $negotiated,
            'capabilities' => $this->capabilities(),
            'serverInfo' => [
                'name' => (string) $this->config->get('mcp.name'),
                'title' => 'Marine Parts Store',
                'version' => (string) $this->config->get('mcp.version'),
            ],
            'instructions' => (string) $this->config->get('mcp.instructions'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function capabilities(): array
    {
        return [
            // listChanged is false because the catalogue of tools is fixed at boot;
            // advertising it would promise notifications this server never sends.
            'tools' => ['listChanged' => false],
            'resources' => ['subscribe' => false, 'listChanged' => false],
            'prompts' => ['listChanged' => false],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function markInitialized(): array
    {
        $this->session->initialized = true;

        return [];
    }

    private function assertInitialized(): void
    {
        if (! $this->session->initialized) {
            throw new JsonRpcException(
                ErrorCode::NotInitialized,
                ErrorCode::NotInitialized->message(),
                ['detail' => 'Send an "initialize" request before calling any other method.'],
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function callTool(JsonRpcRequest $request, Transport $transport): array
    {
        $name = $request->param('name');

        if (! is_string($name) || $name === '') {
            throw JsonRpcException::invalidParams('"name" is required and must be a string.');
        }

        $tool = $this->tools->get($name);

        if (! $tool instanceof Tool) {
            throw JsonRpcException::invalidParams(
                sprintf('Unknown tool "%s".', $name),
                ['Available tools: '.implode(', ', $this->tools->keys())],
            );
        }

        $arguments = $request->param('arguments', []);

        if (! is_array($arguments)) {
            throw JsonRpcException::invalidParams('"arguments" must be an object.');
        }

        if (array_is_list($arguments) && $arguments !== []) {
            throw JsonRpcException::invalidParams('"arguments" must be an object, not an array.');
        }

        $schema = $tool->inputSchema();
        $arguments = $this->validator->applyDefaults($schema, $arguments);
        $errors = $this->validator->validate($schema, $arguments);

        if ($errors !== []) {
            throw JsonRpcException::invalidParams(
                sprintf('Invalid arguments for tool "%s".', $name),
                $errors,
            );
        }

        $context = new ToolContext(
            transport: $transport->name(),
            sessionId: $transport->sessionId(),
            writesAllowed: $this->writesAllowed(),
            clientName: $this->session->clientName(),
        );

        // The write gate lives here rather than inside each tool so that it cannot
        // be forgotten by a new tool, and so it is enforced before any work starts.
        if ($tool->isDestructive() && ! $context->writesAllowed) {
            $this->logger->protocol('mcp.write_blocked', [
                'tool' => $name,
                'transport' => $context->transport,
                'session_id' => $context->sessionId,
            ]);

            return ToolResult::error(sprintf(
                'The "%s" tool is disabled: this server is running read-only. '
                .'An operator must restart it with MCP_ALLOW_WRITES=true to enable stock mutations.',
                $name,
            ))->toArray();
        }

        $startedAt = hrtime(true);

        try {
            $result = $tool->handle($arguments, $context);
        } catch (JsonRpcException $e) {
            $this->logger->failed($name, $arguments, $context, $this->elapsedMs($startedAt), $e);

            throw $e;
        } catch (Throwable $e) {
            $this->logger->failed($name, $arguments, $context, $this->elapsedMs($startedAt), $e);

            // Business logic blew up. The model gets a useful sentence; the stack
            // trace stays in the log.
            return ToolResult::error(sprintf(
                'The "%s" tool failed unexpectedly. The failure has been logged for the operator.',
                $name,
            ))->toArray();
        }

        $this->logger->succeeded($name, $arguments, $context, $this->elapsedMs($startedAt), $result->isError);

        return $result->toArray();
    }

    /**
     * @return array<string, mixed>
     */
    private function readResource(JsonRpcRequest $request): array
    {
        $uri = $request->param('uri');

        if (! is_string($uri) || $uri === '') {
            throw JsonRpcException::invalidParams('"uri" is required and must be a string.');
        }

        $resource = $this->resources->get($uri);

        if (! $resource instanceof McpResource) {
            throw JsonRpcException::invalidParams(
                sprintf('Unknown resource "%s".', $uri),
                ['Available resources: '.implode(', ', $this->resources->keys())],
            );
        }

        return ['contents' => [$resource->read()->toArray()]];
    }

    /**
     * @return array<string, mixed>
     */
    private function getPrompt(JsonRpcRequest $request): array
    {
        $name = $request->param('name');

        if (! is_string($name) || $name === '') {
            throw JsonRpcException::invalidParams('"name" is required and must be a string.');
        }

        $prompt = $this->prompts->get($name);

        if (! $prompt instanceof McpPrompt) {
            throw JsonRpcException::invalidParams(
                sprintf('Unknown prompt "%s".', $name),
                ['Available prompts: '.implode(', ', $this->prompts->keys())],
            );
        }

        $arguments = $request->param('arguments', []);

        if (! is_array($arguments)) {
            throw JsonRpcException::invalidParams('"arguments" must be an object.');
        }

        $missing = [];
        $values = [];

        foreach ($prompt->arguments() as $declared) {
            $value = $arguments[$declared['name']] ?? null;

            if ($declared['required'] && (! is_string($value) || trim($value) === '')) {
                $missing[] = sprintf('Missing required argument "%s".', $declared['name']);

                continue;
            }

            if ($value !== null) {
                $values[$declared['name']] = (string) $value;
            }
        }

        if ($missing !== []) {
            throw JsonRpcException::invalidParams(sprintf('Invalid arguments for prompt "%s".', $name), $missing);
        }

        return $prompt->render($values)->toArray();
    }

    private function writesAllowed(): bool
    {
        return filter_var($this->config->get('mcp.allow_writes', false), FILTER_VALIDATE_BOOLEAN);
    }

    private function elapsedMs(float|int $startedAt): float
    {
        return (hrtime(true) - $startedAt) / 1_000_000;
    }
}

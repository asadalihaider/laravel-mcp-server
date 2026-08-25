<?php

declare(strict_types=1);

namespace App\Mcp\Support;

use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Log\LogManager;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Structured logging for every tool invocation.
 *
 * Every line carries the tool name, transport, session, duration and outcome, so
 * a single grep answers "what did the model actually do, and how long did it take".
 *
 * Critically for the stdio transport, this must never write to stdout: the log
 * channel is configured to a file (or stderr), because anything else on stdout
 * corrupts the JSON-RPC stream.
 */
final class ToolCallLogger
{
    public function __construct(
        private readonly LogManager $logs,
        private readonly Config $config,
    ) {}

    private function logger(): LoggerInterface
    {
        return $this->logs->channel($this->config->get('mcp.log_channel', 'mcp'));
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    public function succeeded(string $tool, array $arguments, ToolContext $context, float $durationMs, bool $isError): void
    {
        $this->logger()->info('mcp.tool_call', [
            'tool' => $tool,
            'outcome' => $isError ? 'tool_error' : 'ok',
            'duration_ms' => round($durationMs, 2),
            'transport' => $context->transport,
            'session_id' => $context->sessionId,
            'client' => $context->clientName,
            'arguments' => $this->redact($arguments),
        ]);
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    public function failed(string $tool, array $arguments, ToolContext $context, float $durationMs, Throwable $e): void
    {
        $this->logger()->error('mcp.tool_call', [
            'tool' => $tool,
            'outcome' => 'exception',
            'duration_ms' => round($durationMs, 2),
            'transport' => $context->transport,
            'session_id' => $context->sessionId,
            'client' => $context->clientName,
            'arguments' => $this->redact($arguments),
            'exception' => $e::class,
            'message' => $e->getMessage(),
            'file' => $e->getFile().':'.$e->getLine(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function protocol(string $message, array $context = []): void
    {
        $this->logger()->info($message, $context);
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function redact(array $arguments): array
    {
        $sensitive = ['token', 'password', 'secret', 'api_key', 'authorization'];

        foreach ($arguments as $key => $value) {
            if (in_array(strtolower((string) $key), $sensitive, true)) {
                $arguments[$key] = '[redacted]';
            }
        }

        return $arguments;
    }
}

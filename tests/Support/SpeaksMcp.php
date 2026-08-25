<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Mcp\Server\McpServer;
use App\Mcp\Transport\StdioTransport;

/**
 * Drives a real McpServer over a real StdioTransport backed by in-memory streams.
 *
 * Using the production transport rather than a test double means these tests also
 * cover the framing rules (one frame per line, trailing newline, blank-line
 * tolerance) instead of only the dispatch logic.
 */
trait SpeaksMcp
{
    private ?McpServer $server = null;

    private int $nextRequestId = 1;

    protected function server(): McpServer
    {
        return $this->server ??= app(McpServer::class);
    }

    /**
     * Send one or more raw frames and return the decoded responses.
     *
     * @param  list<string>  $frames
     * @return list<array<string, mixed>>
     */
    protected function exchange(array $frames): array
    {
        $input = fopen('php://memory', 'r+');
        $output = fopen('php://memory', 'r+');

        foreach ($frames as $frame) {
            fwrite($input, $frame."\n");
        }

        rewind($input);

        $transport = new StdioTransport($input, $output, 'test-session');
        $this->server()->serve($transport);

        rewind($output);
        $responses = [];

        while (($line = fgets($output)) !== false) {
            $line = trim($line);

            if ($line === '') {
                continue;
            }

            $decoded = json_decode($line, true);
            $responses[] = is_array($decoded) ? $decoded : ['__raw' => $line];
        }

        fclose($input);
        fclose($output);

        return $responses;
    }

    /**
     * The raw response frames, exactly as they were written to the stream.
     *
     * @param  list<string>  $frames
     * @return list<string>
     */
    protected function exchangeRaw(array $frames): array
    {
        $input = fopen('php://memory', 'r+');
        $output = fopen('php://memory', 'r+');

        foreach ($frames as $frame) {
            fwrite($input, $frame."\n");
        }

        rewind($input);

        $transport = new StdioTransport($input, $output, 'test-session');
        $this->server()->serve($transport);

        rewind($output);
        $lines = [];

        while (($line = fgets($output)) !== false) {
            if (trim($line) !== '') {
                $lines[] = rtrim($line, "\n");
            }
        }

        fclose($input);
        fclose($output);

        return $lines;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    protected function rpc(string $method, array $params = []): array
    {
        $frame = ['jsonrpc' => '2.0', 'id' => $this->nextRequestId++, 'method' => $method];

        if ($params !== []) {
            $frame['params'] = $params;
        }

        $responses = $this->exchange([(string) json_encode($frame)]);

        return $responses[0] ?? [];
    }

    /**
     * Complete the handshake so subsequent calls are allowed.
     */
    protected function initialize(string $protocolVersion = '2025-06-18'): array
    {
        return $this->rpc('initialize', [
            'protocolVersion' => $protocolVersion,
            'capabilities' => [],
            'clientInfo' => ['name' => 'phpunit', 'version' => '1.0'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    protected function callTool(string $name, array $arguments = []): array
    {
        return $this->rpc('tools/call', ['name' => $name, 'arguments' => $arguments]);
    }

    /**
     * The structuredContent of a successful tool call.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    protected function toolData(string $name, array $arguments = []): array
    {
        $response = $this->callTool($name, $arguments);

        $this->assertArrayNotHasKey('error', $response, sprintf(
            'Tool "%s" returned a protocol error: %s',
            $name,
            json_encode($response['error'] ?? null),
        ));

        $this->assertArrayNotHasKey('isError', $response['result'], sprintf(
            'Tool "%s" returned a tool error: %s',
            $name,
            $response['result']['content'][0]['text'] ?? '',
        ));

        return $response['result']['structuredContent'] ?? [];
    }

    /**
     * The text of a tool call that is expected to fail as a tool error.
     *
     * @param  array<string, mixed>  $arguments
     */
    protected function toolError(string $name, array $arguments = []): string
    {
        $response = $this->callTool($name, $arguments);

        $this->assertArrayNotHasKey('error', $response, 'Expected a tool error, got a protocol error.');
        $this->assertTrue($response['result']['isError'] ?? false, 'Expected isError to be true.');

        return (string) $response['result']['content'][0]['text'];
    }
}

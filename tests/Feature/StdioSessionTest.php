<?php

declare(strict_types=1);

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * A genuine end-to-end test: spawns `php artisan mcp:serve` as a child process and
 * talks JSON-RPC to it over a real pipe.
 *
 * This is the only test that can catch the failure mode that matters most for a
 * stdio MCP server — something other than a protocol frame ending up on stdout —
 * because everything else runs in-process where stdout is not the wire.
 *
 * It deliberately extends PHPUnit's TestCase rather than Laravel's: the server
 * under test is a separate process with its own bootstrapped application.
 */
final class StdioSessionTest extends TestCase
{
    /** @var resource|null */
    private $process = null;

    /** @var array<int, resource> */
    private array $pipes = [];

    private string $stderr = '';

    protected function setUp(): void
    {
        parent::setUp();

        $root = dirname(__DIR__, 2);

        if (! is_file($root.'/database/database.sqlite')) {
            $this->markTestSkipped('Run `php artisan migrate --seed` before the end-to-end stdio test.');
        }

        // PHPUnit exports phpunit.xml's <env> entries into the real process
        // environment, which the child would otherwise inherit — including
        // DB_DATABASE=:memory:, leaving the spawned server with no tables at all.
        // Point it back at the seeded file database explicitly.
        $environment = array_merge(getenv(), [
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => $root.'/database/database.sqlite',
            'MCP_ALLOW_WRITES' => 'false',
            'CACHE_STORE' => 'array',
            'SESSION_DRIVER' => 'array',
        ]);

        $this->process = proc_open(
            [PHP_BINARY, 'artisan', 'mcp:serve'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $this->pipes,
            $root,
            $environment,
        );

        $this->assertIsResource($this->process, 'Could not spawn the MCP server.');

        stream_set_blocking($this->pipes[2], false);
        stream_set_timeout($this->pipes[1], 30);
    }

    protected function tearDown(): void
    {
        foreach ($this->pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }

        if (is_resource($this->process)) {
            proc_close($this->process);
        }

        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>|string  $frame
     * @return array<string, mixed>|null
     */
    private function send(array|string $frame): ?array
    {
        $line = is_string($frame) ? $frame : (string) json_encode($frame);

        fwrite($this->pipes[0], $line."\n");
        fflush($this->pipes[0]);

        $response = fgets($this->pipes[1]);
        $this->drainStderr();

        if ($response === false) {
            return null;
        }

        $decoded = json_decode(trim($response), true);

        $this->assertIsArray($decoded, 'The server wrote a non-JSON line to stdout: '.$response);

        return $decoded;
    }

    private function drainStderr(): void
    {
        while (($line = fgets($this->pipes[2])) !== false) {
            $this->stderr .= $line;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function handshake(): array
    {
        return (array) $this->send([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => '2025-06-18',
                'capabilities' => [],
                'clientInfo' => ['name' => 'end-to-end-test', 'version' => '1.0'],
            ],
        ]);
    }

    #[Test]
    #[TestDox('a full session over a real pipe: handshake, discovery, tool call, resource read')]
    public function a_full_session_works_over_a_real_pipe(): void
    {
        $initialize = $this->handshake();

        $this->assertSame(1, $initialize['id']);
        $this->assertArrayNotHasKey('error', $initialize);
        // No Laravel container in this test: the server under test is the separate
        // process, so the expected versions are stated literally.
        $this->assertContains(
            $initialize['result']['protocolVersion'],
            ['2025-06-18', '2025-03-26', '2024-11-05'],
        );
        $this->assertSame('laravel-mcp-server', $initialize['result']['serverInfo']['name']);

        // A notification must produce nothing at all; the next response we read has
        // to be the answer to the request that follows it.
        fwrite($this->pipes[0], '{"jsonrpc":"2.0","method":"notifications/initialized"}'."\n");
        fflush($this->pipes[0]);

        $tools = $this->send(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list']);

        $this->assertSame(2, $tools['id'], 'The notification must not have produced a frame.');
        $this->assertCount(8, $tools['result']['tools']);

        $call = $this->send([
            'jsonrpc' => '2.0',
            'id' => 3,
            'method' => 'tools/call',
            'params' => ['name' => 'search_products', 'arguments' => ['query' => 'anode', 'per_page' => 2]],
        ]);

        $this->assertSame(3, $call['id']);
        $this->assertArrayNotHasKey('error', $call);
        $this->assertNotEmpty($call['result']['content'][0]['text']);
        $this->assertArrayHasKey('pagination', $call['result']['structuredContent']);

        $resource = $this->send([
            'jsonrpc' => '2.0',
            'id' => 4,
            'method' => 'resources/read',
            'params' => ['uri' => 'store://schema'],
        ]);

        $this->assertSame('text/markdown', $resource['result']['contents'][0]['mimeType']);
        $this->assertStringContainsString('# Store data model', $resource['result']['contents'][0]['text']);
    }

    #[Test]
    public function malformed_input_does_not_kill_the_session(): void
    {
        $this->handshake();

        $parseError = $this->send('{"jsonrpc":"2.0","id":9,');

        $this->assertSame(-32700, $parseError['error']['code']);
        $this->assertNull($parseError['id'], 'An unparseable frame has no id to echo.');

        $invalid = $this->send('{"jsonrpc":"1.0","id":10,"method":"ping"}');
        $this->assertSame(-32600, $invalid['error']['code']);

        $unknown = $this->send(['jsonrpc' => '2.0', 'id' => 11, 'method' => 'does/not/exist']);
        $this->assertSame(-32601, $unknown['error']['code']);

        // Still alive and still correct after three consecutive errors.
        $ping = $this->send(['jsonrpc' => '2.0', 'id' => 12, 'method' => 'ping']);
        $this->assertSame(12, $ping['id']);
        $this->assertArrayNotHasKey('error', $ping);
    }

    #[Test]
    public function blank_lines_between_frames_are_tolerated(): void
    {
        $this->handshake();

        fwrite($this->pipes[0], "\n\n");
        fflush($this->pipes[0]);

        $ping = $this->send(['jsonrpc' => '2.0', 'id' => 5, 'method' => 'ping']);

        $this->assertSame(5, $ping['id']);
    }

    #[Test]
    public function stdout_carries_protocol_frames_only_and_diagnostics_go_to_stderr(): void
    {
        $this->handshake();
        $this->send(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list']);
        $this->send(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'prompts/list']);

        // Close stdin so the server reaches EOF and exits, then read whatever is
        // left on both streams.
        fclose($this->pipes[0]);
        unset($this->pipes[0]);

        $remainingStdout = stream_get_contents($this->pipes[1]);
        $this->drainStderr();

        $this->assertSame(
            '',
            trim((string) $remainingStdout),
            'Nothing may follow the last protocol frame on stdout.',
        );

        // The startup banner proves the server does emit diagnostics — just not on stdout.
        $this->assertStringContainsString('ready on stdio', $this->stderr);
        $this->assertStringContainsString('client disconnected', $this->stderr);
    }
}

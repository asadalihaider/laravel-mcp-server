<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\SpeaksMcp;
use Tests\TestCase;

final class HandshakeTest extends TestCase
{
    use RefreshDatabase;
    use SpeaksMcp;

    #[Test]
    public function initialize_echoes_a_supported_protocol_version(): void
    {
        config(['mcp.protocol_versions' => ['2025-06-18', '2025-03-26', '2024-11-05']]);

        $response = $this->initialize('2025-03-26');

        $this->assertSame('2025-03-26', $response['result']['protocolVersion']);
    }

    #[Test]
    public function initialize_falls_back_to_the_newest_version_it_speaks(): void
    {
        config(['mcp.protocol_versions' => ['2025-06-18', '2025-03-26']]);

        $response = $this->initialize('1999-01-01');

        $this->assertSame('2025-06-18', $response['result']['protocolVersion']);
    }

    #[Test]
    public function initialize_advertises_capabilities_and_server_info(): void
    {
        $result = $this->initialize()['result'];

        $this->assertSame(
            ['tools', 'resources', 'prompts'],
            array_keys($result['capabilities']),
        );
        $this->assertFalse($result['capabilities']['tools']['listChanged']);
        $this->assertFalse($result['capabilities']['resources']['subscribe']);

        $this->assertSame(config('mcp.name'), $result['serverInfo']['name']);
        $this->assertSame(config('mcp.version'), $result['serverInfo']['version']);
        $this->assertNotEmpty($result['instructions']);
    }

    #[Test]
    public function initialize_requires_a_protocol_version(): void
    {
        $response = $this->rpc('initialize', ['capabilities' => [], 'clientInfo' => ['name' => 'x']]);

        $this->assertSame(-32602, $response['error']['code']);
        $this->assertStringContainsString('protocolVersion', $response['error']['data']['detail']);
    }

    #[Test]
    public function other_methods_are_refused_before_the_handshake(): void
    {
        $response = $this->rpc('tools/list');

        $this->assertSame(-32002, $response['error']['code']);
        $this->assertSame('Server not initialized', $response['error']['message']);
    }

    #[Test]
    public function ping_is_allowed_before_the_handshake_and_returns_an_empty_object(): void
    {
        // Asserted on the raw frame: an empty result must serialise as `{}`, and
        // decoding first would hide the difference between `{}` and `[]`.
        $frames = $this->exchangeRaw(['{"jsonrpc":"2.0","id":1,"method":"ping"}']);

        $this->assertSame('{"jsonrpc":"2.0","id":1,"result":{}}', $frames[0]);
    }

    #[Test]
    public function the_initialized_notification_produces_no_response(): void
    {
        $responses = $this->exchange([
            '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18","capabilities":{},"clientInfo":{"name":"t","version":"1"}}}',
            '{"jsonrpc":"2.0","method":"notifications/initialized"}',
        ]);

        $this->assertCount(1, $responses, 'A notification must never be answered.');
        $this->assertSame(1, $responses[0]['id']);
    }

    #[Test]
    public function a_failing_notification_still_produces_no_response(): void
    {
        $responses = $this->exchange(['{"jsonrpc":"2.0","method":"no/such/method"}']);

        $this->assertSame([], $responses);
    }

    #[Test]
    public function the_client_name_is_recorded_on_the_session(): void
    {
        $this->initialize();

        $this->assertSame('phpunit/1.0', $this->server()->session()->clientName());
        $this->assertTrue($this->server()->session()->initialized);
    }

    #[Test]
    public function a_batch_of_requests_is_answered_with_a_batch_of_responses(): void
    {
        $this->initialize();

        $responses = $this->exchange([
            '[{"jsonrpc":"2.0","id":10,"method":"ping"},{"jsonrpc":"2.0","id":11,"method":"tools/list"}]',
        ]);

        $this->assertCount(1, $responses, 'A batch must be answered in a single frame.');
        $this->assertCount(2, $responses[0]);
        $this->assertSame(10, $responses[0][0]['id']);
        $this->assertArrayHasKey('tools', $responses[0][1]['result']);
    }
}

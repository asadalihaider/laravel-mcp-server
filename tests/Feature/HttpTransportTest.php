<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The streamable HTTP transport: authentication, sessions, JSON and SSE responses,
 * and the rate limiter.
 */
final class HttpTransportTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'test-token';

    private int $nextId = 1;

    protected function setUp(): void
    {
        parent::setUp();

        RateLimiter::clear('mcp:'.sha1(self::TOKEN));

        $category = Category::factory()->create(['slug' => 'filters', 'name' => 'Filters']);
        Product::factory()->for($category)->create(['sku' => 'FIL-1001', 'name' => 'Fuel Filter Element']);
    }

    /**
     * @param  array<string, mixed>  $frame
     * @param  array<string, string>  $headers
     */
    private function send(array $frame, array $headers = [], bool $authenticated = true): TestResponse
    {
        if ($authenticated) {
            $headers['Authorization'] = 'Bearer '.self::TOKEN;
        }

        return $this->call(
            'POST',
            '/'.config('mcp.http.path'),
            server: $this->transformHeadersToServerVars($headers + ['Content-Type' => 'application/json']),
            content: (string) json_encode($frame),
        );
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function frame(string $method, array $params = []): array
    {
        $frame = ['jsonrpc' => '2.0', 'id' => $this->nextId++, 'method' => $method];

        if ($params !== []) {
            $frame['params'] = $params;
        }

        return $frame;
    }

    /**
     * Complete a handshake and return the session id.
     */
    private function handshake(): string
    {
        $response = $this->send($this->frame('initialize', [
            'protocolVersion' => '2025-06-18',
            'capabilities' => [],
            'clientInfo' => ['name' => 'http-test', 'version' => '1.0'],
        ]));

        $response->assertOk();

        return (string) $response->headers->get('Mcp-Session-Id');
    }

    // ---------------------------------------------------------- authentication

    #[Test]
    public function it_rejects_a_request_with_no_bearer_token(): void
    {
        $response = $this->send($this->frame('initialize'), authenticated: false);

        $response->assertStatus(401);
        $response->assertHeader('WWW-Authenticate', 'Bearer realm="mcp"');
        $this->assertSame(-32600, $response->json('error.code'));
        $this->assertStringContainsString('Missing bearer token', $response->json('error.data.detail'));
    }

    #[Test]
    public function it_rejects_a_request_with_the_wrong_bearer_token(): void
    {
        $response = $this->send($this->frame('initialize'), ['Authorization' => 'Bearer wrong'], authenticated: false);

        $response->assertStatus(401);
        $this->assertStringContainsString('Invalid bearer token', $response->json('error.data.detail'));
    }

    #[Test]
    public function it_fails_closed_when_no_token_is_configured(): void
    {
        config(['mcp.http.token' => '']);

        $this->send($this->frame('initialize'))
            ->assertStatus(503)
            ->assertJsonPath('error.data.detail', fn (string $d): bool => str_contains($d, 'refusing all requests'));
    }

    // --------------------------------------------------------------- sessions

    #[Test]
    public function initialize_mints_a_session_id(): void
    {
        $response = $this->send($this->frame('initialize', [
            'protocolVersion' => '2025-06-18',
            'capabilities' => [],
            'clientInfo' => ['name' => 'http-test', 'version' => '1.0'],
        ]));

        $response->assertOk();
        $this->assertStringStartsWith('application/json', (string) $response->headers->get('Content-Type'));

        $sessionId = $response->headers->get('Mcp-Session-Id');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', (string) $sessionId);
        $this->assertSame('2025-06-18', $response->json('result.protocolVersion'));
    }

    #[Test]
    public function a_non_initialize_request_without_a_session_is_rejected(): void
    {
        $this->send($this->frame('tools/list'))
            ->assertStatus(400)
            ->assertJsonPath('error.data.detail', fn (string $d): bool => str_contains($d, 'Missing Mcp-Session-Id'));
    }

    #[Test]
    public function an_unknown_session_id_is_rejected(): void
    {
        $this->send($this->frame('tools/list'), ['Mcp-Session-Id' => 'deadbeefdeadbeefdeadbeefdeadbeef'])
            ->assertStatus(404)
            ->assertJsonPath('error.data.detail', fn (string $d): bool => str_contains($d, 'Unknown or expired session'));
    }

    #[Test]
    public function a_malformed_session_id_is_rejected(): void
    {
        $this->send($this->frame('tools/list'), ['Mcp-Session-Id' => 'not a valid id!'])
            ->assertStatus(400)
            ->assertJsonPath('error.data.detail', fn (string $d): bool => str_contains($d, 'Malformed'));
    }

    #[Test]
    public function the_handshake_persists_across_requests(): void
    {
        $session = $this->handshake();

        $response = $this->send($this->frame('tools/list'), ['Mcp-Session-Id' => $session]);

        $response->assertOk();
        $this->assertCount(8, $response->json('result.tools'));
    }

    #[Test]
    public function a_session_can_be_terminated(): void
    {
        $session = $this->handshake();

        $this->call('DELETE', '/'.config('mcp.http.path'), server: $this->transformHeadersToServerVars([
            'Authorization' => 'Bearer '.self::TOKEN,
            'Mcp-Session-Id' => $session,
        ]))->assertNoContent();

        $this->send($this->frame('tools/list'), ['Mcp-Session-Id' => $session])->assertStatus(404);
    }

    // ------------------------------------------------------------- responses

    #[Test]
    public function a_tool_call_over_http_returns_the_same_payload_as_stdio(): void
    {
        $session = $this->handshake();

        $response = $this->send(
            $this->frame('tools/call', ['name' => 'search_products', 'arguments' => ['query' => 'filter']]),
            ['Mcp-Session-Id' => $session],
        );

        $response->assertOk();
        $this->assertSame('FIL-1001', $response->json('result.structuredContent.products.0.sku'));
    }

    #[Test]
    public function a_notification_is_answered_with_202_and_no_body(): void
    {
        $session = $this->handshake();

        $this->send(
            ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
            ['Mcp-Session-Id' => $session],
        )->assertStatus(202)->assertNoContent(202);
    }

    #[Test]
    public function a_client_that_accepts_event_stream_gets_server_sent_events(): void
    {
        config(['mcp.http.sse_max_seconds' => 0]);

        $session = $this->handshake();

        $response = $this->send(
            $this->frame('ping'),
            ['Mcp-Session-Id' => $session, 'Accept' => 'text/event-stream'],
        );

        $response->assertOk();
        $this->assertStringStartsWith('text/event-stream', (string) $response->headers->get('Content-Type'));
        $response->assertHeader('X-Accel-Buffering', 'no');

        $body = $response->streamedContent();

        $this->assertStringContainsString('event: message', $body);
        $this->assertStringContainsString('id: 1', $body);
        $this->assertStringContainsString('"result":{}', $body);
    }

    #[Test]
    public function the_notification_stream_requires_a_known_session(): void
    {
        $this->call('GET', '/'.config('mcp.http.path'), server: $this->transformHeadersToServerVars([
            'Authorization' => 'Bearer '.self::TOKEN,
        ]))->assertStatus(404);
    }

    #[Test]
    public function an_empty_body_is_rejected_before_parsing(): void
    {
        $this->call(
            'POST',
            '/'.config('mcp.http.path'),
            server: $this->transformHeadersToServerVars(['Authorization' => 'Bearer '.self::TOKEN]),
            content: '',
        )->assertStatus(400);
    }

    #[Test]
    public function malformed_json_over_http_still_produces_a_parse_error_frame(): void
    {
        $session = $this->handshake();

        $response = $this->call(
            'POST',
            '/'.config('mcp.http.path'),
            server: $this->transformHeadersToServerVars([
                'Authorization' => 'Bearer '.self::TOKEN,
                'Mcp-Session-Id' => $session,
                'Content-Type' => 'application/json',
            ]),
            content: '{"jsonrpc":"2.0",',
        );

        $response->assertOk();
        $this->assertSame(-32700, $response->json('error.code'));
        $this->assertNull($response->json('id'));
    }

    // ------------------------------------------------------------ rate limit

    #[Test]
    public function it_rate_limits_and_reports_remaining_quota(): void
    {
        config(['mcp.http.rate_limit.max_attempts' => 3, 'mcp.http.rate_limit.decay_seconds' => 60]);

        $first = $this->send($this->frame('initialize', [
            'protocolVersion' => '2025-06-18',
            'capabilities' => [],
            'clientInfo' => ['name' => 't', 'version' => '1'],
        ]));

        $first->assertOk();
        $first->assertHeader('X-RateLimit-Limit', '3');
        $first->assertHeader('X-RateLimit-Remaining', '2');

        $session = (string) $first->headers->get('Mcp-Session-Id');

        // The limiter keys on the session id once one exists, so exhaust that key.
        $this->send($this->frame('ping'), ['Mcp-Session-Id' => $session])->assertOk();
        $this->send($this->frame('ping'), ['Mcp-Session-Id' => $session])->assertOk();
        $this->send($this->frame('ping'), ['Mcp-Session-Id' => $session])->assertOk();

        $blocked = $this->send($this->frame('ping'), ['Mcp-Session-Id' => $session]);

        $blocked->assertStatus(429);
        $blocked->assertHeader('X-RateLimit-Remaining', '0');
        $this->assertNotNull($blocked->headers->get('Retry-After'));
        $this->assertSame(-32600, $blocked->json('error.code'));
        $this->assertStringContainsString('Rate limit exceeded', $blocked->json('error.data.detail'));
    }
}

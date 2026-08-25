<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Mcp\Protocol\ErrorCode;
use App\Mcp\Protocol\JsonRpcCodec;
use App\Mcp\Protocol\JsonRpcException;
use App\Mcp\Protocol\JsonRpcRequest;
use App\Mcp\Protocol\JsonRpcResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class JsonRpcCodecTest extends TestCase
{
    private JsonRpcCodec $codec;

    protected function setUp(): void
    {
        parent::setUp();

        $this->codec = new JsonRpcCodec;
    }

    #[Test]
    public function it_decodes_a_well_formed_request(): void
    {
        [$requests, $wasBatch] = $this->codec->decode('{"jsonrpc":"2.0","id":7,"method":"tools/list","params":{"a":1}}');

        $this->assertFalse($wasBatch);
        $this->assertCount(1, $requests);
        $this->assertSame('tools/list', $requests[0]->method);
        $this->assertSame(7, $requests[0]->id);
        $this->assertSame(['a' => 1], $requests[0]->params);
        $this->assertFalse($requests[0]->isNotification);
    }

    #[Test]
    public function a_request_without_an_id_is_a_notification(): void
    {
        [$requests] = $this->codec->decode('{"jsonrpc":"2.0","method":"notifications/initialized"}');

        $this->assertTrue($requests[0]->isNotification);
        $this->assertNull($requests[0]->id);
    }

    #[Test]
    public function it_decodes_a_batch(): void
    {
        [$requests, $wasBatch] = $this->codec->decode(
            '[{"jsonrpc":"2.0","id":1,"method":"ping"},{"jsonrpc":"2.0","id":2,"method":"ping"}]',
        );

        $this->assertTrue($wasBatch);
        $this->assertCount(2, $requests);
    }

    #[Test]
    #[DataProvider('malformedFrames')]
    public function it_rejects_malformed_json_with_a_parse_error(string $frame): void
    {
        try {
            $this->codec->decode($frame);
            $this->fail('Expected a JsonRpcException.');
        } catch (JsonRpcException $e) {
            $this->assertSame(ErrorCode::ParseError, $e->errorCode);
            $this->assertSame(-32700, $e->getCode());
        }
    }

    /** @return array<string, array{0: string}> */
    public static function malformedFrames(): array
    {
        return [
            'truncated object' => ['{"jsonrpc":"2.0","id":1,'],
            'not json at all' => ['definitely not json'],
            'empty frame' => ['   '],
            'trailing comma' => ['{"jsonrpc":"2.0","id":1,"method":"ping",}'],
        ];
    }

    #[Test]
    #[DataProvider('invalidRequests')]
    public function it_rejects_structurally_invalid_requests(string $frame, string $because): void
    {
        try {
            $this->codec->decode($frame);
            $this->fail('Expected a JsonRpcException because '.$because);
        } catch (JsonRpcException $e) {
            $this->assertSame(ErrorCode::InvalidRequest, $e->errorCode, $because);
            $this->assertSame(-32600, $e->getCode());
        }
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function invalidRequests(): array
    {
        return [
            'wrong version' => ['{"jsonrpc":"1.0","id":1,"method":"ping"}', 'jsonrpc must be exactly "2.0"'],
            'missing version' => ['{"id":1,"method":"ping"}', 'jsonrpc is required'],
            'missing method' => ['{"jsonrpc":"2.0","id":1}', 'method is required'],
            'empty method' => ['{"jsonrpc":"2.0","id":1,"method":""}', 'method must be non-empty'],
            'non-string method' => ['{"jsonrpc":"2.0","id":1,"method":42}', 'method must be a string'],
            'scalar params' => ['{"jsonrpc":"2.0","id":1,"method":"ping","params":"nope"}', 'params must be structured'],
            'object id' => ['{"jsonrpc":"2.0","id":{"a":1},"method":"ping"}', 'id must be a string or number'],
            'top-level scalar' => ['"hello"', 'a request must be an object'],
            'empty batch' => ['[]', 'a batch must not be empty'],
        ];
    }

    #[Test]
    public function it_encodes_an_empty_result_as_an_object_not_an_array(): void
    {
        $frame = $this->codec->encode([JsonRpcResponse::success(1, [])], false);

        $this->assertSame('{"jsonrpc":"2.0","id":1,"result":{}}', $frame);
    }

    #[Test]
    public function it_returns_null_when_there_is_nothing_to_send(): void
    {
        $this->assertNull($this->codec->encode([], false));
    }

    #[Test]
    public function it_encodes_a_batch_as_an_array(): void
    {
        $frame = $this->codec->encode([
            JsonRpcResponse::success(1, ['ok' => true]),
            JsonRpcResponse::failure(2, JsonRpcException::methodNotFound('nope')),
        ], true);

        $decoded = json_decode((string) $frame, true);

        $this->assertCount(2, $decoded);
        $this->assertSame(-32601, $decoded[1]['error']['code']);
        $this->assertSame('nope', $decoded[1]['error']['data']['method']);
    }

    #[Test]
    public function error_objects_carry_code_message_and_data(): void
    {
        $error = JsonRpcException::invalidParams('Bad arguments.', ['field: required'])->toErrorObject();

        $this->assertSame(-32602, $error['code']);
        $this->assertSame('Invalid params', $error['message']);
        $this->assertSame('Bad arguments.', $error['data']['detail']);
        $this->assertSame(['field: required'], $error['data']['errors']);
    }

    #[Test]
    public function a_request_can_read_params_with_a_default(): void
    {
        $request = new JsonRpcRequest('tools/call', ['name' => 'x']);

        $this->assertSame('x', $request->param('name'));
        $this->assertSame('fallback', $request->param('missing', 'fallback'));
    }
}

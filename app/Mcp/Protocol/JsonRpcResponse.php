<?php

declare(strict_types=1);

namespace App\Mcp\Protocol;

/**
 * A JSON-RPC 2.0 response frame: exactly one of `result` or `error`.
 */
final readonly class JsonRpcResponse
{
    /**
     * @param  array<string, mixed>|null  $result
     * @param  array{code: int, message: string, data?: array<string, mixed>}|null  $error
     */
    private function __construct(
        public string|int|null $id,
        public ?array $result = null,
        public ?array $error = null,
    ) {}

    /**
     * @param  array<string, mixed>  $result
     */
    public static function success(string|int|null $id, array $result): self
    {
        return new self($id, result: $result);
    }

    public static function failure(string|int|null $id, JsonRpcException $exception): self
    {
        return new self($id, error: $exception->toErrorObject());
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $frame = ['jsonrpc' => '2.0', 'id' => $this->id];

        if ($this->error !== null) {
            $frame['error'] = $this->error;
        } else {
            // An empty result must still serialise as `{}`, never as `[]`.
            $frame['result'] = $this->result === [] ? new \stdClass : $this->result;
        }

        return $frame;
    }
}

<?php

declare(strict_types=1);

namespace App\Mcp\Protocol;

use RuntimeException;
use Throwable;

/**
 * An error that is safe to surface to the client as a JSON-RPC error object.
 *
 * Anything thrown that is *not* one of these is logged with its stack trace and
 * reported as a bare -32603, so internals never leak through the protocol.
 */
class JsonRpcException extends RuntimeException
{
    /**
     * @param  array<string, mixed>|null  $data  Structured detail attached to the error object.
     */
    public function __construct(
        public readonly ErrorCode $errorCode,
        string $message = '',
        public readonly ?array $data = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message !== '' ? $message : $errorCode->message(), $errorCode->value, $previous);
    }

    public static function parseError(string $detail): self
    {
        return new self(ErrorCode::ParseError, ErrorCode::ParseError->message(), ['detail' => $detail]);
    }

    public static function invalidRequest(string $detail): self
    {
        return new self(ErrorCode::InvalidRequest, ErrorCode::InvalidRequest->message(), ['detail' => $detail]);
    }

    public static function methodNotFound(string $method): self
    {
        return new self(ErrorCode::MethodNotFound, ErrorCode::MethodNotFound->message(), ['method' => $method]);
    }

    /**
     * @param  list<string>  $errors
     */
    public static function invalidParams(string $detail, array $errors = []): self
    {
        return new self(
            ErrorCode::InvalidParams,
            ErrorCode::InvalidParams->message(),
            array_filter(['detail' => $detail, 'errors' => $errors ?: null], static fn ($v): bool => $v !== null),
        );
    }

    public static function internalError(string $detail): self
    {
        return new self(ErrorCode::InternalError, ErrorCode::InternalError->message(), ['detail' => $detail]);
    }

    /**
     * @return array{code: int, message: string, data?: array<string, mixed>}
     */
    public function toErrorObject(): array
    {
        $error = [
            'code' => $this->errorCode->value,
            'message' => $this->getMessage(),
        ];

        if ($this->data !== null && $this->data !== []) {
            $error['data'] = $this->data;
        }

        return $error;
    }
}

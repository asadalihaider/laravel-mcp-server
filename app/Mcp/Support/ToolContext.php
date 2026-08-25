<?php

declare(strict_types=1);

namespace App\Mcp\Support;

/**
 * Everything a tool is allowed to know about the call it is serving.
 *
 * Passing this explicitly (rather than reaching for globals) is what makes the
 * write gate testable: a test can construct a context with writes on or off.
 */
final readonly class ToolContext
{
    public function __construct(
        public string $transport,
        public ?string $sessionId = null,
        public bool $writesAllowed = false,
        public ?string $clientName = null,
    ) {}

    public static function forTesting(bool $writesAllowed = false): self
    {
        return new self(transport: 'test', sessionId: 'test-session', writesAllowed: $writesAllowed);
    }

    public function actor(): string
    {
        return $this->clientName !== null
            ? sprintf('mcp:%s (%s)', $this->transport, $this->clientName)
            : sprintf('mcp:%s', $this->transport);
    }
}

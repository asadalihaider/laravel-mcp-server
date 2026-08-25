<?php

declare(strict_types=1);

namespace App\Mcp\Support;

/**
 * The payload of a `tools/call` result.
 *
 * MCP draws a hard line between *protocol* errors (a JSON-RPC error object, which
 * the model never sees) and *tool* errors (a normal result with isError = true,
 * which the model does see and can react to). Business failures belong in the
 * second category, so they are represented here rather than thrown.
 */
final readonly class ToolResult
{
    /**
     * @param  list<array<string, mixed>>  $content
     * @param  array<string, mixed>|null  $structuredContent
     */
    private function __construct(
        public array $content,
        public bool $isError = false,
        public ?array $structuredContent = null,
    ) {}

    public static function text(string $text): self
    {
        return new self([['type' => 'text', 'text' => $text]]);
    }

    /**
     * Return both a human-readable summary and the machine-readable payload.
     *
     * The text block is what a model without structured-output support sees, so
     * it must stand on its own; `structuredContent` is the same data typed.
     *
     * @param  array<string, mixed>  $data
     */
    public static function structured(array $data, ?string $summary = null): self
    {
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $blocks = [];

        if ($summary !== null) {
            $blocks[] = ['type' => 'text', 'text' => $summary];
        }

        $blocks[] = ['type' => 'text', 'text' => $json === false ? '{}' : $json];

        return new self($blocks, structuredContent: $data);
    }

    /** A failure the model should see and can recover from. */
    public static function error(string $message): self
    {
        return new self([['type' => 'text', 'text' => $message]], isError: true);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $payload = ['content' => $this->content];

        if ($this->structuredContent !== null) {
            $payload['structuredContent'] = $this->structuredContent;
        }

        if ($this->isError) {
            $payload['isError'] = true;
        }

        return $payload;
    }
}

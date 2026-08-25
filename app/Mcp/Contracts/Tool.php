<?php

declare(strict_types=1);

namespace App\Mcp\Contracts;

use App\Mcp\Support\ToolContext;
use App\Mcp\Support\ToolResult;

/**
 * One callable MCP tool.
 *
 * Implementations are plain classes discovered from app/Mcp/Tools; adding a tool
 * means adding a file, never editing a dispatch table.
 */
interface Tool
{
    /** Stable machine name, e.g. `search_products`. This is what the model calls. */
    public function name(): string;

    /** Short human-readable label shown in client UIs. */
    public function title(): string;

    /**
     * What the tool does, when to use it, and any warnings.
     *
     * This is prompt text: the model chooses tools almost entirely from here, so
     * it is written for a reader who cannot see the code.
     */
    public function description(): string;

    /**
     * JSON Schema (draft 2020-12 subset) describing `arguments` for `tools/call`.
     *
     * @return array<string, mixed>
     */
    public function inputSchema(): array;

    /**
     * Behavioural hints from the MCP spec: readOnlyHint, destructiveHint,
     * idempotentHint, openWorldHint. Hints are advisory, never a security control.
     *
     * @return array<string, mixed>
     */
    public function annotations(): array;

    /** Whether this tool mutates state and must therefore respect the write gate. */
    public function isDestructive(): bool;

    /**
     * Execute the tool. Arguments have already been validated against inputSchema().
     *
     * @param  array<string, mixed>  $arguments
     */
    public function handle(array $arguments, ToolContext $context): ToolResult;
}

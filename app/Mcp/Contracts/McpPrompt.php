<?php

declare(strict_types=1);

namespace App\Mcp\Contracts;

use App\Mcp\Support\PromptResult;

/**
 * A server-provided prompt template, surfaced to users as a slash command or
 * similar affordance in the client.
 */
interface McpPrompt
{
    public function name(): string;

    public function title(): string;

    public function description(): string;

    /**
     * Declared arguments, in MCP's `{name, description, required}` shape.
     *
     * @return list<array{name: string, description: string, required: bool}>
     */
    public function arguments(): array;

    /**
     * @param  array<string, string>  $arguments
     */
    public function render(array $arguments): PromptResult;
}

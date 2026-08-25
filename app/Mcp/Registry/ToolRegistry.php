<?php

declare(strict_types=1);

namespace App\Mcp\Registry;

use App\Mcp\Contracts\Tool;

/**
 * @extends Registry<Tool>
 */
final class ToolRegistry extends Registry
{
    protected function contract(): string
    {
        return Tool::class;
    }

    protected function keyFor(object $item): string
    {
        /** @var Tool $item */
        return $item->name();
    }

    /**
     * The `tools/list` payload.
     *
     * @return list<array<string, mixed>>
     */
    public function describe(): array
    {
        return array_values(array_map(static fn (Tool $tool): array => [
            'name' => $tool->name(),
            'title' => $tool->title(),
            'description' => $tool->description(),
            'inputSchema' => $tool->inputSchema(),
            'annotations' => $tool->annotations(),
        ], $this->all()));
    }
}

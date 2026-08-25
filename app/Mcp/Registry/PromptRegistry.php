<?php

declare(strict_types=1);

namespace App\Mcp\Registry;

use App\Mcp\Contracts\McpPrompt;

/**
 * @extends Registry<McpPrompt>
 */
final class PromptRegistry extends Registry
{
    protected function contract(): string
    {
        return McpPrompt::class;
    }

    protected function keyFor(object $item): string
    {
        /** @var McpPrompt $item */
        return $item->name();
    }

    /**
     * The `prompts/list` payload.
     *
     * @return list<array<string, mixed>>
     */
    public function describe(): array
    {
        return array_values(array_map(static fn (McpPrompt $prompt): array => [
            'name' => $prompt->name(),
            'title' => $prompt->title(),
            'description' => $prompt->description(),
            'arguments' => $prompt->arguments(),
        ], $this->all()));
    }
}

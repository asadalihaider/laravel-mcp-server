<?php

declare(strict_types=1);

namespace App\Mcp\Registry;

use App\Mcp\Contracts\McpResource;

/**
 * @extends Registry<McpResource>
 */
final class ResourceRegistry extends Registry
{
    protected function contract(): string
    {
        return McpResource::class;
    }

    protected function keyFor(object $item): string
    {
        /** @var McpResource $item */
        return $item->uri();
    }

    /**
     * The `resources/list` payload.
     *
     * @return list<array<string, mixed>>
     */
    public function describe(): array
    {
        return array_values(array_map(static fn (McpResource $resource): array => [
            'uri' => $resource->uri(),
            'name' => $resource->name(),
            'title' => $resource->title(),
            'description' => $resource->description(),
            'mimeType' => $resource->mimeType(),
        ], $this->all()));
    }
}

<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Contracts\Tool;
use App\Mcp\Protocol\JsonRpcException;
use App\Mcp\Support\Money;
use App\Models\Product;
use Illuminate\Support\Str;

/**
 * Defaults shared by every tool: a derived title, read-only annotations, and a
 * couple of argument helpers that keep the concrete tools focused on their query.
 */
abstract class AbstractTool implements Tool
{
    public function title(): string
    {
        return Str::headline($this->name());
    }

    /**
     * MCP annotations. Read-only by default; the one write tool overrides these.
     *
     * @return array<string, mixed>
     */
    public function annotations(): array
    {
        return [
            'title' => $this->title(),
            'readOnlyHint' => true,
            'destructiveHint' => false,
            'idempotentHint' => true,
            // The store database is a closed world: results depend only on our own data.
            'openWorldHint' => false,
        ];
    }

    public function isDestructive(): bool
    {
        return false;
    }

    /**
     * Resolve "exactly one of id / sku" style arguments.
     *
     * Doing this in the handler rather than the schema is deliberate: expressing
     * it in JSON Schema needs oneOf, which most models handle poorly, and the
     * error message here is far more actionable than a schema failure.
     *
     * @param  array<string, mixed>  $arguments
     * @param  list<string>  $keys
     * @return array{0: string, 1: mixed}
     */
    protected function exactlyOne(array $arguments, array $keys, string $tool): array
    {
        $present = [];

        foreach ($keys as $key) {
            if (array_key_exists($key, $arguments) && $arguments[$key] !== null && $arguments[$key] !== '') {
                $present[$key] = $arguments[$key];
            }
        }

        if (count($present) !== 1) {
            throw JsonRpcException::invalidParams(
                sprintf('Invalid arguments for tool "%s".', $tool),
                [sprintf(
                    'Provide exactly one of: %s. Received %s.',
                    implode(', ', $keys),
                    $present === [] ? 'none' : implode(', ', array_keys($present)),
                )],
            );
        }

        /** @var string $key */
        $key = array_key_first($present);

        return [$key, $present[$key]];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array{0: int, 1: int}
     */
    protected function pagination(array $arguments): array
    {
        $page = max(1, (int) ($arguments['page'] ?? 1));
        $perPage = (int) ($arguments['per_page'] ?? config('mcp.limits.default_page_size', 20));
        $perPage = max(1, min($perPage, (int) config('mcp.limits.max_page_size', 100)));

        return [$page, $perPage];
    }

    /**
     * @return array<string, mixed>
     */
    protected function describeProduct(Product $product, bool $withDescription = false): array
    {
        $payload = [
            'id' => $product->id,
            'sku' => $product->sku,
            'name' => $product->name,
            'brand' => $product->brand,
            'category' => $product->relationLoaded('category') && $product->category !== null
                ? ['id' => $product->category->id, 'slug' => $product->category->slug, 'name' => $product->category->name]
                : null,
            'price' => Money::describe($product->price_cents, $product->currency),
            'stock' => [
                'on_hand' => $product->stock_on_hand,
                'reorder_threshold' => $product->reorder_threshold,
                'in_stock' => $product->isInStock(),
                'below_threshold' => $product->isBelowReorderThreshold(),
            ],
            'is_active' => $product->is_active,
        ];

        if ($withDescription) {
            $payload['description'] = $product->description;
            $payload['weight_grams'] = $product->weight_grams;
            $payload['cost'] = Money::describe($product->cost_cents, $product->currency);
        }

        return $payload;
    }

    /**
     * @return array{page: int, per_page: int, total: int, total_pages: int, has_more: bool}
     */
    protected function describePagination(int $page, int $perPage, int $total): array
    {
        $totalPages = $total === 0 ? 0 : (int) ceil($total / $perPage);

        return [
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'total_pages' => $totalPages,
            'has_more' => $page < $totalPages,
        ];
    }
}

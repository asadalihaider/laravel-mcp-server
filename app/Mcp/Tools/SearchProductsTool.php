<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Support\ToolContext;
use App\Mcp\Support\ToolResult;
use App\Models\Category;
use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;

final class SearchProductsTool extends AbstractTool
{
    public function name(): string
    {
        return 'search_products';
    }

    public function title(): string
    {
        return 'Search products';
    }

    public function description(): string
    {
        return <<<'TXT'
        Search the parts catalog by free text across SKU, product name, brand and description,
        with optional filters for category, stock availability and price band. Results are paginated.

        Use this when the customer describes what they need ("impeller for a Volvo D2", "zinc anode
        30mm") or quotes a partial part number. For an exact SKU you already know, `get_product`
        is cheaper and returns more detail.

        Prices are in euro cents. A `min_price_cents` of 5000 means fifty euro.
        TXT;
    }

    /**
     * @return array<string, mixed>
     */
    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'query' => [
                    'type' => 'string',
                    'description' => 'Free-text search across SKU, name, brand and description. Omit to browse by filter alone.',
                    'minLength' => 1,
                    'maxLength' => 120,
                ],
                'category' => [
                    'type' => 'string',
                    'description' => 'Category slug or name, e.g. "anodes" or "Impellers & Water Pumps". See the store://catalog/categories resource.',
                    'maxLength' => 80,
                ],
                'in_stock' => [
                    'type' => 'boolean',
                    'description' => 'When true, only return parts with stock on hand. When false, only return parts that are out of stock.',
                ],
                'min_price_cents' => [
                    'type' => 'integer',
                    'description' => 'Lowest acceptable unit price, in euro cents.',
                    'minimum' => 0,
                ],
                'max_price_cents' => [
                    'type' => 'integer',
                    'description' => 'Highest acceptable unit price, in euro cents.',
                    'minimum' => 0,
                ],
                'include_inactive' => [
                    'type' => 'boolean',
                    'description' => 'Include discontinued parts. Defaults to false.',
                    'default' => false,
                ],
                'sort' => [
                    'type' => 'string',
                    'description' => 'Result ordering.',
                    'enum' => ['relevance', 'price_asc', 'price_desc', 'stock_desc', 'name'],
                    'default' => 'relevance',
                ],
                'page' => [
                    'type' => 'integer',
                    'description' => 'Page number, starting at 1.',
                    'minimum' => 1,
                    'default' => 1,
                ],
                'per_page' => [
                    'type' => 'integer',
                    'description' => 'Results per page (1-100).',
                    'minimum' => 1,
                    'maximum' => 100,
                    'default' => 20,
                ],
            ],
            'additionalProperties' => false,
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    public function handle(array $arguments, ToolContext $context): ToolResult
    {
        $min = isset($arguments['min_price_cents']) ? (int) $arguments['min_price_cents'] : null;
        $max = isset($arguments['max_price_cents']) ? (int) $arguments['max_price_cents'] : null;

        if ($min !== null && $max !== null && $min > $max) {
            return ToolResult::error(
                'min_price_cents must be less than or equal to max_price_cents. '
                ."Received min={$min}, max={$max}.",
            );
        }

        $query = Product::query()->with('category');

        if (isset($arguments['query']) && trim((string) $arguments['query']) !== '') {
            $query->search((string) $arguments['query']);
        }

        $categoryName = null;

        if (isset($arguments['category']) && trim((string) $arguments['category']) !== '') {
            $needle = trim((string) $arguments['category']);

            $category = Category::query()
                ->where('slug', $needle)
                ->orWhere('name', $needle)
                ->first();

            if ($category === null) {
                return ToolResult::error(sprintf(
                    'No category matches "%s". Known categories: %s.',
                    $needle,
                    Category::query()->orderBy('name')->pluck('slug')->implode(', '),
                ));
            }

            $categoryName = $category->name;
            $query->where('category_id', $category->id);
        }

        if (array_key_exists('in_stock', $arguments) && is_bool($arguments['in_stock'])) {
            $arguments['in_stock']
                ? $query->where('stock_on_hand', '>', 0)
                : $query->where('stock_on_hand', '<=', 0);
        }

        if ($min !== null) {
            $query->where('price_cents', '>=', $min);
        }

        if ($max !== null) {
            $query->where('price_cents', '<=', $max);
        }

        if (($arguments['include_inactive'] ?? false) !== true) {
            $query->where('is_active', true);
        }

        $this->applySort($query, (string) ($arguments['sort'] ?? 'relevance'));

        [$page, $perPage] = $this->pagination($arguments);

        $total = (clone $query)->count();
        $products = $query->forPage($page, $perPage)->get();

        $payload = [
            'query' => $arguments['query'] ?? null,
            'filters' => array_filter([
                'category' => $categoryName,
                'in_stock' => $arguments['in_stock'] ?? null,
                'min_price_cents' => $min,
                'max_price_cents' => $max,
                'include_inactive' => $arguments['include_inactive'] ?? false,
            ], static fn ($value): bool => $value !== null),
            'pagination' => $this->describePagination($page, $perPage, $total),
            'products' => $products->map(fn (Product $p): array => $this->describeProduct($p))->all(),
        ];

        $summary = $total === 0
            ? 'No matching products.'
            : sprintf(
                'Found %d matching product%s; showing %d (page %d of %d).',
                $total,
                $total === 1 ? '' : 's',
                $products->count(),
                $page,
                $payload['pagination']['total_pages'],
            );

        return ToolResult::structured($payload, $summary);
    }

    /**
     * @param  Builder<Product>  $query
     */
    private function applySort(Builder $query, string $sort): void
    {
        match ($sort) {
            'price_asc' => $query->orderBy('price_cents'),
            'price_desc' => $query->orderByDesc('price_cents'),
            'stock_desc' => $query->orderByDesc('stock_on_hand'),
            'name' => $query->orderBy('name'),
            // "relevance" has no scoring function on SQLite; in-stock parts first,
            // then alphabetical, is the ordering a parts desk actually wants.
            default => $query->orderByRaw('CASE WHEN stock_on_hand > 0 THEN 0 ELSE 1 END')->orderBy('name'),
        };
    }
}

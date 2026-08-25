<?php

declare(strict_types=1);

namespace App\Mcp\Resources;

use App\Mcp\Contracts\McpResource;
use App\Mcp\Support\ResourceContents;
use App\Models\Category;

/**
 * The category tree, with product counts and stock health per category.
 *
 * Small, stable and cheap to read, which is exactly what a resource should be:
 * a client can pull it once at the start of a conversation so the model knows the
 * vocabulary before it starts calling tools.
 */
final class CategoriesResource implements McpResource
{
    public function uri(): string
    {
        return 'store://catalog/categories';
    }

    public function name(): string
    {
        return 'catalog_categories';
    }

    public function title(): string
    {
        return 'Catalog categories';
    }

    public function description(): string
    {
        return 'Every product category with its slug, description, product count and how many products are below their reorder threshold. Use the slugs as the "category" argument to search_products, sales_report and low_stock_alert.';
    }

    public function mimeType(): string
    {
        return 'application/json';
    }

    public function read(): ResourceContents
    {
        $categories = Category::query()
            ->withCount([
                'products',
                'products as active_products_count' => fn ($q) => $q->where('is_active', true),
                'products as below_threshold_count' => fn ($q) => $q->whereColumn('stock_on_hand', '<=', 'reorder_threshold'),
            ])
            ->orderBy('name')
            ->get()
            ->map(static fn (Category $category): array => [
                'slug' => $category->slug,
                'name' => $category->name,
                'description' => $category->description,
                'products' => $category->products_count,
                'active_products' => $category->active_products_count,
                'below_reorder_threshold' => $category->below_threshold_count,
            ])->all();

        return ResourceContents::json($this->uri(), [
            'generated_at' => now()->toIso8601String(),
            'count' => count($categories),
            'categories' => $categories,
        ]);
    }
}

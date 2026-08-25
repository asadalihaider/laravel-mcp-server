<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Support\Money;
use App\Mcp\Support\ToolContext;
use App\Mcp\Support\ToolResult;
use App\Models\Category;
use App\Models\OrderStatus;
use App\Models\Product;
use Illuminate\Support\Facades\DB;

final class LowStockAlertTool extends AbstractTool
{
    public function name(): string
    {
        return 'low_stock_alert';
    }

    public function title(): string
    {
        return 'Low stock alert';
    }

    public function description(): string
    {
        return <<<'TXT'
        List parts at or below their reorder threshold, worst first, with recent sales
        velocity and an estimate of how many days of cover remain.

        Use this to answer "what do we need to reorder", to prepare a purchase order, or
        as the input to the `restock_analysis` prompt. Out-of-stock parts that are still
        selling are listed first because they are the ones costing sales today.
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
                'category' => [
                    'type' => 'string',
                    'description' => 'Restrict to one category slug or name.',
                    'maxLength' => 80,
                ],
                'include_inactive' => [
                    'type' => 'boolean',
                    'description' => 'Include discontinued parts. Defaults to false.',
                    'default' => false,
                ],
                'velocity_days' => [
                    'type' => 'integer',
                    'description' => 'Window in days used to compute sales velocity. Defaults to 90.',
                    'minimum' => 7,
                    'maximum' => 365,
                    'default' => 90,
                ],
                'limit' => [
                    'type' => 'integer',
                    'description' => 'Maximum number of parts to return (1-100).',
                    'minimum' => 1,
                    'maximum' => 100,
                    'default' => 25,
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
        $windowDays = (int) ($arguments['velocity_days'] ?? 90);
        $limit = (int) ($arguments['limit'] ?? 25);
        $since = now()->subDays($windowDays);

        $query = Product::query()
            ->with('category')
            ->whereColumn('stock_on_hand', '<=', 'reorder_threshold');

        if (($arguments['include_inactive'] ?? false) !== true) {
            $query->where('is_active', true);
        }

        $categoryName = null;

        if (isset($arguments['category']) && trim((string) $arguments['category']) !== '') {
            $needle = trim((string) $arguments['category']);

            $category = Category::query()->where('slug', $needle)->orWhere('name', $needle)->first();

            if ($category === null) {
                return ToolResult::error(sprintf(
                    'No category matches "%s". Read store://catalog/categories for the list.',
                    $needle,
                ));
            }

            $categoryName = $category->name;
            $query->where('category_id', $category->id);
        }

        $total = (clone $query)->count();

        $products = $query
            // Out of stock first, then furthest below threshold.
            ->orderByRaw('CASE WHEN stock_on_hand <= 0 THEN 0 ELSE 1 END')
            ->orderByRaw('stock_on_hand - reorder_threshold')
            ->orderBy('name')
            ->limit($limit)
            ->get();

        $velocity = $this->velocity($products->pluck('id')->all(), $since);

        $items = $products->map(function (Product $product) use ($velocity, $windowDays): array {
            $units = $velocity[$product->id] ?? 0;
            $perDay = $windowDays > 0 ? $units / $windowDays : 0.0;

            $row = $this->describeProduct($product);
            $row['shortfall'] = $product->reorder_threshold - $product->stock_on_hand;
            $row['units_sold_in_window'] = $units;
            $row['units_per_day'] = round($perDay, 3);
            $row['days_of_cover'] = $perDay > 0 ? round($product->stock_on_hand / $perDay, 1) : null;
            $row['restock_cost_estimate'] = Money::describe(
                max(0, $row['shortfall'] + $product->reorder_threshold) * $product->cost_cents,
                $product->currency,
            );

            return $row;
        })->all();

        $payload = [
            'window_days' => $windowDays,
            'category' => $categoryName,
            'total_below_threshold' => $total,
            'returned' => count($items),
            'out_of_stock' => $products->where('stock_on_hand', '<=', 0)->count(),
            'products' => $items,
        ];

        $summary = $total === 0
            ? 'Nothing is at or below its reorder threshold.'
            : sprintf(
                '%d part%s at or below reorder threshold (%d completely out of stock); showing %d.',
                $total,
                $total === 1 ? '' : 's',
                $payload['out_of_stock'],
                count($items),
            );

        return ToolResult::structured($payload, $summary);
    }

    /**
     * Units sold per product within the window, in one query.
     *
     * @param  list<int>  $productIds
     * @return array<int, int>
     */
    private function velocity(array $productIds, \DateTimeInterface $since): array
    {
        if ($productIds === []) {
            return [];
        }

        return DB::table('order_lines')
            ->join('orders', 'orders.id', '=', 'order_lines.order_id')
            ->whereIn('order_lines.product_id', $productIds)
            ->whereIn('orders.status', OrderStatus::revenueBearing())
            ->where('orders.placed_at', '>=', $since)
            ->groupBy('order_lines.product_id')
            ->selectRaw('order_lines.product_id, sum(order_lines.quantity) as units')
            ->pluck('units', 'product_id')
            ->map(static fn ($units): int => (int) $units)
            ->all();
    }
}

<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Support\Money;
use App\Mcp\Support\ToolContext;
use App\Mcp\Support\ToolResult;
use App\Models\OrderStatus;
use App\Models\Product;

final class GetProductTool extends AbstractTool
{
    public function name(): string
    {
        return 'get_product';
    }

    public function title(): string
    {
        return 'Get product';
    }

    public function description(): string
    {
        return <<<'TXT'
        Fetch one part by database id or by SKU, including its category, full description,
        current stock position, cost and margin, and how many units have sold in the last
        ninety days.

        Provide exactly one of `id` or `sku`. Use `search_products` first if you only have
        a description of the part.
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
                'id' => [
                    'type' => 'integer',
                    'description' => 'Database id of the product.',
                    'minimum' => 1,
                ],
                'sku' => [
                    'type' => 'string',
                    'description' => 'Stock keeping unit, e.g. "ANO-1003". Case insensitive.',
                    'minLength' => 2,
                    'maxLength' => 64,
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
        [$key, $value] = $this->exactlyOne($arguments, ['id', 'sku'], $this->name());

        $product = $key === 'id'
            ? Product::query()->with('category')->find((int) $value)
            : Product::query()->with('category')->whereRaw('lower(sku) = ?', [mb_strtolower((string) $value)])->first();

        if ($product === null) {
            return ToolResult::error(sprintf('No product found for %s "%s".', $key, (string) $value));
        }

        $soldRecently = (int) $product->orderLines()
            ->whereHas('order', function ($query): void {
                $query->whereIn('status', OrderStatus::revenueBearing())
                    ->where('placed_at', '>=', now()->subDays(90));
            })
            ->sum('quantity');

        $margin = $product->price_cents - $product->cost_cents;

        $payload = $this->describeProduct($product, withDescription: true);
        $payload['margin'] = Money::describe($margin, $product->currency);
        $payload['margin_percent'] = $product->price_cents > 0
            ? round(($margin / $product->price_cents) * 100, 1)
            : null;
        $payload['units_sold_last_90_days'] = $soldRecently;

        $summary = sprintf(
            '%s (%s) — %s, %d in stock%s.',
            $product->name,
            $product->sku,
            Money::format($product->price_cents, $product->currency),
            $product->stock_on_hand,
            $product->isBelowReorderThreshold() ? ', at or below reorder threshold' : '',
        );

        return ToolResult::structured($payload, $summary);
    }
}

<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Support\Money;
use App\Mcp\Support\ToolContext;
use App\Mcp\Support\ToolResult;
use App\Models\Order;
use App\Models\OrderLine;

final class GetOrderTool extends AbstractTool
{
    public function name(): string
    {
        return 'get_order';
    }

    public function title(): string
    {
        return 'Get order';
    }

    public function description(): string
    {
        return <<<'TXT'
        Fetch one order in full: customer details, every line item with SKU, quantity and
        unit price, and the subtotal / shipping / tax / grand total breakdown.

        Provide exactly one of `id` or `reference`. References look like "SO-2025-00042".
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
                    'description' => 'Database id of the order.',
                    'minimum' => 1,
                ],
                'reference' => [
                    'type' => 'string',
                    'description' => 'Human-facing order reference, e.g. "SO-2025-00042".',
                    'minLength' => 3,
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
        [$key, $value] = $this->exactlyOne($arguments, ['id', 'reference'], $this->name());

        $order = $key === 'id'
            ? Order::query()->with(['customer', 'lines.product.category'])->find((int) $value)
            : Order::query()->with(['customer', 'lines.product.category'])
                ->whereRaw('lower(reference) = ?', [mb_strtolower((string) $value)])
                ->first();

        if ($order === null) {
            return ToolResult::error(sprintf('No order found for %s "%s".', $key, (string) $value));
        }

        $payload = [
            'id' => $order->id,
            'reference' => $order->reference,
            'status' => $order->status->value,
            'placed_at' => $order->placed_at->toIso8601String(),
            'notes' => $order->notes,
            'customer' => [
                'id' => $order->customer->id,
                'name' => $order->customer->name,
                'email' => $order->customer->email,
                'phone' => $order->customer->phone,
                'company' => $order->customer->company,
                'city' => $order->customer->city,
                'country' => $order->customer->country,
            ],
            'lines' => $order->lines->map(static fn (OrderLine $line): array => [
                'product_id' => $line->product_id,
                'sku' => $line->sku,
                'name' => $line->name,
                'category' => $line->product?->category?->name,
                'quantity' => $line->quantity,
                'unit_price' => Money::describe($line->unit_price_cents, $order->currency),
                'line_total' => Money::describe($line->line_total_cents, $order->currency),
            ])->all(),
            'totals' => [
                'subtotal' => Money::describe($order->subtotal_cents, $order->currency),
                'shipping' => Money::describe($order->shipping_cents, $order->currency),
                'tax' => Money::describe($order->tax_cents, $order->currency),
                'total' => Money::describe($order->total_cents, $order->currency),
            ],
            'line_count' => $order->lines->count(),
            'unit_count' => (int) $order->lines->sum('quantity'),
        ];

        $summary = sprintf(
            'Order %s for %s — %s, %d line(s), %s, placed %s.',
            $order->reference,
            $order->customer->name,
            $order->status->value,
            $payload['line_count'],
            Money::format($order->total_cents, $order->currency),
            $order->placed_at->toDateString(),
        );

        return ToolResult::structured($payload, $summary);
    }
}

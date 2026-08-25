<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Support\Money;
use App\Mcp\Support\ToolContext;
use App\Mcp\Support\ToolResult;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderStatus;

final class GetCustomerTool extends AbstractTool
{
    public function name(): string
    {
        return 'get_customer';
    }

    public function title(): string
    {
        return 'Get customer';
    }

    public function description(): string
    {
        return <<<'TXT'
        Fetch one customer with a summary of their order history: lifetime value, order
        count, average order value, first and most recent order, a status breakdown, and
        their most recently purchased parts.

        Provide exactly one of `id` or `email`.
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
                    'description' => 'Database id of the customer.',
                    'minimum' => 1,
                ],
                'email' => [
                    'type' => 'string',
                    'description' => 'Customer email address.',
                    'format' => 'email',
                    'maxLength' => 190,
                ],
                'recent_orders' => [
                    'type' => 'integer',
                    'description' => 'How many recent orders to include in the summary (0-25).',
                    'minimum' => 0,
                    'maximum' => 25,
                    'default' => 5,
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
        [$key, $value] = $this->exactlyOne($arguments, ['id', 'email'], $this->name());

        $customer = $key === 'id'
            ? Customer::query()->find((int) $value)
            : Customer::query()->whereRaw('lower(email) = ?', [mb_strtolower((string) $value)])->first();

        if ($customer === null) {
            return ToolResult::error(sprintf('No customer found for %s "%s".', $key, (string) $value));
        }

        $revenueStatuses = OrderStatus::revenueBearing();

        $orders = $customer->orders();
        $orderCount = (int) (clone $orders)->count();
        $lifetimeCents = (int) (clone $orders)->whereIn('status', $revenueStatuses)->sum('total_cents');
        $paidCount = (int) (clone $orders)->whereIn('status', $revenueStatuses)->count();

        $statusBreakdown = (clone $orders)
            ->selectRaw('status, count(*) as order_count, sum(total_cents) as value_cents')
            ->groupBy('status')
            ->orderBy('status')
            ->get()
            ->map(static fn ($row): array => [
                'status' => (string) $row->status->value,
                'orders' => (int) $row->order_count,
                'value' => Money::describe((int) $row->value_cents),
            ])->all();

        $limit = (int) ($arguments['recent_orders'] ?? 5);

        $recent = $limit > 0
            ? (clone $orders)->orderByDesc('placed_at')->limit($limit)->get()
            : collect();

        $topParts = $customer->orders()
            ->join('order_lines', 'order_lines.order_id', '=', 'orders.id')
            ->whereIn('orders.status', $revenueStatuses)
            ->selectRaw('order_lines.sku, order_lines.name, sum(order_lines.quantity) as units, sum(order_lines.line_total_cents) as revenue_cents')
            ->groupBy('order_lines.sku', 'order_lines.name')
            ->orderByDesc('revenue_cents')
            ->limit(5)
            ->get()
            ->map(static fn ($row): array => [
                'sku' => (string) $row->sku,
                'name' => (string) $row->name,
                'units' => (int) $row->units,
                'revenue' => Money::describe((int) $row->revenue_cents),
            ])->all();

        $payload = [
            'id' => $customer->id,
            'name' => $customer->name,
            'email' => $customer->email,
            'phone' => $customer->phone,
            'company' => $customer->company,
            'city' => $customer->city,
            'country' => $customer->country,
            'customer_since' => $customer->created_at?->toIso8601String(),
            'order_summary' => [
                'orders_total' => $orderCount,
                'orders_revenue_bearing' => $paidCount,
                'lifetime_value' => Money::describe($lifetimeCents),
                'average_order_value' => Money::describe($paidCount > 0 ? intdiv($lifetimeCents, $paidCount) : 0),
                'first_order_at' => (clone $orders)->min('placed_at'),
                'last_order_at' => (clone $orders)->max('placed_at'),
                'by_status' => $statusBreakdown,
            ],
            'recent_orders' => $recent->map(static fn (Order $order): array => [
                'id' => $order->id,
                'reference' => $order->reference,
                'status' => $order->status->value,
                'placed_at' => $order->placed_at->toIso8601String(),
                'total' => Money::describe($order->total_cents, $order->currency),
            ])->all(),
            'top_parts' => $topParts,
        ];

        $summary = sprintf(
            '%s (%s) — %d order%s, lifetime value %s.',
            $customer->name,
            $customer->email,
            $orderCount,
            $orderCount === 1 ? '' : 's',
            Money::format($lifetimeCents),
        );

        return ToolResult::structured($payload, $summary);
    }
}

<?php

declare(strict_types=1);

namespace App\Mcp\Resources;

use App\Mcp\Contracts\McpResource;
use App\Mcp\Support\Money;
use App\Mcp\Support\ResourceContents;
use App\Models\Order;

/**
 * A rolling snapshot of the last 25 orders.
 *
 * Deliberately a resource rather than a tool: it takes no arguments and answers
 * the standing question "what has just happened in the shop", which a client can
 * attach to a conversation without the model having to ask for it.
 */
final class RecentOrdersResource implements McpResource
{
    private const LIMIT = 25;

    public function uri(): string
    {
        return 'store://orders/recent';
    }

    public function name(): string
    {
        return 'recent_orders';
    }

    public function title(): string
    {
        return 'Recent orders';
    }

    public function description(): string
    {
        return 'The 25 most recent sales orders with customer, status and total. For filtering or paging, call the list_orders tool instead.';
    }

    public function mimeType(): string
    {
        return 'application/json';
    }

    public function read(): ResourceContents
    {
        $orders = Order::query()
            ->with('customer')
            ->withCount('lines')
            ->orderByDesc('placed_at')
            ->limit(self::LIMIT)
            ->get()
            ->map(static fn (Order $order): array => [
                'reference' => $order->reference,
                'placed_at' => $order->placed_at->toIso8601String(),
                'status' => $order->status->value,
                'customer' => $order->customer->name,
                'customer_email' => $order->customer->email,
                'lines' => $order->lines_count,
                'total' => Money::describe($order->total_cents, $order->currency),
            ])->all();

        return ResourceContents::json($this->uri(), [
            'generated_at' => now()->toIso8601String(),
            'limit' => self::LIMIT,
            'orders' => $orders,
        ]);
    }
}

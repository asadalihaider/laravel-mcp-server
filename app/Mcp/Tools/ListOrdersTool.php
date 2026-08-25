<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Support\Money;
use App\Mcp\Support\ToolContext;
use App\Mcp\Support\ToolResult;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderStatus;
use Illuminate\Support\Carbon;

final class ListOrdersTool extends AbstractTool
{
    public function name(): string
    {
        return 'list_orders';
    }

    public function title(): string
    {
        return 'List orders';
    }

    public function description(): string
    {
        return <<<'TXT'
        List sales orders, newest first, with optional filters for status, customer and
        date range. Returns order headers only: use `get_order` for line items.

        Dates are inclusive and given as YYYY-MM-DD. `from` and `to` filter on the date the
        order was placed.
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
                'status' => [
                    'type' => 'string',
                    'description' => 'Only orders in this status.',
                    'enum' => OrderStatus::values(),
                ],
                'customer_id' => [
                    'type' => 'integer',
                    'description' => 'Only orders belonging to this customer id.',
                    'minimum' => 1,
                ],
                'customer_email' => [
                    'type' => 'string',
                    'description' => 'Only orders belonging to the customer with this email address.',
                    'format' => 'email',
                    'maxLength' => 190,
                ],
                'from' => [
                    'type' => 'string',
                    'description' => 'Earliest placed-at date, inclusive (YYYY-MM-DD).',
                    'format' => 'date',
                ],
                'to' => [
                    'type' => 'string',
                    'description' => 'Latest placed-at date, inclusive (YYYY-MM-DD).',
                    'format' => 'date',
                ],
                'min_total_cents' => [
                    'type' => 'integer',
                    'description' => 'Only orders whose grand total is at least this many euro cents.',
                    'minimum' => 0,
                ],
                'page' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'default' => 1,
                    'description' => 'Page number, starting at 1.',
                ],
                'per_page' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'maximum' => 100,
                    'default' => 20,
                    'description' => 'Results per page (1-100).',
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
        $from = isset($arguments['from']) ? Carbon::parse((string) $arguments['from'])->startOfDay() : null;
        $to = isset($arguments['to']) ? Carbon::parse((string) $arguments['to'])->endOfDay() : null;

        if ($from !== null && $to !== null && $from->greaterThan($to)) {
            return ToolResult::error(sprintf(
                'The "from" date (%s) is after the "to" date (%s).',
                $from->toDateString(),
                $to->toDateString(),
            ));
        }

        $query = Order::query()->with('customer');

        if (isset($arguments['status'])) {
            $query->where('status', (string) $arguments['status']);
        }

        if (isset($arguments['customer_id'])) {
            $query->where('customer_id', (int) $arguments['customer_id']);
        }

        if (isset($arguments['customer_email'])) {
            $customer = Customer::query()
                ->whereRaw('lower(email) = ?', [mb_strtolower((string) $arguments['customer_email'])])
                ->first();

            if ($customer === null) {
                return ToolResult::error(sprintf('No customer found with email "%s".', (string) $arguments['customer_email']));
            }

            $query->where('customer_id', $customer->id);
        }

        if ($from !== null) {
            $query->where('placed_at', '>=', $from);
        }

        if ($to !== null) {
            $query->where('placed_at', '<=', $to);
        }

        if (isset($arguments['min_total_cents'])) {
            $query->where('total_cents', '>=', (int) $arguments['min_total_cents']);
        }

        [$page, $perPage] = $this->pagination($arguments);

        $total = (clone $query)->count();
        $grandTotal = (int) (clone $query)->sum('total_cents');

        $orders = $query->orderByDesc('placed_at')->forPage($page, $perPage)->get();

        $payload = [
            'filters' => array_filter([
                'status' => $arguments['status'] ?? null,
                'customer_id' => $arguments['customer_id'] ?? null,
                'customer_email' => $arguments['customer_email'] ?? null,
                'from' => $from?->toDateString(),
                'to' => $to?->toDateString(),
                'min_total_cents' => $arguments['min_total_cents'] ?? null,
            ], static fn ($value): bool => $value !== null),
            'pagination' => $this->describePagination($page, $perPage, $total),
            'matched_total_value' => Money::describe($grandTotal),
            'orders' => $orders->map(static fn (Order $order): array => [
                'id' => $order->id,
                'reference' => $order->reference,
                'status' => $order->status->value,
                'placed_at' => $order->placed_at->toIso8601String(),
                'customer' => [
                    'id' => $order->customer->id,
                    'name' => $order->customer->name,
                    'email' => $order->customer->email,
                ],
                'total' => Money::describe($order->total_cents, $order->currency),
            ])->all(),
        ];

        $summary = $total === 0
            ? 'No orders match those filters.'
            : sprintf(
                '%d order%s matched, worth %s in total; showing page %d of %d.',
                $total,
                $total === 1 ? '' : 's',
                Money::format($grandTotal),
                $page,
                $payload['pagination']['total_pages'],
            );

        return ToolResult::structured($payload, $summary);
    }
}

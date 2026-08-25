<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Support\Money;
use App\Mcp\Support\ToolContext;
use App\Mcp\Support\ToolResult;
use App\Models\OrderStatus;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class SalesReportTool extends AbstractTool
{
    public function name(): string
    {
        return 'sales_report';
    }

    public function title(): string
    {
        return 'Sales report';
    }

    public function description(): string
    {
        return <<<'TXT'
        Aggregate revenue and units sold over a date range, bucketed by day, week or month,
        and optionally broken down by product category.

        Only revenue-bearing orders (paid, processing, shipped, delivered) are counted;
        cancelled and refunded orders are excluded. Revenue is the net value of the goods
        sold — the sum of line totals — so it excludes shipping and tax. Defaults to the
        last twelve months bucketed by month.

        Use this for questions like "how did we do last quarter", "which category is
        growing", or "what were our best months".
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
                'period' => [
                    'type' => 'string',
                    'description' => 'Bucket size for the time series.',
                    'enum' => ['day', 'week', 'month'],
                    'default' => 'month',
                ],
                'from' => [
                    'type' => 'string',
                    'description' => 'Start of the reporting window, inclusive (YYYY-MM-DD). Defaults to twelve months ago.',
                    'format' => 'date',
                ],
                'to' => [
                    'type' => 'string',
                    'description' => 'End of the reporting window, inclusive (YYYY-MM-DD). Defaults to today.',
                    'format' => 'date',
                ],
                'by_category' => [
                    'type' => 'boolean',
                    'description' => 'Also return a per-category breakdown for the whole window.',
                    'default' => false,
                ],
                'category' => [
                    'type' => 'string',
                    'description' => 'Restrict the whole report to a single category slug or name.',
                    'maxLength' => 80,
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
        $period = (string) ($arguments['period'] ?? 'month');

        $to = isset($arguments['to'])
            ? Carbon::parse((string) $arguments['to'])->endOfDay()
            : Carbon::now()->endOfDay();

        $from = isset($arguments['from'])
            ? Carbon::parse((string) $arguments['from'])->startOfDay()
            : $to->copy()->subMonths(12)->startOfDay();

        if ($from->greaterThan($to)) {
            return ToolResult::error(sprintf(
                'The "from" date (%s) is after the "to" date (%s).',
                $from->toDateString(),
                $to->toDateString(),
            ));
        }

        $categoryFilter = isset($arguments['category']) ? trim((string) $arguments['category']) : null;

        $base = $this->baseQuery($from, $to, $categoryFilter);

        if ($base === null) {
            return ToolResult::error(sprintf(
                'No category matches "%s". Read store://catalog/categories for the list.',
                (string) $categoryFilter,
            ));
        }

        $bucket = $this->bucketExpression($period);

        $series = (clone $base)
            ->selectRaw("{$bucket} as bucket")
            ->selectRaw('count(distinct orders.id) as order_count')
            ->selectRaw('sum(order_lines.quantity) as units')
            ->selectRaw('sum(order_lines.line_total_cents) as revenue_cents')
            ->groupBy('bucket')
            ->orderBy('bucket')
            ->get()
            ->map(static fn ($row): array => [
                'period' => (string) $row->bucket,
                'orders' => (int) $row->order_count,
                'units' => (int) $row->units,
                'revenue' => Money::describe((int) $row->revenue_cents),
            ])->all();

        $totals = (clone $base)
            ->selectRaw('count(distinct orders.id) as order_count')
            ->selectRaw('sum(order_lines.quantity) as units')
            ->selectRaw('sum(order_lines.line_total_cents) as revenue_cents')
            ->first();

        $revenueCents = (int) ($totals->revenue_cents ?? 0);
        $orderCount = (int) ($totals->order_count ?? 0);

        $payload = [
            'window' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'period' => $period,
                'category' => $categoryFilter,
                'counted_statuses' => OrderStatus::revenueBearing(),
            ],
            'totals' => [
                'orders' => $orderCount,
                'units' => (int) ($totals->units ?? 0),
                'revenue' => Money::describe($revenueCents),
                'average_order_value' => Money::describe($orderCount > 0 ? intdiv($revenueCents, $orderCount) : 0),
            ],
            'series' => $series,
        ];

        if (($arguments['by_category'] ?? false) === true) {
            $payload['by_category'] = (clone $base)
                ->selectRaw('categories.name as category_name')
                ->selectRaw('sum(order_lines.quantity) as units')
                ->selectRaw('sum(order_lines.line_total_cents) as revenue_cents')
                ->groupBy('categories.name')
                ->orderByDesc('revenue_cents')
                ->get()
                ->map(static fn ($row): array => [
                    'category' => (string) $row->category_name,
                    'units' => (int) $row->units,
                    'revenue' => Money::describe((int) $row->revenue_cents),
                ])->all();
        }

        $best = $series === [] ? null : collect($series)->sortByDesc(fn (array $r): int => $r['revenue']['cents'])->first();

        $summary = $series === []
            ? sprintf('No revenue-bearing orders between %s and %s.', $from->toDateString(), $to->toDateString())
            : sprintf(
                '%s across %d orders between %s and %s (%d %s buckets)%s.',
                Money::format($revenueCents),
                $orderCount,
                $from->toDateString(),
                $to->toDateString(),
                count($series),
                $period,
                $best !== null ? sprintf('; best %s was %s at %s', $period, $best['period'], $best['revenue']['formatted']) : '',
            );

        return ToolResult::structured($payload, $summary);
    }

    /**
     * Join orders to their lines and categories once, so every aggregate below is
     * computed from the same filtered set.
     */
    private function baseQuery(Carbon $from, Carbon $to, ?string $category): ?QueryBuilder
    {
        $query = DB::table('orders')
            ->join('order_lines', 'order_lines.order_id', '=', 'orders.id')
            ->join('products', 'products.id', '=', 'order_lines.product_id')
            ->join('categories', 'categories.id', '=', 'products.category_id')
            ->whereIn('orders.status', OrderStatus::revenueBearing())
            ->whereBetween('orders.placed_at', [$from, $to]);

        if ($category !== null && $category !== '') {
            $exists = DB::table('categories')
                ->where('slug', $category)
                ->orWhere('name', $category)
                ->exists();

            if (! $exists) {
                return null;
            }

            $query->where(function (QueryBuilder $inner) use ($category): void {
                $inner->where('categories.slug', $category)->orWhere('categories.name', $category);
            });
        }

        return $query;
    }

    /**
     * Portable date bucketing.
     *
     * SQLite's strftime and MySQL's DATE_FORMAT do not share a syntax, so the
     * expression is chosen from the active driver rather than assumed.
     */
    private function bucketExpression(string $period): string
    {
        $driver = DB::connection()->getDriverName();

        return match ($driver) {
            'sqlite' => match ($period) {
                'day' => "strftime('%Y-%m-%d', orders.placed_at)",
                // %W is the ISO-ish week number; pairing it with the year keeps buckets ordered.
                'week' => "strftime('%Y-W%W', orders.placed_at)",
                default => "strftime('%Y-%m', orders.placed_at)",
            },
            'pgsql' => match ($period) {
                'day' => "to_char(orders.placed_at, 'YYYY-MM-DD')",
                'week' => "to_char(orders.placed_at, 'IYYY-\"W\"IW')",
                default => "to_char(orders.placed_at, 'YYYY-MM')",
            },
            default => match ($period) {
                'day' => "DATE_FORMAT(orders.placed_at, '%Y-%m-%d')",
                'week' => "DATE_FORMAT(orders.placed_at, '%x-W%v')",
                default => "DATE_FORMAT(orders.placed_at, '%Y-%m')",
            },
        };
    }
}

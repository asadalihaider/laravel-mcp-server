<?php

declare(strict_types=1);

namespace App\Mcp\Prompts;

use App\Mcp\Contracts\McpPrompt;
use App\Mcp\Support\PromptResult;

/**
 * A periodic trading review, driven from the aggregate tools.
 */
final class SalesReviewPrompt implements McpPrompt
{
    public function name(): string
    {
        return 'sales_review';
    }

    public function title(): string
    {
        return 'Sales review';
    }

    public function description(): string
    {
        return 'Review trading performance over a period: revenue trend, category mix, and what changed.';
    }

    /**
     * @return list<array{name: string, description: string, required: bool}>
     */
    public function arguments(): array
    {
        return [
            [
                'name' => 'from',
                'description' => 'Start of the review window as YYYY-MM-DD.',
                'required' => true,
            ],
            [
                'name' => 'to',
                'description' => 'End of the review window as YYYY-MM-DD. Defaults to today.',
                'required' => false,
            ],
            [
                'name' => 'period',
                'description' => 'Bucket size for the trend: day, week or month. Defaults to month.',
                'required' => false,
            ],
        ];
    }

    /**
     * @param  array<string, string>  $arguments
     */
    public function render(array $arguments): PromptResult
    {
        $from = $arguments['from'];
        $to = $arguments['to'] ?? 'today';
        $period = $arguments['period'] ?? 'month';

        $toArg = isset($arguments['to']) ? sprintf(', `to: "%s"`', $arguments['to']) : '';

        $result = new PromptResult(sprintf('Sales review from %s to %s, bucketed by %s.', $from, $to, $period));

        return $result->user(<<<TXT
        Review trading performance from {$from} to {$to}.

        1. Call `sales_report` with `from: "{$from}"`{$toArg}, `period: "{$period}"` and
           `by_category: true`.
        2. Call `sales_report` again for the immediately preceding window of the same length,
           so you have something to compare against. Compute the window yourself from the dates.
        3. Call `low_stock_alert` to see whether any of the strongest-selling categories are
           currently short of stock.

        Then write the review:

        - Headline: total revenue, order count and average order value, each with the change
          versus the previous window in both absolute and percentage terms.
        - The trend across buckets, calling out the best and worst {$period}s and anything that
          looks like seasonality rather than a real change in demand.
        - Category mix: which categories carry the revenue, which grew, which shrank.
        - Risks: strong categories with parts below their reorder threshold.
        - Three specific, checkable actions. No generic advice.

        Quote the actual figures from the tool results. If a comparison is not possible because
        there is no data for the earlier window, say so instead of estimating.
        TXT);
    }
}

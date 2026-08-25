<?php

declare(strict_types=1);

namespace App\Mcp\Prompts;

use App\Mcp\Contracts\McpPrompt;
use App\Mcp\Support\PromptResult;

/**
 * Turns "what should we reorder" into a repeatable procedure the model follows,
 * naming the exact tools and the order to call them in.
 */
final class RestockAnalysisPrompt implements McpPrompt
{
    public function name(): string
    {
        return 'restock_analysis';
    }

    public function title(): string
    {
        return 'Restock analysis';
    }

    public function description(): string
    {
        return 'Work out what to reorder: which parts are short, how fast they sell, and what a sensible purchase order looks like.';
    }

    /**
     * @return list<array{name: string, description: string, required: bool}>
     */
    public function arguments(): array
    {
        return [
            [
                'name' => 'category',
                'description' => 'Restrict the analysis to one category slug or name. Omit to cover the whole catalog.',
                'required' => false,
            ],
            [
                'name' => 'horizon_days',
                'description' => 'How many days of cover the purchase order should buy. Defaults to 60.',
                'required' => false,
            ],
        ];
    }

    /**
     * @param  array<string, string>  $arguments
     */
    public function render(array $arguments): PromptResult
    {
        $category = $arguments['category'] ?? null;
        $horizon = $arguments['horizon_days'] ?? '60';

        $scope = $category !== null
            ? sprintf('the "%s" category', $category)
            : 'the whole catalog';

        $categoryArg = $category !== null
            ? sprintf(' `category: "%s"` and', $category)
            : '';

        $result = new PromptResult(sprintf('Restock analysis for %s over a %s-day horizon.', $scope, $horizon));

        return $result->user(<<<TXT
        You are helping a marine engine spare-parts business decide what to reorder for {$scope}.

        Work through this in order:

        1. Call `low_stock_alert` with{$categoryArg} `velocity_days: 90` to get the parts at or
           below their reorder threshold, together with their sales velocity and days of cover.
        2. Call `sales_report` with `period: "month"` and `by_category: true` for the last twelve
           months, so you can see whether demand for the affected categories is rising or falling.
           A part that is short but in a shrinking category should not be over-ordered.
        3. For any part where the numbers look surprising — no recent sales but a large shortfall,
           or very high velocity — call `get_product` on its SKU to check the detail before you
           recommend anything.

        Then produce:

        - A table of recommended purchase quantities. For each part give the SKU, the current
          stock, the units sold per day, the days of cover remaining, the quantity to order to
          reach {$horizon} days of cover, and the estimated cost at the part's unit cost.
        - A total estimated spend.
        - A short "order these first" list: parts that are already at zero stock and still
          selling, because those are costing sales today.
        - Any part you would deliberately NOT reorder, with one sentence explaining why.

        Be explicit about your arithmetic for the recommended quantities. Do not adjust any
        stock levels yourself — this is a recommendation, and stock changes need a human.
        TXT);
    }
}

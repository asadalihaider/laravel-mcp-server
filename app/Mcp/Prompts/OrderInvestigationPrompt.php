<?php

declare(strict_types=1);

namespace App\Mcp\Prompts;

use App\Mcp\Contracts\McpPrompt;
use App\Mcp\Support\PromptResult;

/**
 * The support-desk workflow: one order reference in, a full picture of the order
 * and the customer behind it out.
 */
final class OrderInvestigationPrompt implements McpPrompt
{
    public function name(): string
    {
        return 'order_investigation';
    }

    public function title(): string
    {
        return 'Investigate an order';
    }

    public function description(): string
    {
        return 'Pull together everything known about one order and the customer who placed it, ready to answer a support query.';
    }

    /**
     * @return list<array{name: string, description: string, required: bool}>
     */
    public function arguments(): array
    {
        return [
            [
                'name' => 'reference',
                'description' => 'The order reference to investigate, e.g. "SO-2025-00042".',
                'required' => true,
            ],
            [
                'name' => 'question',
                'description' => 'What the customer actually asked, if you have it. Shapes what the summary emphasises.',
                'required' => false,
            ],
        ];
    }

    /**
     * @param  array<string, string>  $arguments
     */
    public function render(array $arguments): PromptResult
    {
        $reference = $arguments['reference'];
        $question = $arguments['question'] ?? null;

        $questionBlock = $question !== null
            ? "\nThe customer's actual question was:\n\n    {$question}\n\nMake sure your summary answers it directly."
            : '';

        $result = new PromptResult(sprintf('Support investigation for order %s.', $reference));

        return $result->user(<<<TXT
        Investigate order {$reference} for a customer support enquiry.

        1. Call `get_order` with `reference: "{$reference}"` to get the line items, totals and
           current status.
        2. Call `get_customer` with the email address on that order to see their history: how
           long they have been a customer, how many orders they have placed, whether anything
           has been cancelled or refunded before.
        3. For any line item where availability might matter — a back-ordered part, or one the
           customer is asking about — call `get_product` on its SKU to check current stock.
        {$questionBlock}
        Then write a summary for the person answering the ticket:

        - One line stating what the order is, its status, and when it was placed.
        - The line items, with anything currently out of stock clearly flagged.
        - Relevant customer context: are they a long-standing account, a first-time buyer, or
          someone with a history of returns?
        - A recommended reply, in a tone suitable for a trade customer: factual, no filler.

        If anything in the data looks inconsistent, say so plainly rather than smoothing over it.
        TXT);
    }
}

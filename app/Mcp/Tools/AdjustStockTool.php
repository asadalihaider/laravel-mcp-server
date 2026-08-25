<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Support\ToolContext;
use App\Mcp\Support\ToolResult;
use App\Models\Product;
use App\Models\StockAdjustment;
use Illuminate\Support\Facades\DB;

/**
 * The only tool in this server that writes.
 *
 * Four independent guards stand between a model and the products table:
 *
 *  1. `MCP_ALLOW_WRITES` must be true. The gate is enforced centrally in McpServer
 *     before the tool is even constructed with arguments, so it cannot be forgotten.
 *  2. `confirm` must be exactly true, and the schema will not accept anything else.
 *     This forces a deliberate second step rather than a plausible-looking single call.
 *  3. The adjustment runs inside a transaction with a locked row, so concurrent
 *     adjustments cannot interleave and lose an update.
 *  4. Every accepted mutation is written to `stock_adjustments` with the before and
 *     after levels, the reason, the transport and the session id.
 */
final class AdjustStockTool extends AbstractTool
{
    public function name(): string
    {
        return 'adjust_stock';
    }

    public function title(): string
    {
        return 'Adjust stock level';
    }

    public function description(): string
    {
        return <<<'TXT'
        DESTRUCTIVE — WRITES TO THE DATABASE. Adjust the stock level of one part by a
        relative delta (positive for a goods-in receipt, negative for a correction or
        shrinkage) and record the change in the stock audit log.

        This tool is disabled unless the server was started with MCP_ALLOW_WRITES=true.
        It always requires `confirm: true`; call it without confirmation only after the
        user has explicitly approved the exact SKU, delta and reason.

        Stock is never allowed to go negative: an adjustment that would take it below
        zero is rejected and nothing is written.
        TXT;
    }

    /**
     * @return array<string, mixed>
     */
    public function annotations(): array
    {
        return [
            'title' => $this->title(),
            'readOnlyHint' => false,
            'destructiveHint' => true,
            // Re-sending the same delta applies it twice; it is not idempotent.
            'idempotentHint' => false,
            'openWorldHint' => false,
        ];
    }

    public function isDestructive(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'sku' => [
                    'type' => 'string',
                    'description' => 'SKU of the part to adjust, e.g. "FIL-1001".',
                    'minLength' => 2,
                    'maxLength' => 64,
                ],
                'delta' => [
                    'type' => 'integer',
                    'description' => 'Relative change in units. Positive adds stock, negative removes it. Must not be zero.',
                    'minimum' => -100000,
                    'maximum' => 100000,
                ],
                'reason' => [
                    'type' => 'string',
                    'description' => 'Why the stock is being adjusted, e.g. "Goods-in PO-4471" or "Cycle count correction".',
                    'minLength' => 3,
                    'maxLength' => 200,
                ],
                'confirm' => [
                    'type' => 'boolean',
                    'description' => 'Must be exactly true. A safety interlock: the user has to approve this change explicitly.',
                    'const' => true,
                ],
            ],
            'required' => ['sku', 'delta', 'reason', 'confirm'],
            'additionalProperties' => false,
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    public function handle(array $arguments, ToolContext $context): ToolResult
    {
        // Belt and braces: the schema already enforces const true, but this tool is
        // the one place where a mistake is expensive, so it is checked again here.
        if (($arguments['confirm'] ?? false) !== true) {
            return ToolResult::error('Refused: adjust_stock requires "confirm": true.');
        }

        $delta = (int) $arguments['delta'];

        if ($delta === 0) {
            return ToolResult::error('Refused: "delta" must not be zero — there is nothing to adjust.');
        }

        $sku = mb_strtolower(trim((string) $arguments['sku']));
        $reason = trim((string) $arguments['reason']);

        $outcome = DB::transaction(function () use ($sku, $delta, $reason, $context): array {
            /** @var Product|null $product */
            $product = Product::query()
                ->whereRaw('lower(sku) = ?', [$sku])
                ->lockForUpdate()
                ->first();

            if ($product === null) {
                return ['status' => 'not_found'];
            }

            $before = $product->stock_on_hand;
            $after = $before + $delta;

            if ($after < 0) {
                return ['status' => 'would_go_negative', 'product' => $product, 'before' => $before, 'after' => $after];
            }

            $product->stock_on_hand = $after;
            $product->save();

            $adjustment = StockAdjustment::query()->create([
                'product_id' => $product->id,
                'delta' => $delta,
                'stock_before' => $before,
                'stock_after' => $after,
                'reason' => $reason,
                'source' => $context->transport,
                'actor' => $context->actor(),
                'session_id' => $context->sessionId,
            ]);

            return [
                'status' => 'applied',
                'product' => $product,
                'before' => $before,
                'after' => $after,
                'adjustment' => $adjustment,
            ];
        });

        return match ($outcome['status']) {
            'not_found' => ToolResult::error(sprintf(
                'No product found with SKU "%s". Nothing was changed.',
                (string) $arguments['sku'],
            )),
            'would_go_negative' => ToolResult::error(sprintf(
                'Refused: %s has %d in stock, so a delta of %d would leave %d. Nothing was changed.',
                $outcome['product']->sku,
                $outcome['before'],
                $delta,
                $outcome['after'],
            )),
            default => $this->applied($outcome, $delta, $reason),
        };
    }

    /**
     * @param  array<string, mixed>  $outcome
     */
    private function applied(array $outcome, int $delta, string $reason): ToolResult
    {
        /** @var Product $product */
        $product = $outcome['product'];
        /** @var StockAdjustment $adjustment */
        $adjustment = $outcome['adjustment'];

        $payload = [
            'applied' => true,
            'product' => [
                'id' => $product->id,
                'sku' => $product->sku,
                'name' => $product->name,
            ],
            'delta' => $delta,
            'stock_before' => $outcome['before'],
            'stock_after' => $outcome['after'],
            'reorder_threshold' => $product->reorder_threshold,
            'below_threshold' => $product->isBelowReorderThreshold(),
            'reason' => $reason,
            'audit' => [
                'id' => $adjustment->id,
                'recorded_at' => $adjustment->created_at?->toIso8601String(),
                'actor' => $adjustment->actor,
                'session_id' => $adjustment->session_id,
            ],
        ];

        $summary = sprintf(
            'Stock for %s (%s) changed by %+d: %d -> %d. Audit record #%d written.',
            $product->name,
            $product->sku,
            $delta,
            $outcome['before'],
            $outcome['after'],
            $adjustment->id,
        );

        return ToolResult::structured($payload, $summary);
    }
}

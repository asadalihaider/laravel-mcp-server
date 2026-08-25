<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\StockAdjustment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\SpeaksMcp;
use Tests\TestCase;

/**
 * The write path is the part of this server that can actually damage something,
 * so it gets its own test class: gate closed, gate open, and every refusal in
 * between.
 */
final class AdjustStockGuardTest extends TestCase
{
    use RefreshDatabase;
    use SpeaksMcp;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $category = Category::factory()->create(['slug' => 'filters', 'name' => 'Filters']);

        $this->product = Product::factory()->for($category)->create([
            'sku' => 'FIL-1001',
            'name' => 'Fuel Filter Element',
            'stock_on_hand' => 10,
            'reorder_threshold' => 4,
        ]);
    }

    private function allowWrites(bool $allowed): void
    {
        config(['mcp.allow_writes' => $allowed]);
    }

    // ------------------------------------------------------------- gate closed

    #[Test]
    public function it_refuses_to_write_when_writes_are_disabled(): void
    {
        $this->allowWrites(false);
        $this->initialize();

        $message = $this->toolError('adjust_stock', [
            'sku' => 'FIL-1001',
            'delta' => 5,
            'reason' => 'Goods-in PO-1',
            'confirm' => true,
        ]);

        $this->assertStringContainsString('running read-only', $message);
        $this->assertStringContainsString('MCP_ALLOW_WRITES', $message);

        $this->assertSame(10, $this->product->fresh()->stock_on_hand, 'Stock must be untouched.');
        $this->assertSame(0, StockAdjustment::query()->count(), 'No audit row may be written.');
    }

    #[Test]
    public function the_tool_is_still_advertised_while_writes_are_disabled(): void
    {
        $this->allowWrites(false);
        $this->initialize();

        $tools = collect($this->rpc('tools/list')['result']['tools'])->keyBy('name');

        // The model needs to be able to see the tool in order to explain why it
        // cannot use it, so it stays listed and stays clearly marked.
        $this->assertArrayHasKey('adjust_stock', $tools);
        $this->assertTrue($tools['adjust_stock']['annotations']['destructiveHint']);
        $this->assertFalse($tools['adjust_stock']['annotations']['readOnlyHint']);
        $this->assertFalse($tools['adjust_stock']['annotations']['idempotentHint']);
        $this->assertStringContainsString('DESTRUCTIVE', $tools['adjust_stock']['description']);
    }

    // --------------------------------------------------------------- gate open

    #[Test]
    public function it_applies_the_adjustment_and_writes_an_audit_row_when_writes_are_allowed(): void
    {
        $this->allowWrites(true);
        $this->initialize();

        $data = $this->toolData('adjust_stock', [
            'sku' => 'FIL-1001',
            'delta' => 12,
            'reason' => 'Goods-in PO-4471',
            'confirm' => true,
        ]);

        $this->assertTrue($data['applied']);
        $this->assertSame(10, $data['stock_before']);
        $this->assertSame(22, $data['stock_after']);
        $this->assertSame(22, $this->product->fresh()->stock_on_hand);

        $audit = StockAdjustment::query()->sole();
        $this->assertSame($this->product->id, $audit->product_id);
        $this->assertSame(12, $audit->delta);
        $this->assertSame(10, $audit->stock_before);
        $this->assertSame(22, $audit->stock_after);
        $this->assertSame('Goods-in PO-4471', $audit->reason);
        $this->assertSame('stdio', $audit->source);
        $this->assertSame('test-session', $audit->session_id);
        $this->assertStringContainsString('phpunit', (string) $audit->actor);
    }

    #[Test]
    public function a_negative_delta_removes_stock(): void
    {
        $this->allowWrites(true);
        $this->initialize();

        $data = $this->toolData('adjust_stock', [
            'sku' => 'FIL-1001',
            'delta' => -4,
            'reason' => 'Cycle count correction',
            'confirm' => true,
        ]);

        $this->assertSame(6, $data['stock_after']);
        $this->assertSame(6, $this->product->fresh()->stock_on_hand);
        $this->assertFalse($data['below_threshold']);
    }

    #[Test]
    public function it_reports_when_an_adjustment_drops_the_part_below_its_threshold(): void
    {
        $this->allowWrites(true);
        $this->initialize();

        $data = $this->toolData('adjust_stock', [
            'sku' => 'FIL-1001',
            'delta' => -7,
            'reason' => 'Damaged in transit',
            'confirm' => true,
        ]);

        $this->assertSame(3, $data['stock_after']);
        $this->assertTrue($data['below_threshold']);
    }

    // --------------------------------------------------------------- refusals

    #[Test]
    public function it_refuses_an_adjustment_that_would_make_stock_negative(): void
    {
        $this->allowWrites(true);
        $this->initialize();

        $message = $this->toolError('adjust_stock', [
            'sku' => 'FIL-1001',
            'delta' => -11,
            'reason' => 'Over-issue',
            'confirm' => true,
        ]);

        $this->assertStringContainsString('would leave -1', $message);
        $this->assertStringContainsString('Nothing was changed', $message);
        $this->assertSame(10, $this->product->fresh()->stock_on_hand);
        $this->assertSame(0, StockAdjustment::query()->count());
    }

    #[Test]
    public function it_refuses_a_zero_delta(): void
    {
        $this->allowWrites(true);
        $this->initialize();

        $message = $this->toolError('adjust_stock', [
            'sku' => 'FIL-1001',
            'delta' => 0,
            'reason' => 'Pointless',
            'confirm' => true,
        ]);

        $this->assertStringContainsString('must not be zero', $message);
        $this->assertSame(0, StockAdjustment::query()->count());
    }

    #[Test]
    public function it_refuses_an_unknown_sku_without_writing_anything(): void
    {
        $this->allowWrites(true);
        $this->initialize();

        $message = $this->toolError('adjust_stock', [
            'sku' => 'NOPE-0001',
            'delta' => 5,
            'reason' => 'Goods-in',
            'confirm' => true,
        ]);

        $this->assertStringContainsString('No product found with SKU "NOPE-0001"', $message);
        $this->assertSame(0, StockAdjustment::query()->count());
    }

    #[Test]
    public function confirm_must_be_present_and_true(): void
    {
        $this->allowWrites(true);
        $this->initialize();

        $missing = $this->callTool('adjust_stock', [
            'sku' => 'FIL-1001',
            'delta' => 5,
            'reason' => 'Goods-in',
        ]);

        $this->assertSame(-32602, $missing['error']['code']);
        $this->assertStringContainsString('missing required property "confirm"', $missing['error']['data']['errors'][0]);

        $false = $this->callTool('adjust_stock', [
            'sku' => 'FIL-1001',
            'delta' => 5,
            'reason' => 'Goods-in',
            'confirm' => false,
        ]);

        $this->assertSame(-32602, $false['error']['code']);
        $this->assertStringContainsString('confirm: must be true', $false['error']['data']['errors'][0]);

        $this->assertSame(10, $this->product->fresh()->stock_on_hand);
        $this->assertSame(0, StockAdjustment::query()->count());
    }

    #[Test]
    public function a_reason_is_mandatory_and_must_be_meaningful(): void
    {
        $this->allowWrites(true);
        $this->initialize();

        $response = $this->callTool('adjust_stock', [
            'sku' => 'FIL-1001',
            'delta' => 5,
            'reason' => 'x',
            'confirm' => true,
        ]);

        $this->assertSame(-32602, $response['error']['code']);
        $this->assertStringContainsString('at least 3 characters', $response['error']['data']['errors'][0]);
    }

    #[Test]
    public function successive_adjustments_are_each_audited(): void
    {
        $this->allowWrites(true);
        $this->initialize();

        foreach ([5, -3, 8] as $delta) {
            $this->toolData('adjust_stock', [
                'sku' => 'FIL-1001',
                'delta' => $delta,
                'reason' => 'Adjustment '.$delta,
                'confirm' => true,
            ]);
        }

        $this->assertSame(20, $this->product->fresh()->stock_on_hand);
        $this->assertSame(3, StockAdjustment::query()->count());

        // The audit trail must be a continuous chain: each row's "before" is the
        // previous row's "after".
        $rows = StockAdjustment::query()->orderBy('id')->get();

        $this->assertSame(10, $rows[0]->stock_before);
        $this->assertSame($rows[0]->stock_after, $rows[1]->stock_before);
        $this->assertSame($rows[1]->stock_after, $rows[2]->stock_before);
        $this->assertSame(20, $rows[2]->stock_after);
    }
}

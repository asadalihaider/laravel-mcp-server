<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Mcp\Schema\SchemaValidator;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\OrderStatus;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\SpeaksMcp;
use Tests\TestCase;

final class ToolsTest extends TestCase
{
    use RefreshDatabase;
    use SpeaksMcp;

    private Category $impellers;

    private Category $anodes;

    private Product $impeller;

    private Product $anode;

    private Product $lowStock;

    private Customer $customer;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedStore();
        $this->initialize();
    }

    private function seedStore(): void
    {
        $this->impellers = Category::factory()->create(['slug' => 'impellers', 'name' => 'Impellers & Water Pumps']);
        $this->anodes = Category::factory()->create(['slug' => 'anodes', 'name' => 'Anodes']);

        $this->impeller = Product::factory()->for($this->impellers)->create([
            'sku' => 'IMP-1001',
            'name' => 'Raw Water Impeller 9-45500',
            'brand' => 'Johnson',
            'description' => 'Neoprene impeller for Johnson pumps.',
            'price_cents' => 3195,
            'cost_cents' => 1420,
            'stock_on_hand' => 42,
            'reorder_threshold' => 10,
        ]);

        $this->anode = Product::factory()->for($this->anodes)->create([
            'sku' => 'ANO-1001',
            'name' => 'Shaft Anode 30mm Zinc',
            'brand' => 'MG Duff',
            'description' => 'Two-piece zinc shaft anode.',
            'price_cents' => 3450,
            'cost_cents' => 1560,
            'stock_on_hand' => 0,
            'reorder_threshold' => 10,
        ]);

        $this->lowStock = Product::factory()->for($this->anodes)->create([
            'sku' => 'ANO-1002',
            'name' => 'Hull Anode Teardrop',
            'price_cents' => 8950,
            'cost_cents' => 4290,
            'stock_on_hand' => 3,
            'reorder_threshold' => 6,
        ]);

        Product::factory()->for($this->impellers)->discontinued()->create([
            'sku' => 'IMP-9999',
            'name' => 'Discontinued Impeller Kit',
            'stock_on_hand' => 5,
            'reorder_threshold' => 1,
        ]);

        $this->customer = Customer::factory()->create([
            'name' => 'Nadia Voss',
            'email' => 'nadia@example.test',
        ]);

        $this->order = Order::factory()->for($this->customer)->create([
            'reference' => 'SO-2025-00001',
            'status' => OrderStatus::Delivered,
            'placed_at' => Carbon::now()->subDays(20),
        ]);

        OrderLine::factory()->for($this->order)->forProduct($this->impeller, 4)->create();
        OrderLine::factory()->for($this->order)->forProduct($this->anode, 2)->create();

        $this->order->recalculateTotals(895);
        $this->order->save();

        // A second, older order in a non-revenue status: it must be excluded from
        // every aggregate but still be visible to list_orders.
        $cancelled = Order::factory()->for($this->customer)->create([
            'reference' => 'SO-2024-00099',
            'status' => OrderStatus::Cancelled,
            'placed_at' => Carbon::now()->subMonths(8),
        ]);

        OrderLine::factory()->for($cancelled)->forProduct($this->impeller, 100)->create();
        $cancelled->recalculateTotals();
        $cancelled->save();
    }

    // ------------------------------------------------------------ search_products

    #[Test]
    public function search_products_matches_on_name_sku_brand_and_description(): void
    {
        foreach (['impeller', 'IMP-1001', 'Johnson', 'Neoprene'] as $needle) {
            $data = $this->toolData('search_products', ['query' => $needle]);

            $this->assertSame(
                ['IMP-1001'],
                array_column($data['products'], 'sku'),
                sprintf('Searching for "%s" should find the impeller.', $needle),
            );
        }
    }

    #[Test]
    public function search_products_excludes_discontinued_parts_by_default(): void
    {
        $active = $this->toolData('search_products', ['query' => 'impeller']);
        $this->assertNotContains('IMP-9999', array_column($active['products'], 'sku'));

        $all = $this->toolData('search_products', ['query' => 'impeller', 'include_inactive' => true]);
        $this->assertContains('IMP-9999', array_column($all['products'], 'sku'));
    }

    #[Test]
    public function search_products_filters_by_stock_category_and_price(): void
    {
        $inStock = $this->toolData('search_products', ['in_stock' => true]);
        $this->assertNotContains('ANO-1001', array_column($inStock['products'], 'sku'));

        $outOfStock = $this->toolData('search_products', ['in_stock' => false]);
        $this->assertSame(['ANO-1001'], array_column($outOfStock['products'], 'sku'));

        $byCategory = $this->toolData('search_products', ['category' => 'anodes']);
        $this->assertEqualsCanonicalizing(
            ['ANO-1001', 'ANO-1002'],
            array_column($byCategory['products'], 'sku'),
        );

        $byPrice = $this->toolData('search_products', ['min_price_cents' => 5000]);
        $this->assertSame(['ANO-1002'], array_column($byPrice['products'], 'sku'));
    }

    #[Test]
    public function search_products_paginates(): void
    {
        $page1 = $this->toolData('search_products', ['per_page' => 1, 'page' => 1, 'sort' => 'name']);
        $page2 = $this->toolData('search_products', ['per_page' => 1, 'page' => 2, 'sort' => 'name']);

        $this->assertSame(3, $page1['pagination']['total']);
        $this->assertSame(3, $page1['pagination']['total_pages']);
        $this->assertTrue($page1['pagination']['has_more']);
        $this->assertCount(1, $page1['products']);
        $this->assertNotSame($page1['products'][0]['sku'], $page2['products'][0]['sku']);
    }

    #[Test]
    public function search_products_reports_an_unknown_category_as_a_tool_error(): void
    {
        $message = $this->toolError('search_products', ['category' => 'submarines']);

        $this->assertStringContainsString('No category matches "submarines"', $message);
        $this->assertStringContainsString('anodes', $message);
    }

    #[Test]
    public function search_products_rejects_an_inverted_price_band(): void
    {
        $message = $this->toolError('search_products', ['min_price_cents' => 9000, 'max_price_cents' => 100]);

        $this->assertStringContainsString('min_price_cents must be less than or equal to max_price_cents', $message);
    }

    // --------------------------------------------------------------- get_product

    #[Test]
    public function get_product_finds_a_part_by_sku_case_insensitively(): void
    {
        $data = $this->toolData('get_product', ['sku' => 'imp-1001']);

        $this->assertSame('IMP-1001', $data['sku']);
        $this->assertSame('Impellers & Water Pumps', $data['category']['name']);
        $this->assertSame(3195, $data['price']['cents']);
        $this->assertSame(1775, $data['margin']['cents']);
        $this->assertSame(4, $data['units_sold_last_90_days'], 'The cancelled order must not count.');
    }

    #[Test]
    public function get_product_finds_a_part_by_id(): void
    {
        $data = $this->toolData('get_product', ['id' => $this->anode->id]);

        $this->assertSame('ANO-1001', $data['sku']);
        $this->assertFalse($data['stock']['in_stock']);
    }

    #[Test]
    public function get_product_requires_exactly_one_identifier(): void
    {
        $neither = $this->callTool('get_product', []);
        $this->assertSame(-32602, $neither['error']['code']);
        $this->assertStringContainsString('exactly one of: id, sku', $neither['error']['data']['errors'][0]);

        $both = $this->callTool('get_product', ['id' => 1, 'sku' => 'IMP-1001']);
        $this->assertSame(-32602, $both['error']['code']);
    }

    #[Test]
    public function get_product_returns_a_tool_error_for_an_unknown_sku(): void
    {
        $this->assertStringContainsString(
            'No product found for sku "NOPE-1"',
            $this->toolError('get_product', ['sku' => 'NOPE-1']),
        );
    }

    // --------------------------------------------------------------- list_orders

    #[Test]
    public function list_orders_filters_by_status_customer_and_date(): void
    {
        $all = $this->toolData('list_orders');
        $this->assertSame(2, $all['pagination']['total']);

        $delivered = $this->toolData('list_orders', ['status' => 'delivered']);
        $this->assertSame(['SO-2025-00001'], array_column($delivered['orders'], 'reference'));

        $byEmail = $this->toolData('list_orders', ['customer_email' => 'NADIA@example.test']);
        $this->assertSame(2, $byEmail['pagination']['total']);

        $recent = $this->toolData('list_orders', [
            'from' => Carbon::now()->subDays(30)->toDateString(),
        ]);
        $this->assertSame(['SO-2025-00001'], array_column($recent['orders'], 'reference'));
    }

    #[Test]
    public function list_orders_rejects_an_inverted_date_range(): void
    {
        $message = $this->toolError('list_orders', ['from' => '2025-06-01', 'to' => '2025-01-01']);

        $this->assertStringContainsString('is after the "to" date', $message);
    }

    #[Test]
    public function list_orders_rejects_an_unknown_status_at_the_schema_level(): void
    {
        $response = $this->callTool('list_orders', ['status' => 'exploded']);

        $this->assertSame(-32602, $response['error']['code']);
        $this->assertStringContainsString('must be one of', $response['error']['data']['errors'][0]);
    }

    #[Test]
    public function list_orders_reports_an_unknown_customer_email_as_a_tool_error(): void
    {
        $this->assertStringContainsString(
            'No customer found with email "ghost@example.test"',
            $this->toolError('list_orders', ['customer_email' => 'ghost@example.test']),
        );
    }

    // ----------------------------------------------------------------- get_order

    #[Test]
    public function get_order_returns_lines_and_totals_that_add_up(): void
    {
        $data = $this->toolData('get_order', ['reference' => 'SO-2025-00001']);

        $this->assertSame('delivered', $data['status']);
        $this->assertSame('Nadia Voss', $data['customer']['name']);
        $this->assertCount(2, $data['lines']);
        $this->assertSame(6, $data['unit_count']);

        $expectedSubtotal = (4 * 3195) + (2 * 3450);
        $this->assertSame($expectedSubtotal, $data['totals']['subtotal']['cents']);
        $this->assertSame(895, $data['totals']['shipping']['cents']);
        $this->assertSame(
            $data['totals']['subtotal']['cents'] + $data['totals']['shipping']['cents'] + $data['totals']['tax']['cents'],
            $data['totals']['total']['cents'],
        );
    }

    #[Test]
    public function get_order_returns_a_tool_error_for_an_unknown_reference(): void
    {
        $this->assertStringContainsString(
            'No order found for reference "SO-NOPE"',
            $this->toolError('get_order', ['reference' => 'SO-NOPE']),
        );
    }

    // -------------------------------------------------------------- get_customer

    #[Test]
    public function get_customer_summarises_order_history(): void
    {
        $data = $this->toolData('get_customer', ['email' => 'nadia@example.test']);

        $this->assertSame('Nadia Voss', $data['name']);
        $this->assertSame(2, $data['order_summary']['orders_total']);
        $this->assertSame(1, $data['order_summary']['orders_revenue_bearing']);
        $this->assertSame(
            $this->order->total_cents,
            $data['order_summary']['lifetime_value']['cents'],
            'Cancelled orders must not count towards lifetime value.',
        );
        $this->assertSame(
            $data['order_summary']['lifetime_value']['cents'],
            $data['order_summary']['average_order_value']['cents'],
        );
        $this->assertSame(['IMP-1001', 'ANO-1001'], array_column($data['top_parts'], 'sku'));
    }

    #[Test]
    public function get_customer_honours_the_recent_orders_limit(): void
    {
        $data = $this->toolData('get_customer', ['id' => $this->customer->id, 'recent_orders' => 1]);

        $this->assertCount(1, $data['recent_orders']);
        $this->assertSame('SO-2025-00001', $data['recent_orders'][0]['reference']);
    }

    // -------------------------------------------------------------- sales_report

    #[Test]
    public function sales_report_counts_only_revenue_bearing_orders(): void
    {
        $data = $this->toolData('sales_report', ['period' => 'month']);

        $expected = (4 * 3195) + (2 * 3450);

        $this->assertSame(1, $data['totals']['orders']);
        $this->assertSame(6, $data['totals']['units']);
        $this->assertSame($expected, $data['totals']['revenue']['cents']);
        $this->assertSame(OrderStatus::revenueBearing(), $data['window']['counted_statuses']);
    }

    #[Test]
    #[DataProvider('reportPeriods')]
    public function sales_report_buckets_by_the_requested_period(string $period): void
    {
        $data = $this->toolData('sales_report', ['period' => $period]);

        $this->assertSame($period, $data['window']['period']);
        $this->assertCount(1, $data['series']);
        $this->assertNotSame('', $data['series'][0]['period']);
    }

    /** @return array<string, array{0: string}> */
    public static function reportPeriods(): array
    {
        return ['day' => ['day'], 'week' => ['week'], 'month' => ['month']];
    }

    #[Test]
    public function sales_report_can_break_down_by_category(): void
    {
        $data = $this->toolData('sales_report', ['by_category' => true]);

        $byCategory = collect($data['by_category'])->keyBy('category');

        $this->assertSame(4 * 3195, $byCategory['Impellers & Water Pumps']['revenue']['cents']);
        $this->assertSame(2 * 3450, $byCategory['Anodes']['revenue']['cents']);
    }

    #[Test]
    public function sales_report_returns_an_empty_series_for_a_window_with_no_sales(): void
    {
        $data = $this->toolData('sales_report', ['from' => '2000-01-01', 'to' => '2000-12-31']);

        $this->assertSame([], $data['series']);
        $this->assertSame(0, $data['totals']['orders']);
        $this->assertSame(0, $data['totals']['revenue']['cents']);
    }

    #[Test]
    public function sales_report_rejects_an_unknown_period(): void
    {
        $response = $this->callTool('sales_report', ['period' => 'fortnight']);

        $this->assertSame(-32602, $response['error']['code']);
    }

    // ---------------------------------------------------------- low_stock_alert

    #[Test]
    public function low_stock_alert_lists_parts_at_or_below_threshold_worst_first(): void
    {
        $data = $this->toolData('low_stock_alert');

        $skus = array_column($data['products'], 'sku');

        $this->assertSame(['ANO-1001', 'ANO-1002'], $skus, 'Out-of-stock parts come first.');
        $this->assertSame(2, $data['total_below_threshold']);
        $this->assertSame(1, $data['out_of_stock']);
        $this->assertNotContains('IMP-1001', $skus, 'A well-stocked part must not appear.');
        $this->assertNotContains('IMP-9999', $skus, 'Discontinued parts are excluded by default.');
    }

    #[Test]
    public function low_stock_alert_reports_velocity_and_days_of_cover(): void
    {
        $data = $this->toolData('low_stock_alert', ['velocity_days' => 90]);

        $anode = collect($data['products'])->firstWhere('sku', 'ANO-1001');

        $this->assertSame(2, $anode['units_sold_in_window']);
        $this->assertSame(10, $anode['shortfall']);
        // Zero stock cannot last any number of days, however slowly it sells.
        $this->assertEqualsWithDelta(0, $anode['days_of_cover'], 0.001);
    }

    #[Test]
    public function low_stock_alert_can_be_scoped_to_a_category(): void
    {
        $data = $this->toolData('low_stock_alert', ['category' => 'Impellers & Water Pumps']);

        $this->assertSame([], $data['products']);
        $this->assertSame(0, $data['total_below_threshold']);
    }

    // ------------------------------------------------------------------ generic

    #[Test]
    public function every_tool_advertises_a_schema_this_server_can_actually_enforce(): void
    {
        $validator = app(SchemaValidator::class);
        $tools = $this->rpc('tools/list')['result']['tools'];

        $this->assertCount(8, $tools);

        foreach ($tools as $tool) {
            $this->assertSame('object', $tool['inputSchema']['type'], $tool['name']);
            $this->assertFalse(
                $tool['inputSchema']['additionalProperties'],
                sprintf('%s should reject unknown arguments.', $tool['name']),
            );
            $this->assertSame(
                [],
                $validator->unsupportedKeywords($tool['inputSchema']),
                sprintf('%s uses schema keywords the validator does not implement.', $tool['name']),
            );
            $this->assertNotEmpty($tool['description'], $tool['name']);
            $this->assertArrayHasKey('readOnlyHint', $tool['annotations'], $tool['name']);
        }
    }

    #[Test]
    public function unknown_arguments_are_rejected(): void
    {
        $response = $this->callTool('search_products', ['quary' => 'typo']);

        $this->assertSame(-32602, $response['error']['code']);
        $this->assertStringContainsString('unknown property "quary"', $response['error']['data']['errors'][0]);
    }

    #[Test]
    public function calling_an_unknown_tool_is_an_invalid_params_error(): void
    {
        $response = $this->callTool('teleport');

        $this->assertSame(-32602, $response['error']['code']);
        $this->assertStringContainsString('Unknown tool "teleport"', $response['error']['data']['detail']);
    }

    #[Test]
    public function arguments_must_be_an_object(): void
    {
        $response = $this->rpc('tools/call', ['name' => 'search_products', 'arguments' => ['a', 'b']]);

        $this->assertSame(-32602, $response['error']['code']);
        $this->assertStringContainsString('must be an object', $response['error']['data']['detail']);
    }
}

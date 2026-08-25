<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\OrderStatus;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\SpeaksMcp;
use Tests\TestCase;

final class ResourcesAndPromptsTest extends TestCase
{
    use RefreshDatabase;
    use SpeaksMcp;

    protected function setUp(): void
    {
        parent::setUp();

        $category = Category::factory()->create(['slug' => 'filters', 'name' => 'Filters']);

        $product = Product::factory()->for($category)->create([
            'sku' => 'FIL-1001',
            'stock_on_hand' => 2,
            'reorder_threshold' => 5,
        ]);

        $customer = Customer::factory()->create(['name' => 'Ada Marine', 'email' => 'ada@example.test']);

        $order = Order::factory()->for($customer)->create([
            'reference' => 'SO-2025-00042',
            'status' => OrderStatus::Delivered,
        ]);

        OrderLine::factory()->for($order)->forProduct($product, 2)->create();
        $order->recalculateTotals();
        $order->save();

        $this->initialize();
    }

    // -------------------------------------------------------------- resources

    #[Test]
    public function resources_list_returns_every_resource_with_a_mime_type(): void
    {
        $resources = collect($this->rpc('resources/list')['result']['resources'])->keyBy('uri');

        $this->assertSame(
            ['store://catalog/categories', 'store://orders/recent', 'store://schema'],
            $resources->keys()->all(),
        );

        foreach ($resources as $resource) {
            $this->assertNotEmpty($resource['name']);
            $this->assertNotEmpty($resource['title']);
            $this->assertNotEmpty($resource['description']);
            $this->assertNotEmpty($resource['mimeType']);
        }

        $this->assertSame('application/json', $resources['store://catalog/categories']['mimeType']);
        $this->assertSame('text/markdown', $resources['store://schema']['mimeType']);
    }

    #[Test]
    public function the_categories_resource_returns_valid_json_with_stock_health(): void
    {
        $contents = $this->rpc('resources/read', ['uri' => 'store://catalog/categories'])['result']['contents'][0];

        $this->assertSame('store://catalog/categories', $contents['uri']);
        $this->assertSame('application/json', $contents['mimeType']);

        $decoded = json_decode($contents['text'], true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(1, $decoded['count']);
        $this->assertSame('filters', $decoded['categories'][0]['slug']);
        $this->assertSame(1, $decoded['categories'][0]['products']);
        $this->assertSame(1, $decoded['categories'][0]['below_reorder_threshold']);
    }

    #[Test]
    public function the_recent_orders_resource_returns_the_latest_orders(): void
    {
        $contents = $this->rpc('resources/read', ['uri' => 'store://orders/recent'])['result']['contents'][0];

        $decoded = json_decode($contents['text'], true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('SO-2025-00042', $decoded['orders'][0]['reference']);
        $this->assertSame('Ada Marine', $decoded['orders'][0]['customer']);
        $this->assertSame(1, $decoded['orders'][0]['lines']);
    }

    #[Test]
    public function the_schema_resource_is_markdown_documenting_the_conventions(): void
    {
        $contents = $this->rpc('resources/read', ['uri' => 'store://schema'])['result']['contents'][0];

        $this->assertSame('text/markdown', $contents['mimeType']);

        foreach (['# Store data model', 'order_line', 'stock_adjustment', 'euro cents', 'Revenue'] as $needle) {
            $this->assertStringContainsString($needle, $contents['text']);
        }

        // The status list is generated from the enum, so it cannot drift.
        foreach (OrderStatus::values() as $status) {
            $this->assertStringContainsString($status, $contents['text']);
        }
    }

    #[Test]
    public function reading_an_unknown_resource_is_an_invalid_params_error(): void
    {
        $response = $this->rpc('resources/read', ['uri' => 'store://nope']);

        $this->assertSame(-32602, $response['error']['code']);
        $this->assertStringContainsString('Unknown resource "store://nope"', $response['error']['data']['detail']);
        $this->assertStringContainsString('store://schema', $response['error']['data']['errors'][0]);
    }

    #[Test]
    public function reading_a_resource_requires_a_uri(): void
    {
        $response = $this->rpc('resources/read');

        $this->assertSame(-32602, $response['error']['code']);
    }

    #[Test]
    public function resource_templates_list_is_answered_even_though_there_are_none(): void
    {
        $response = $this->rpc('resources/templates/list');

        $this->assertSame([], $response['result']['resourceTemplates']);
    }

    // ---------------------------------------------------------------- prompts

    #[Test]
    public function prompts_list_declares_arguments(): void
    {
        $prompts = collect($this->rpc('prompts/list')['result']['prompts'])->keyBy('name');

        $this->assertSame(
            ['order_investigation', 'restock_analysis', 'sales_review'],
            $prompts->keys()->all(),
        );

        $reference = collect($prompts['order_investigation']['arguments'])->firstWhere('name', 'reference');
        $this->assertTrue($reference['required']);

        $question = collect($prompts['order_investigation']['arguments'])->firstWhere('name', 'question');
        $this->assertFalse($question['required']);
    }

    #[Test]
    public function a_prompt_renders_its_arguments_into_the_message(): void
    {
        $result = $this->rpc('prompts/get', [
            'name' => 'order_investigation',
            'arguments' => ['reference' => 'SO-2025-00042', 'question' => 'Where is my anode?'],
        ])['result'];

        $this->assertStringContainsString('SO-2025-00042', $result['description']);
        $this->assertCount(1, $result['messages']);
        $this->assertSame('user', $result['messages'][0]['role']);

        $text = $result['messages'][0]['content']['text'];
        $this->assertStringContainsString('SO-2025-00042', $text);
        $this->assertStringContainsString('Where is my anode?', $text);
        $this->assertStringContainsString('get_order', $text);
    }

    #[Test]
    public function optional_prompt_arguments_fall_back_to_defaults(): void
    {
        $result = $this->rpc('prompts/get', ['name' => 'restock_analysis'])['result'];

        $this->assertStringContainsString('the whole catalog', $result['description']);
        $this->assertStringContainsString('60-day horizon', $result['description']);
    }

    #[Test]
    public function a_missing_required_prompt_argument_is_rejected(): void
    {
        $response = $this->rpc('prompts/get', ['name' => 'order_investigation', 'arguments' => []]);

        $this->assertSame(-32602, $response['error']['code']);
        $this->assertStringContainsString('Missing required argument "reference"', $response['error']['data']['errors'][0]);
    }

    #[Test]
    public function requesting_an_unknown_prompt_is_an_invalid_params_error(): void
    {
        $response = $this->rpc('prompts/get', ['name' => 'nonsense']);

        $this->assertSame(-32602, $response['error']['code']);
        $this->assertStringContainsString('Unknown prompt "nonsense"', $response['error']['data']['detail']);
    }
}

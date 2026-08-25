<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Order;
use App\Models\OrderLine;
use App\Models\Product;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OrderLine>
 */
class OrderLineFactory extends Factory
{
    protected $model = OrderLine::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $quantity = $this->faker->numberBetween(1, 6);
        $unitPrice = $this->faker->numberBetween(600, 42000);

        return [
            'order_id' => Order::factory(),
            'product_id' => Product::factory(),
            'sku' => strtoupper($this->faker->bothify('??-####-??')),
            'name' => $this->faker->words(3, true),
            'quantity' => $quantity,
            'unit_price_cents' => $unitPrice,
            'line_total_cents' => $quantity * $unitPrice,
        ];
    }

    public function forProduct(Product $product, int $quantity): self
    {
        return $this->state(fn (): array => [
            'product_id' => $product->id,
            'sku' => $product->sku,
            'name' => $product->name,
            'quantity' => $quantity,
            'unit_price_cents' => $product->price_cents,
            'line_total_cents' => $quantity * $product->price_cents,
        ]);
    }
}

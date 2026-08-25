<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Category;
use App\Models\Product;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Product>
 */
class ProductFactory extends Factory
{
    protected $model = Product::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $cost = $this->faker->numberBetween(450, 68000);
        $name = Str::title($this->faker->unique()->words(3, true));

        return [
            'category_id' => Category::factory(),
            'sku' => strtoupper($this->faker->unique()->bothify('??-####-??')),
            'name' => $name,
            'brand' => $this->faker->randomElement(['Volvo Penta', 'Yanmar', 'Mercruiser', 'Sierra', 'Vetus']),
            'description' => $this->faker->sentence(14),
            'cost_cents' => $cost,
            'price_cents' => (int) round($cost * $this->faker->randomFloat(2, 1.35, 2.4)),
            'currency' => 'EUR',
            'stock_on_hand' => $this->faker->numberBetween(0, 90),
            'reorder_threshold' => $this->faker->numberBetween(2, 12),
            'weight_grams' => $this->faker->numberBetween(40, 26000),
            'is_active' => true,
        ];
    }

    public function outOfStock(): self
    {
        return $this->state(fn (): array => ['stock_on_hand' => 0]);
    }

    public function lowStock(): self
    {
        return $this->state(fn (): array => [
            'stock_on_hand' => 1,
            'reorder_threshold' => 6,
        ]);
    }

    public function discontinued(): self
    {
        return $this->state(fn (): array => ['is_active' => false]);
    }
}

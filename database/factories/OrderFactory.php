<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderStatus;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/**
 * @extends Factory<Order>
 */
class OrderFactory extends Factory
{
    protected $model = Order::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $placedAt = Carbon::instance($this->faker->dateTimeBetween('-12 months', 'now'));

        return [
            'reference' => 'SO-'.$placedAt->format('Y').'-'.strtoupper($this->faker->unique()->bothify('#####')),
            'customer_id' => Customer::factory(),
            'status' => $this->faker->randomElement(OrderStatus::cases()),
            'currency' => 'EUR',
            'subtotal_cents' => 0,
            'shipping_cents' => 0,
            'tax_cents' => 0,
            'total_cents' => 0,
            'notes' => $this->faker->boolean(20) ? $this->faker->sentence(8) : null,
            'placed_at' => $placedAt,
        ];
    }

    public function status(OrderStatus $status): self
    {
        return $this->state(fn (): array => ['status' => $status]);
    }

    public function placedAt(Carbon $when): self
    {
        return $this->state(fn (): array => ['placed_at' => $when]);
    }
}

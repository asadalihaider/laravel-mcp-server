<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\OrderStatus;
use App\Models\Product;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Generates twelve months of order history with enough shape that the aggregate
 * tools return something worth looking at: a mild upward trend, a spring
 * fitting-out season, weekday-heavy ordering, and a long tail of repeat customers.
 */
class SalesSeeder extends Seeder
{
    private const CUSTOMER_COUNT = 40;

    private const ORDER_COUNT = 200;

    /** Relative demand multiplier per calendar month (1 = January). */
    private const SEASONALITY = [
        1 => 0.6, 2 => 0.7, 3 => 1.1, 4 => 1.5, 5 => 1.6, 6 => 1.3,
        7 => 1.1, 8 => 1.0, 9 => 1.2, 10 => 0.9, 11 => 0.7, 12 => 0.6,
    ];

    public function run(): void
    {
        $customers = Customer::factory()->count(self::CUSTOMER_COUNT)->create();

        /** @var Collection<int, Product> $products */
        $products = Product::query()->get();

        // A handful of fast movers should dominate the revenue mix, the way a real
        // parts catalog behaves, so weight the product picker rather than picking
        // uniformly at random.
        $weights = $this->productWeights($products);

        $start = Carbon::now()->subMonths(12)->startOfDay();
        $dates = $this->orderDates($start, self::ORDER_COUNT);

        $sequence = 1;

        foreach ($dates as $placedAt) {
            $customer = $this->pickCustomer($customers, $placedAt);

            $order = Order::query()->create([
                'reference' => sprintf('SO-%s-%05d', $placedAt->format('Y'), $sequence++),
                'customer_id' => $customer->id,
                'status' => $this->statusFor($placedAt)->value,
                'currency' => 'EUR',
                'notes' => random_int(1, 100) <= 15 ? 'Customer asked for engine serial check before dispatch.' : null,
                'placed_at' => $placedAt,
            ]);

            $lineCount = $this->weightedPick([1 => 45, 2 => 28, 3 => 15, 4 => 8, 5 => 4]);
            $chosen = [];

            for ($i = 0; $i < $lineCount; $i++) {
                $product = $this->pickProduct($products, $weights);

                if (isset($chosen[$product->id])) {
                    continue;
                }
                $chosen[$product->id] = true;

                $quantity = $product->price_cents > 30000
                    ? random_int(1, 2)
                    : $this->weightedPick([1 => 50, 2 => 25, 3 => 12, 4 => 7, 6 => 4, 10 => 2]);

                OrderLine::query()->create([
                    'order_id' => $order->id,
                    'product_id' => $product->id,
                    'sku' => $product->sku,
                    'name' => $product->name,
                    'quantity' => $quantity,
                    'unit_price_cents' => $product->price_cents,
                    'line_total_cents' => $quantity * $product->price_cents,
                ]);
            }

            $order->recalculateTotals($this->shippingFor($order->fresh('lines')));
            $order->save();
        }
    }

    /**
     * @param  Collection<int, Product>  $products
     * @return array<int, int>
     */
    private function productWeights(Collection $products): array
    {
        $weights = [];

        foreach ($products as $index => $product) {
            // Consumables (filters, anodes, oils) move far more often than a
            // gearbox cooler, so weight cheap parts up.
            $base = match (true) {
                $product->price_cents < 3000 => 40,
                $product->price_cents < 10000 => 22,
                $product->price_cents < 30000 => 10,
                default => 4,
            };

            $weights[$product->id] = $base + ($index % 5);
        }

        return $weights;
    }

    /**
     * @return list<Carbon>
     */
    private function orderDates(Carbon $start, int $count): array
    {
        $slots = [];

        for ($day = 0; $day < 365; $day++) {
            $date = $start->copy()->addDays($day);
            $weight = self::SEASONALITY[(int) $date->format('n')];

            // Weekday-heavy: a trade counter is quiet at the weekend.
            $weight *= $date->isWeekend() ? 0.25 : 1.0;

            // Mild growth across the year.
            $weight *= 0.8 + (0.4 * ($day / 365));

            $slots[] = [$date, $weight];
        }

        $total = array_sum(array_column($slots, 1));
        $dates = [];

        foreach ($slots as [$date, $weight]) {
            $expected = ($weight / $total) * $count;
            $orders = (int) floor($expected);

            if ((mt_rand() / mt_getrandmax()) < ($expected - $orders)) {
                $orders++;
            }

            for ($i = 0; $i < $orders; $i++) {
                $dates[] = $date->copy()->setTime(random_int(8, 17), random_int(0, 59), random_int(0, 59));
            }
        }

        // Trim or pad so the seeded dataset size is deterministic.
        shuffle($dates);
        $dates = array_slice($dates, 0, $count);

        while (count($dates) < $count) {
            $dates[] = $start->copy()
                ->addDays(random_int(0, 364))
                ->setTime(random_int(8, 17), random_int(0, 59));
        }

        usort($dates, static fn (Carbon $a, Carbon $b): int => $a <=> $b);

        return $dates;
    }

    /**
     * @param  Collection<int, Customer>  $customers
     */
    private function pickCustomer(Collection $customers, Carbon $placedAt): Customer
    {
        // 30% of orders come from the top fifth of accounts.
        if (random_int(1, 100) <= 30) {
            /** @var Customer */
            return $customers->take(max(1, intdiv($customers->count(), 5)))->random();
        }

        /** @var Customer */
        return $customers->random();
    }

    /**
     * @param  Collection<int, Product>  $products
     * @param  array<int, int>  $weights
     */
    private function pickProduct(Collection $products, array $weights): Product
    {
        $target = random_int(1, array_sum($weights));

        foreach ($weights as $productId => $weight) {
            $target -= $weight;

            if ($target <= 0) {
                /** @var Product */
                return $products->firstWhere('id', $productId);
            }
        }

        /** @var Product */
        return $products->random();
    }

    private function statusFor(Carbon $placedAt): OrderStatus
    {
        // Anything older than a month has reached a terminal state.
        if ($placedAt->diffInDays(Carbon::now()) > 30) {
            return OrderStatus::from($this->weightedPick([
                OrderStatus::Delivered->value => 82,
                OrderStatus::Cancelled->value => 8,
                OrderStatus::Refunded->value => 5,
                OrderStatus::Shipped->value => 5,
            ]));
        }

        return OrderStatus::from($this->weightedPick([
            OrderStatus::Pending->value => 12,
            OrderStatus::Paid->value => 25,
            OrderStatus::Processing->value => 20,
            OrderStatus::Shipped->value => 25,
            OrderStatus::Delivered->value => 15,
            OrderStatus::Cancelled->value => 3,
        ]));
    }

    private function shippingFor(Order $order): int
    {
        $subtotal = (int) $order->lines->sum('line_total_cents');

        return $subtotal >= 25000 ? 0 : 895;
    }

    /**
     * @template TKey of array-key
     *
     * @param  array<TKey, int>  $weighted
     * @return TKey
     */
    private function weightedPick(array $weighted): mixed
    {
        $target = random_int(1, array_sum($weighted));

        foreach ($weighted as $value => $weight) {
            $target -= $weight;

            if ($target <= 0) {
                return $value;
            }
        }

        return array_key_first($weighted);
    }
}

<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonInterface;
use Database\Factories\OrderFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $reference
 * @property int $customer_id
 * @property OrderStatus $status
 * @property string $currency
 * @property int $subtotal_cents
 * @property int $shipping_cents
 * @property int $tax_cents
 * @property int $total_cents
 * @property string|null $notes
 * @property CarbonInterface $placed_at
 * @property-read Customer $customer
 * @property-read Collection<int, OrderLine> $lines
 * @property-read int|null $lines_count
 */
class Order extends Model
{
    /** @use HasFactory<OrderFactory> */
    use HasFactory;

    protected $fillable = [
        'reference', 'customer_id', 'status', 'currency',
        'subtotal_cents', 'shipping_cents', 'tax_cents', 'total_cents',
        'notes', 'placed_at',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'status' => OrderStatus::class,
            'placed_at' => 'datetime',
            'subtotal_cents' => 'integer',
            'shipping_cents' => 'integer',
            'tax_cents' => 'integer',
            'total_cents' => 'integer',
        ];
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return HasMany<OrderLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(OrderLine::class);
    }

    /** Recalculate monetary totals from the line items. */
    public function recalculateTotals(int $shippingCents = 0, float $taxRate = 0.21): void
    {
        $subtotal = (int) $this->lines()->sum('line_total_cents');

        $this->subtotal_cents = $subtotal;
        $this->shipping_cents = $shippingCents;
        $this->tax_cents = (int) round(($subtotal + $shippingCents) * $taxRate);
        $this->total_cents = $this->subtotal_cents + $this->shipping_cents + $this->tax_cents;
    }
}

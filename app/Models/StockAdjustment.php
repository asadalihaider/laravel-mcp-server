<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $product_id
 * @property int $delta
 * @property int $stock_before
 * @property int $stock_after
 * @property string $reason
 * @property string $source
 * @property string|null $actor
 * @property string|null $session_id
 * @property-read Product $product
 * @property-read Carbon|null $created_at
 * @property-read Carbon|null $updated_at
 */
class StockAdjustment extends Model
{
    protected $fillable = [
        'product_id', 'delta', 'stock_before', 'stock_after',
        'reason', 'source', 'actor', 'session_id',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'delta' => 'integer',
            'stock_before' => 'integer',
            'stock_after' => 'integer',
        ];
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}

<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\ProductFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $category_id
 * @property string $sku
 * @property string $name
 * @property string|null $brand
 * @property string|null $description
 * @property int $price_cents
 * @property int $cost_cents
 * @property string $currency
 * @property int $stock_on_hand
 * @property int $reorder_threshold
 * @property int|null $weight_grams
 * @property bool $is_active
 * @property-read Category|null $category
 */
class Product extends Model
{
    /** @use HasFactory<ProductFactory> */
    use HasFactory;

    protected $fillable = [
        'category_id', 'sku', 'name', 'brand', 'description',
        'price_cents', 'cost_cents', 'currency',
        'stock_on_hand', 'reorder_threshold', 'weight_grams', 'is_active',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'price_cents' => 'integer',
            'cost_cents' => 'integer',
            'stock_on_hand' => 'integer',
            'reorder_threshold' => 'integer',
            'weight_grams' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /** @return BelongsTo<Category, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /** @return HasMany<OrderLine, $this> */
    public function orderLines(): HasMany
    {
        return $this->hasMany(OrderLine::class);
    }

    /** @return HasMany<StockAdjustment, $this> */
    public function stockAdjustments(): HasMany
    {
        return $this->hasMany(StockAdjustment::class);
    }

    public function isInStock(): bool
    {
        return $this->stock_on_hand > 0;
    }

    public function isBelowReorderThreshold(): bool
    {
        return $this->stock_on_hand <= $this->reorder_threshold;
    }

    /**
     * Portable "good enough" full-text search across the fields a parts desk
     * would actually search on. SQLite has no shared full-text syntax with
     * MySQL/Postgres, so this stays on LIKE and leans on the SKU index.
     *
     * @param  Builder<Product>  $query
     * @return Builder<Product>
     */
    public function scopeSearch(Builder $query, string $term): Builder
    {
        $like = '%'.str_replace(['%', '_'], ['\%', '\_'], trim($term)).'%';

        return $query->where(function (Builder $inner) use ($like): void {
            $inner->where('sku', 'like', $like)
                ->orWhere('name', 'like', $like)
                ->orWhere('brand', 'like', $like)
                ->orWhere('description', 'like', $like);
        });
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Product extends Model
{
    protected $table = 'products';

    public $timestamps = false;

    protected $fillable = ['code', 'barcode', 'name', 'category_id', 'subcategory', 'supplier_id', 'purchase_price', 'manufacturer', 'unit', 'package', 'min_qty', 'optimal_qty', 'max_qty', 'storage_conditions', 'refrigerated', 'lot_control', 'expiry_control', 'active'];

    protected function casts(): array
    {
        return ['purchase_price' => 'decimal:2', 'min_qty' => 'decimal:3', 'optimal_qty' => 'decimal:3', 'max_qty' => 'decimal:3', 'refrigerated' => 'boolean', 'lot_control' => 'boolean', 'expiry_control' => 'boolean', 'active' => 'boolean'];
    }

    public function scopeWithStockHistoryAt(Builder $query, int $location): Builder
    {
        return $query->where(function (Builder $stock) use ($location): void {
            $stock->whereHas('lots', fn (Builder $lots) => $lots->where('location_id', $location))
                ->orWhereExists(Movement::query()
                    ->whereColumn('movements.product_id', 'products.id')
                    ->where('movements.qty', '<>', 0)
                    ->where(function (Builder $movement) use ($location): void {
                        // A dispatch counts for the sender until the receiving branch confirms receipt.
                        $movement->where('movements.from_location', $location)
                            ->orWhere(fn (Builder $incoming) => $incoming->where('movements.to_location', $location)
                                ->whereNotIn('movements.type', ['branch_out', 'transfer_sent']));
                    })->toBase());
        });
    }

    public function lots(): HasMany
    {
        return $this->hasMany(StockLot::class, 'product_id');
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'supplier_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'category_id');
    }
}

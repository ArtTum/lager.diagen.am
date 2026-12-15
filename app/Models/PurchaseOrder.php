<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PurchaseOrder extends Model
{
    public const RECEIPT_ACTIVITY_RELATIONS = ['receipts', 'receivedItems', 'stockLots'];

    protected $table = 'purchase_orders';

    public $timestamps = false;

    protected $fillable = ['order_no', 'reference_no', 'supplier_id', 'status', 'ordered_on', 'expected_on', 'created_by', 'approved_by', 'approved_at', 'note', 'created_at'];

    protected function casts(): array
    {
        return ['ordered_on' => 'date:Y-m-d', 'expected_on' => 'date:Y-m-d', 'approved_at' => 'datetime'];
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'supplier_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(PurchaseOrderItem::class, 'purchase_order_id');
    }

    public function receipts(): HasMany
    {
        return $this->hasMany(Receipt::class, 'purchase_order_id');
    }

    public function receivedItems(): HasMany
    {
        return $this->items()->where(fn (Builder $items) => $items->where('received_qty', '<>', 0)->orWhereHas('receiptItems'));
    }

    public function stockLots(): HasMany
    {
        return $this->hasMany(StockLot::class, 'purchase_order_id');
    }

    public function canBeDeleted(): bool
    {
        return in_array($this->status, ['pending', 'approved'], true)
            && $this->receipts_exists === false
            && $this->received_items_exists === false
            && $this->stock_lots_exists === false;
    }

    public function canDiscardPending(int $actorId, bool $canApprove): bool
    {
        return $this->status === 'pending' && ($canApprove || ($actorId > 0 && (int) $this->created_by === $actorId));
    }
}

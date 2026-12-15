<?php

namespace App\Repositories;

use App\Models\AuditLog;
use App\Models\Movement;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Receipt;
use App\Models\ReceiptItem;
use App\Models\StockLot;
use App\Models\Supplier;

class PurchasingRepository
{
    public function options(bool $forReceipts, ?int $approvalOrderId = null): array
    {
        $data = [
            'suppliers' => Supplier::query()->where('active', true)->orderBy('name')->get(['id', 'name']),
            'products' => Product::query()->where('active', true)->orderBy('name')->get(['id', 'code', 'name', 'unit', 'expiry_control']),
        ];
        if ($forReceipts) {
            $data['orders'] = PurchaseOrder::query()->with(['supplier', 'items' => fn ($query) => $query->with('product')->whereColumn('received_qty', '<', 'ordered_qty')])
                ->where('status', $approvalOrderId === null ? 'approved' : 'pending')
                ->when($approvalOrderId !== null, fn ($query) => $query->whereKey($approvalOrderId))
                ->whereHas('items', fn ($query) => $query->whereColumn('received_qty', '<', 'ordered_qty'))
                ->orderByDesc('id')->get()->map(static function (PurchaseOrder $order): array {
                    return [
                        'id' => $order->id,
                        'order_no' => $order->order_no,
                        'reference_no' => $order->reference_no,
                        'supplier' => $order->supplier?->name,
                        'supplier_id' => $order->supplier_id,
                        'items' => $order->items->map(static fn (PurchaseOrderItem $item): array => [
                            'id' => $item->id, 'product_id' => $item->product_id, 'code' => $item->product?->code,
                            'name' => $item->product?->name, 'unit' => $item->product?->unit, 'expiry_control' => (bool) $item->product?->expiry_control,
                            'ordered_qty' => (float) $item->ordered_qty, 'received_qty' => (float) $item->received_qty, 'unit_cost' => (float) $item->unit_cost,
                        ])->values()->all(),
                    ];
                })->values();
        }

        return $data;
    }

    public function activeSupplier(int $id): bool
    {
        return Supplier::query()->whereKey($id)->where('active', true)->exists();
    }

    public function receiptLots(PurchaseOrder $order): array
    {
        $products = $order->items()->whereColumn('received_qty', '<', 'ordered_qty')->select('product_id');

        return StockLot::query()->where('location_id', 0)
            ->whereIn('product_id', $products)
            ->where(fn ($query) => $query->where('supplier_id', $order->supplier_id)->orWhereNull('supplier_id'))
            ->select('product_id', 'lot_no', 'expires_on', 'supplier_id')->selectRaw('MAX(id) as id')
            ->groupBy('product_id', 'lot_no', 'expires_on', 'supplier_id')
            ->orderByRaw('(expires_on IS NULL), expires_on')->orderBy('lot_no')->orderByRaw('(supplier_id IS NULL)')
            ->with('supplier:id,name')
            ->get()->map(static fn (StockLot $lot): array => [
                'id' => (int) $lot->id,
                'product_id' => (int) $lot->product_id,
                'lot_no' => $lot->lot_no,
                'supplier' => $lot->supplier?->name,
                'expires_on' => $lot->expires_on?->toDateString(),
            ])->all();
    }

    public function activeProduct(int $id): bool
    {
        return Product::query()->whereKey($id)->where('active', true)->exists();
    }

    public function createOrder(array $attributes): PurchaseOrder
    {
        return PurchaseOrder::query()->create($attributes);
    }

    public function createOrderItems(int $orderId, array $items): void
    {
        foreach ($items as $line) {
            PurchaseOrderItem::query()->create(['purchase_order_id' => $orderId, 'product_id' => $line['product_id'],
                'ordered_qty' => $line['qty'], 'received_qty' => 0, 'unit_cost' => $line['unit_cost'] ?? 0]);
        }
    }

    public function lockOrder(int $id): ?PurchaseOrder
    {
        return PurchaseOrder::query()->whereKey($id)->lockForUpdate()->first();
    }

    public function updateOrder(int $id, array $attributes): int
    {
        return PurchaseOrder::query()->whereKey($id)->update($attributes);
    }

    public function saveEditedItems(PurchaseOrder $order, array $updates, array $newItems): void
    {
        $order->items()->whereNotIn('id', array_keys($updates))->delete();
        foreach ($updates as $id => $quantity) {
            $order->items()->whereKey($id)->update(['ordered_qty' => $quantity]);
        }
        $this->createOrderItems((int) $order->id, $newItems);
    }

    public function receivedProductIds(PurchaseOrder $order): array
    {
        $lotProducts = $order->stockLots()->distinct()->pluck('product_id');
        $receiptProducts = ReceiptItem::query()->whereHas('receipt', fn ($receipt) => $receipt->where('purchase_order_id', $order->id))
            ->distinct()->pluck('product_id');

        return $lotProducts->merge($receiptProducts)->map(static fn ($id) => (int) $id)->unique()->all();
    }

    public function deleteOrder(PurchaseOrder $order): void
    {
        $order->items()->delete();
        $order->delete();
    }

    public function order(int $id): ?PurchaseOrder
    {
        return PurchaseOrder::query()->find($id);
    }

    public function orderForDocument(int $id): PurchaseOrder
    {
        return PurchaseOrder::query()->with([
            'supplier', 'creator:id,name',
            'items' => fn ($items) => $items->with('product:id,code,name,unit')->orderBy('id'),
        ])->findOrFail($id);
    }

    public function orderItemForUpdate(int $id, int $orderId): ?PurchaseOrderItem
    {
        return PurchaseOrderItem::query()->with('product')->whereKey($id)->where('purchase_order_id', $orderId)->lockForUpdate()->first();
    }

    public function incrementReceived(int $id, float $qty): int
    {
        return PurchaseOrderItem::query()->whereKey($id)->increment('received_qty', $qty);
    }

    public function createReceipt(array $attributes): Receipt
    {
        return Receipt::query()->create($attributes);
    }

    public function receiptForDetails(int $id): Receipt
    {
        return Receipt::query()->with([
            'supplier:id,name',
            'purchaseOrder:id,order_no',
            'items' => fn ($items) => $items->select('id', 'receipt_id', 'product_id', 'lot_id', 'qty')
                ->with(['product:id,name,unit', 'lot:id,expires_on,bin_location'])
                ->orderBy('id'),
        ])->findOrFail($id, ['id', 'receipt_no', 'purchase_order_id', 'supplier_id', 'received_on', 'invoice_no', 'note']);
    }

    public function createReceiptItem(array $attributes): ReceiptItem
    {
        return ReceiptItem::query()->create($attributes);
    }

    public function createLot(array $attributes): StockLot
    {
        return StockLot::query()->create($attributes);
    }

    public function movement(int $actor, int $product, int $lot, float $qty, float $cost, string $reference): void
    {
        Movement::query()->create(['movement_no' => 'ՇԱՐԺ-'.now()->format('ymd-His').'-'.strtoupper(bin2hex(random_bytes(2))), 'type' => 'receipt',
            'product_id' => $product, 'lot_id' => $lot, 'from_location' => null, 'to_location' => 0, 'qty' => $qty, 'unit_cost' => $cost,
            'reference' => $reference, 'reason' => 'Հաստատված գնման պատվերից ապրանքի ընդունում', 'actor_id' => $actor, 'happened_at' => now(), 'created_at' => now()]);
    }

    public function audit(int $actor, string $action, string $entity, int $id, ?array $before, ?array $after, ?string $ip): void
    {
        AuditLog::query()->create(['actor_id' => $actor, 'action' => $action, 'entity' => $entity, 'entity_id' => $id,
            'before_data' => $before, 'after_data' => $after, 'ip_address' => $ip, 'created_at' => now()]);
    }
}

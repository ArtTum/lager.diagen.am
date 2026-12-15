<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\InventoryLine;
use App\Models\Movement;
use App\Models\Product;
use App\Models\ProductReturn;
use App\Models\PurchaseOrderItem;
use App\Models\ReceiptItem;
use App\Models\StockLot;
use App\Models\StockRequestItem;
use App\Models\Transfer;
use App\Models\TransferItem;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProductDeletionService
{
    private const REFERENCE_MODELS = [
        StockLot::class, Movement::class, PurchaseOrderItem::class, ReceiptItem::class, StockRequestItem::class,
        TransferItem::class, Transfer::class, ProductReturn::class, InventoryLine::class,
    ];

    public function delete(User $actor, string $ip, int $productId): void
    {
        abort_unless($actor->hasPermissionCode('products.delete'), 403, 'Ապրանքը ջնջելու թույլտվություն չկա։');

        try {
            DB::transaction(function () use ($actor, $ip, $productId): void {
                $product = Product::query()->lockForUpdate()->findOrFail($productId);
                if ($product->active) {
                    throw ValidationException::withMessages(['product' => ['Վերջնական ջնջել կարելի է միայն ապաակտիվացված ապրանքը։']]);
                }

                foreach (self::REFERENCE_MODELS as $model) {
                    if ($model::query()->where('product_id', $productId)->exists()) {
                        $this->rejectReferencedProduct();
                    }
                }

                $before = $product->getAttributes();
                $product->delete();
                AuditLog::query()->create([
                    'actor_id' => $actor->id, 'action' => 'Ապրանքը վերջնական ջնջվեց',
                    'entity' => 'products', 'entity_id' => $productId,
                    'before_data' => $before, 'after_data' => null,
                    'ip_address' => $ip, 'created_at' => now(),
                ]);
            });
        } catch (QueryException $exception) {
            $driverCode = (int) ($exception->errorInfo[1] ?? 0);
            $deletingProduct = preg_match('/^\s*delete\s+from\s+[`"]?products[`"]?(?:\s|$)/i', $exception->getSql()) === 1;
            if ($deletingProduct && ($driverCode === 1451 || (in_array($driverCode, [19, 787], true) && str_contains($exception->getMessage(), 'FOREIGN KEY constraint failed')))) {
                $this->rejectReferencedProduct();
            }

            throw $exception;
        }
    }

    private function rejectReferencedProduct(): never
    {
        throw ValidationException::withMessages(['product' => ['Ապրանքն ունի կապված գրառումներ կամ գործարքների պատմություն և չի կարող վերջնական ջնջվել։']]);
    }
}

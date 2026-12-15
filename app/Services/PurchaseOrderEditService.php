<?php

namespace App\Services;

use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\User;
use App\Repositories\PurchasingRepository;
use Illuminate\Support\Facades\DB;

class PurchaseOrderEditService
{
    public function __construct(private readonly PurchasingRepository $purchasing) {}

    public function details(int $id, User $actor): array
    {
        $order = $this->editableOrder($this->purchasing->order($id), $actor);
        $snapshot = $this->snapshot($order);
        $options = $this->purchasing->options(false);

        // Retain current choices even if the supplier or product was subsequently deactivated.
        $order->load('supplier:id,name', 'items.product:id,code,name,unit');
        if ($order->supplier && ! $options['suppliers']->contains('id', $order->supplier_id)) {
            $options['suppliers']->push($order->supplier);
        }
        $options['products'] = $options['products']->merge($order->items->pluck('product')->filter())->values();

        return [...$options, 'order' => $snapshot];
    }

    public function update(int $id, User $actor, string $ip, array $data): void
    {
        DB::transaction(function () use ($id, $actor, $ip, $data): void {
            $order = $this->editableOrder($this->purchasing->lockOrder($id), $actor);
            $before = $this->snapshot($order);
            abort_unless(hash_equals($before['revision'], $data['revision']), 409, 'Պատվերը փոխվել է։ Նորից բացեք պատվերը և կրկնեք փոփոխությունը։');

            $supplierChanged = (int) $data['supplier_id'] !== $before['supplier_id'];
            abort_if($before['locked_header'] && ($supplierChanged || $data['ordered_on'] !== $before['ordered_on']), 422,
                'Ապրանքի մուտքից հետո մատակարարն ու պատվերի ամսաթիվը չեն կարող փոխվել։');
            if ($supplierChanged) {
                abort_unless($this->purchasing->activeSupplier((int) $data['supplier_id']), 422, 'Ընտրեք ակտիվ մատակարար։');
            }
            [$updates, $newItems] = $this->editedItems($before['items'], $data['items'], $supplierChanged);

            $this->purchasing->updateOrder($id, [
                'supplier_id' => $data['supplier_id'],
                'reference_no' => array_key_exists('reference_no', $data) ? $data['reference_no'] : $before['reference_no'],
                'ordered_on' => $data['ordered_on'],
                'expected_on' => $data['expected_on'] ?? null,
                'note' => trim($data['note'] ?? ''),
            ]);
            $this->purchasing->saveEditedItems($order, $updates, $newItems);
            $after = $this->snapshot($order->unsetRelation('items')->refresh());
            if ($before['revision'] !== $after['revision']) {
                $this->purchasing->audit((int) $actor->id, 'Գնման պատվերի խմբագրում', 'purchase_orders', $id, $before, $after, $ip);
            }
        });
    }

    private function editableOrder(?PurchaseOrder $order, User $actor): PurchaseOrder
    {
        abort_unless($actor->hasPermissionCode('purchases.view') && $actor->hasPermissionCode('purchases.edit'), 403, 'Պատվեր խմբագրելու իրավունք չունեք։');
        abort_unless($order, 404, 'Գնման պատվերը չի գտնվել։');
        abort_unless(in_array($order->status, ['pending', 'approved'], true), 409, 'Այս կարգավիճակով պատվերը խմբագրել հնարավոր չէ։');
        abort_if($order->status === 'approved' && ! $actor->hasPermissionCode('purchases.approve'), 403, 'Հաստատված պատվերը խմբագրելու համար պետք է նաև հաստատման իրավունք։');

        return $order;
    }

    private function snapshot(PurchaseOrder $order): array
    {
        $order->load(['items' => fn ($items) => $items->orderBy('id')->withExists('receiptItems')->withSum('receiptItems', 'qty')]);
        $receivedProducts = $this->purchasing->receivedProductIds($order);
        $items = $order->items->map(static function (PurchaseOrderItem $item) use ($receivedProducts): array {
            $received = max(0.0, (float) $item->received_qty, (float) $item->receipt_items_sum_qty);
            $locked = (float) $item->received_qty !== 0.0 || $item->receipt_items_exists || in_array((int) $item->product_id, $receivedProducts, true);
            $ordered = (float) $item->ordered_qty;
            $minimum = $locked ? ($received > 0 ? min($received, $ordered) : $ordered) : 0.001;

            return [
                'id' => (int) $item->id, 'product_id' => (int) $item->product_id,
                'qty' => $ordered, 'unit_cost' => (float) $item->unit_cost, 'received_qty' => $received,
                'min_qty' => $minimum, 'locked' => $locked,
            ];
        })->all();
        $snapshot = [
            'id' => (int) $order->id, 'order_no' => $order->order_no, 'status' => $order->status,
            'reference_no' => $order->reference_no,
            'supplier_id' => (int) $order->supplier_id, 'ordered_on' => $order->ordered_on?->toDateString(),
            'expected_on' => $order->expected_on?->toDateString(), 'note' => (string) $order->note,
            'locked_header' => $receivedProducts !== [] || in_array(true, array_column($items, 'locked'), true) || $order->receipts()->exists(),
            'items' => $items,
        ];

        $revisionData = $snapshot;
        // An empty reference number must not invalidate a draft opened before this field existed.
        if ($snapshot['reference_no'] === null) {
            unset($revisionData['reference_no']);
        }

        return [...$snapshot, 'revision' => hash('sha256', json_encode($revisionData, JSON_THROW_ON_ERROR))];
    }

    private function editedItems(array $before, array $submitted, bool $supplierChanged): array
    {
        $existing = array_column($before, null, 'id');
        $productCounts = array_count_values(array_map(static fn (array $line): int => (int) $line['product_id'], $submitted));
        $updates = [];
        $newItems = [];
        foreach ($submitted as $line) {
            $id = isset($line['id']) ? (int) $line['id'] : null;
            $original = $existing[$id] ?? null;
            abort_if($id !== null && ! $original, 422, 'Ապրանքի տողը չի պատկանում այս պատվերին։');
            $productId = (int) $line['product_id'];
            $sameProduct = $original && $productId === $original['product_id'];
            abort_if($productCounts[$productId] > 1 && ! $sameProduct, 422, 'Նույն ապրանքը պատվերին ավելացրեք մեկ տողով։');
            if (! $sameProduct) {
                abort_unless($this->purchasing->activeProduct($productId), 422, 'Ընտրված ապրանքներից մեկն ակտիվ չէ։');
            }
            $samePrice = $original && (float) ($line['unit_cost'] ?? 0) === $original['unit_cost'];
            $keepsLine = $sameProduct && $samePrice && ! $supplierChanged;
            if ($original && $original['locked']) {
                abort_unless($keepsLine && (float) $line['qty'] >= $original['min_qty'], 422,
                    'Մուտքագրված ապրանքի տեսակը և գինը չեն կարող փոխվել, իսկ քանակը չի կարող պակասել արդեն ստացվածից։');
            }
            if ($keepsLine) {
                $updates[$id] = $line['qty'];
            } else {
                // A receipt draft referring to the old product, supplier or price must be reopened.
                $newItems[] = $line;
            }
        }
        foreach ($existing as $id => $item) {
            abort_if($item['locked'] && ! isset($updates[$id]), 422, 'Մուտքագրված ապրանքի տողը չի կարող ջնջվել։');
        }

        return [$updates, $newItems];
    }
}

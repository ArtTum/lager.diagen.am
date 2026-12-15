<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Category;
use App\Models\Movement;
use App\Models\Permission;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Receipt;
use App\Models\ReceiptItem;
use App\Models\Role;
use App\Models\StockLot;
use App\Models\StockRequest;
use App\Models\StockRequestItem;
use App\Models\Supplier;
use App\Models\User;
use App\Services\PurchasingService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PurchasingWorkflowApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->createSchema();
        (require database_path('migrations/2026_11_24_000001_add_reference_no_to_purchase_orders.php'))->up();
    }

    protected function tearDown(): void
    {
        foreach ([
            'audit_logs', 'movements', 'receipt_items', 'receipts', 'stock_lots',
            'purchase_order_items', 'purchase_orders', 'products', 'suppliers',
            'role_permissions', 'permissions', 'roles', 'branches', 'users', 'stock_requests',
            'request_items', 'transfers', 'transfer_items', 'categories',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_purchase_order_approval_and_multi_lot_receipt_work_through_the_api(): void
    {
        $central = Branch::query()->create(['name' => 'Central', 'code' => 'CENTRAL', 'active' => true]);
        $supplier = Supplier::query()->create(['name' => 'QA supplier', 'active' => true]);
        $product = Product::query()->create([
            'code' => 'API-QA-001',
            'name' => 'Expiry controlled item',
            'unit' => 'հատ',
            'purchase_price' => 100,
            'lot_control' => true,
            'expiry_control' => true,
            'active' => true,
        ]);
        $actor = $this->centralActor($central);
        $this->actingAs($actor, 'sanctum');

        $orderResponse = $this->postJson('/api/purchases', [
            'supplier_id' => $supplier->id,
            'ordered_on' => now()->toDateString(),
            'expected_on' => null,
            'note' => 'API workflow test',
            'items' => [['product_id' => $product->id, 'qty' => 5, 'unit_cost' => 100]],
        ]);

        $orderResponse->assertCreated()->assertJsonPath('data.status', 'pending');
        $orderId = (int) $orderResponse->json('data.id');
        $orderItemId = (int) PurchaseOrderItem::query()
            ->where('purchase_order_id', $orderId)
            ->value('id');

        $this->postJson("/api/purchases/{$orderId}/approve")
            ->assertOk()
            ->assertJsonPath('message', 'Գնման պատվերը հաստատվեց։');

        $this->postJson('/api/receipts', [
            'purchase_order_id' => $orderId,
            'received_on' => now()->toDateString(),
            'items' => [['purchase_order_item_id' => $orderItemId, 'qty' => 1]],
        ])->assertUnprocessable()->assertJsonValidationErrors('items');
        self::assertSame(0, StockLot::query()->count());

        $receiptResponse = $this->postJson('/api/receipts', [
            'purchase_order_id' => $orderId,
            'received_on' => now()->toDateString(),
            'invoice_no' => 'QA-INV-1',
            'items' => [
                ['purchase_order_item_id' => $orderItemId, 'qty' => 3, 'lot_no' => 'LOT-A', 'expires_on' => now()->addMonths(6)->toDateString()],
                ['purchase_order_item_id' => $orderItemId, 'qty' => 1, 'expires_on' => now()->addMonths(12)->toDateString()],
                ['purchase_order_item_id' => $orderItemId, 'qty' => 1, 'lot_no' => null, 'expires_on' => now()->addMonths(18)->toDateString()],
            ],
        ]);

        $receiptResponse->assertCreated()->assertJsonPath('data.id', 1);
        self::assertSame('approved', PurchaseOrder::query()->findOrFail($orderId)->status);
        self::assertEquals(5.0, (float) PurchaseOrderItem::query()->findOrFail($orderItemId)->received_qty);
        $lots = StockLot::query()->orderBy('id')->pluck('lot_no')->all();
        self::assertCount(3, $lots);
        self::assertSame('LOT-A', $lots[0]);
        self::assertStringStartsWith('AUTO-', $lots[1]);
        self::assertStringStartsWith('AUTO-', $lots[2]);
        self::assertNotSame($lots[1], $lots[2]);
        self::assertSame(3, ReceiptItem::query()->count());
        self::assertSame(3, Movement::query()->count());

        $this->postJson('/api/receipts', [
            'purchase_order_id' => $orderId,
            'received_on' => now()->toDateString(),
            'items' => [[
                'purchase_order_item_id' => $orderItemId,
                'qty' => 0.001,
                'expires_on' => now()->addMonths(6)->toDateString(),
            ]],
        ])->assertUnprocessable()->assertJsonValidationErrors('items');

        self::assertSame(1, Receipt::query()->where('purchase_order_id', $orderId)->count());
        self::assertSame(3, StockLot::query()->count());
        self::assertSame(3, Movement::query()->count());

        $url = '/api/receipts/'.$receiptResponse->json('data.id');
        $viewer = $this->persistedActor($central, 'receipt-viewer', 'receipt-viewer@example.test', ['receipts.view']);
        $unauthorized = $this->persistedActor($central, 'order-viewer', 'order-viewer@example.test', ['purchases.view']);
        $this->actingAs($unauthorized, 'sanctum')->getJson($url)->assertForbidden();
        $lot = StockLot::query()->orderBy('id')->firstOrFail();
        $lot->update(['qty' => 0, 'bin_location' => 'A-02']);
        $count = AuditLog::query()->count();
        $this->actingAs($viewer, 'sanctum')->getJson($url)->assertOk()
            ->assertJsonPath('data.receipt_no', $receiptResponse->json('data.receipt_no'))
            ->assertJsonPath('data.supplier', $supplier->name)
            ->assertJsonPath('data.order_no', $orderResponse->json('data.order_no'))
            ->assertJsonPath('data.invoice_no', 'QA-INV-1')
            ->assertJsonCount(3, 'data.items')
            ->assertJsonPath('data.items.0.name', $product->name)
            ->assertJsonPath('data.items.0.unit', 'հատ')
            ->assertJsonPath('data.items.0.qty', '3.000')
            ->assertJsonPath('data.items.0.expires_on', $lot->expires_on->toDateString())
            ->assertJsonPath('data.items.0.bin_location', 'A-02')
            ->assertJsonMissingPath('data.items.0.unit_cost');
        $this->getJson('/api/receipts/999999')->assertNotFound();
        self::assertSame($count, AuditLog::query()->count());
    }

    public function test_receipt_options_offer_only_approved_orders_with_outstanding_items(): void
    {
        $central = Branch::query()->create(['name' => 'Central', 'code' => 'CENTRAL', 'active' => true]);
        $actor = $this->persistedActor($central, 'receiver', 'receiver-options@example.test', ['receipts.view']);
        $supplier = Supplier::query()->create(['name' => 'Receipt options supplier', 'active' => true]);
        $products = collect(['COMPLETE', 'OUTSTANDING'])->map(fn (string $code): Product => Product::query()->create([
            'code' => $code, 'name' => $code, 'unit' => 'հատ', 'purchase_price' => 100,
            'lot_control' => true, 'expiry_control' => true, 'active' => true,
        ]));
        $orders = [];
        foreach ([
            ['PARTIAL', 'approved', [[0, 5, 5], [1, 3, 2.999]]],
            ['FULL', 'approved', [[0, 5, 5]]],
            ['EMPTY', 'approved', []],
            ['PENDING', 'pending', [[0, 5, 0]]],
            ['CANCELLED', 'cancelled', [[0, 5, 0]]],
        ] as [$number, $status, $items]) {
            $orders[$number] = PurchaseOrder::query()->create([
                'order_no' => $number, 'supplier_id' => $supplier->id, 'status' => $status,
                'ordered_on' => now()->toDateString(), 'created_by' => $actor->id,
            ]);
            foreach ($items as [$productIndex, $ordered, $received]) {
                PurchaseOrderItem::query()->create([
                    'purchase_order_id' => $orders[$number]->id, 'product_id' => $products[$productIndex]->id,
                    'ordered_qty' => $ordered, 'received_qty' => $received, 'unit_cost' => 100,
                ]);
            }
        }

        $this->actingAs($actor, 'sanctum')->getJson('/api/purchasing/receipts/options')->assertOk()
            ->assertJsonCount(1, 'data.orders')
            ->assertJsonPath('data.orders.0.id', $orders['PARTIAL']->id)
            ->assertJsonCount(1, 'data.orders.0.items')
            ->assertJsonPath('data.orders.0.items.0.code', $products[1]->code)
            ->assertJsonPath('data.orders.0.items.0.ordered_qty', 3)
            ->assertJsonPath('data.orders.0.items.0.received_qty', 2.999);

        PurchaseOrderItem::query()->where('purchase_order_id', $orders['PARTIAL']->id)
            ->where('product_id', $products[1]->id)->update(['received_qty' => 3]);
        $this->getJson('/api/purchasing/receipts/options')->assertOk()->assertJsonCount(0, 'data.orders');
        self::assertSame('approved', $orders['PARTIAL']->fresh()->status);
        self::assertSame('approved', $orders['FULL']->fresh()->status);
    }

    public function test_receipt_rejects_a_product_deactivated_after_order_approval_without_creating_hidden_stock(): void
    {
        $central = Branch::query()->create(['name' => 'Central', 'code' => 'CENTRAL', 'active' => true]);
        $supplier = Supplier::query()->create(['name' => 'Outstanding order supplier', 'active' => true]);
        $product = Product::query()->create([
            'code' => 'DEACTIVATED-ORDER', 'name' => 'Pending receipt item', 'unit' => 'հատ', 'purchase_price' => 100,
            'lot_control' => true, 'expiry_control' => false, 'active' => true,
        ]);
        $actor = $this->centralActor($central);
        Permission::query()->create(['code' => 'products.delete', 'title' => 'Deactivate product', 'module' => 'products']);
        $this->actingAs($actor, 'sanctum');
        $created = $this->postJson('/api/purchases', [
            'supplier_id' => $supplier->id, 'ordered_on' => now()->toDateString(),
            'items' => [['product_id' => $product->id, 'qty' => 2, 'unit_cost' => 100]],
        ])->assertCreated();
        $orderId = (int) $created->json('data.id');
        $item = PurchaseOrderItem::query()->where('purchase_order_id', $orderId)->sole();
        $this->postJson('/api/purchases/'.$orderId.'/approve')->assertOk();
        $this->deleteJson('/api/catalog/products/'.$product->id)->assertOk();
        self::assertFalse($product->fresh()->active);

        $data = [
            'purchase_order_id' => $orderId, 'received_on' => now()->toDateString(),
            'items' => [['purchase_order_item_id' => $item->id, 'qty' => 2, 'lot_no' => 'RECEIPT-LOT']],
        ];
        $this->postJson('/api/receipts', $data)->assertUnprocessable()->assertJsonValidationErrors('items');
        self::assertSame(0, Receipt::query()->count());
        self::assertSame(0, ReceiptItem::query()->count());
        self::assertSame(0, StockLot::query()->count());
        self::assertSame(0, Movement::query()->count());
        self::assertSame('0.000', $item->fresh()->received_qty);

        $product->refresh()->update(['active' => true]);
        $this->postJson('/api/receipts', $data)->assertCreated();
        self::assertSame('2.000', $item->fresh()->received_qty);
        self::assertSame(0, (int) StockLot::query()->sole()->location_id);
    }

    public function test_supplier_purchase_to_branch_consumption_and_stock_report_work_as_one_api_lifecycle(): void
    {
        $central = Branch::query()->create(['name' => 'Central', 'code' => 'CENTRAL', 'active' => true]);
        $branch = Branch::query()->create(['name' => 'Erebuni', 'code' => 'EREB', 'active' => true]);
        $category = Category::query()->create(['name' => 'Reagents']);
        $supplier = Supplier::query()->create(['name' => 'Verified QA supplier', 'active' => true]);
        $admin = $this->persistedActor($central, 'admin', 'lifecycle-admin@example.test', [
            'products.view', 'products.create', 'purchases.view', 'purchases.create', 'purchases.approve', 'receipts.create',
            'requests.view', 'requests.approve', 'requests.edit', 'reports.view',
        ]);
        $branchUser = $this->persistedActor($branch, 'branch', 'lifecycle-branch@example.test', [
            'requests.create', 'requests.view', 'requests.edit', 'stock.create',
        ]);

        $this->actingAs($admin, 'sanctum');
        $productId = $this->postJson('/api/catalog/products', [
            'name' => 'Lifecycle reagent', 'unit' => 'հատ', 'category_id' => $category->id, 'min_qty' => 0, 'max_qty' => 20,
            'lot_control' => true, 'expiry_control' => true, 'active' => true,
        ])->assertCreated()->assertJsonPath('data.supplier_id', null)->json('data.id');
        $product = Product::query()->findOrFail($productId);
        self::assertNull($product->code);
        $order = $this->postJson('/api/purchases', [
            'supplier_id' => $supplier->id, 'ordered_on' => now()->toDateString(),
            'items' => [['product_id' => $product->id, 'qty' => 5, 'unit_cost' => 100]],
        ])->assertCreated()->assertJsonPath('data.status', 'pending');
        $orderId = (int) $order->json('data.id');
        $orderItemId = (int) PurchaseOrderItem::query()->where('purchase_order_id', $orderId)->value('id');
        $this->postJson("/api/purchases/{$orderId}/approve")->assertOk();
        $this->postJson('/api/receipts', [
            'purchase_order_id' => $orderId,
            'received_on' => now()->toDateString(),
            'invoice_no' => 'E2E-INVOICE-1',
            'items' => [[
                'purchase_order_item_id' => $orderItemId,
                'qty' => 5,
                'lot_no' => 'E2E-LOT-A',
                'expires_on' => now()->addMonths(8)->toDateString(),
            ]],
        ])->assertCreated();

        $this->actingAs($branchUser, 'sanctum');
        $request = $this->postJson('/api/requests', [
            'branch_id' => $branch->id, 'urgency' => 'normal', 'reason' => 'Lifecycle verification', 'submit_mode' => 'send',
            'items' => [['product_id' => $product->id, 'qty' => 3, 'note' => '']],
        ])->assertCreated()->assertJsonPath('data.status', 'sent');
        $requestId = (int) $request->json('data.id');
        $requestItemId = (int) StockRequestItem::query()->where('request_id', $requestId)->value('id');

        $this->actingAs($admin, 'sanctum');
        $this->postJson("/api/requests/{$requestId}/review", ['decision' => 'start_review'])->assertOk();
        $this->postJson("/api/requests/{$requestId}/review", [
            'decision' => 'approve', 'approved' => [$requestItemId => 3],
        ])->assertOk();
        $this->postJson("/api/requests/{$requestId}/collect")->assertOk();
        $this->postJson("/api/requests/{$requestId}/ready")->assertOk();
        $this->postJson("/api/requests/{$requestId}/ship")->assertOk();

        $this->actingAs($branchUser, 'sanctum');
        $this->postJson("/api/requests/{$requestId}/receive")->assertOk();
        $this->postJson("/api/requests/{$requestId}/close")->assertOk();
        $this->postJson('/api/stock/consume', [
            'product_id' => $product->id, 'qty' => 1, 'issue_type' => 'usage',
        ])->assertOk();

        self::assertSame('closed', StockRequest::query()->findOrFail($requestId)->status);
        $centralLot = StockLot::query()->where('location_id', 0)->firstOrFail();
        $branchLot = StockLot::query()->where('location_id', $branch->id)->firstOrFail();
        self::assertEquals(5.0, (float) PurchaseOrderItem::query()->findOrFail($orderItemId)->received_qty);
        self::assertSame((int) $supplier->id, (int) $centralLot->supplier_id);
        self::assertSame($orderId, (int) $centralLot->purchase_order_id);
        self::assertSame('E2E-LOT-A', $centralLot->lot_no);
        self::assertEquals(2.0, (float) $centralLot->qty);
        self::assertSame($centralLot->lot_no, $branchLot->lot_no);
        self::assertSame($centralLot->expires_on->toDateString(), $branchLot->expires_on->toDateString());
        self::assertSame((int) $supplier->id, (int) $branchLot->supplier_id);
        self::assertEquals(2.0, (float) $branchLot->qty);
        self::assertSame(['receipt', 'branch_out', 'branch_in', 'consumption'], Movement::query()->orderBy('id')->pluck('type')->all());

        $this->actingAs($admin, 'sanctum');
        $report = $this->getJson('/api/reports?report_type=stock_by_location&product_id='.$product->id)->assertOk();
        $report->assertJsonPath('report_type', 'stock_by_location');
        $reported = collect($report->json('data'))->keyBy('branch_name');
        self::assertEquals(2.0, (float) $reported['Կենտրոնական պահեստ']['quantity']);
        self::assertEquals(2.0, (float) $reported['Erebuni']['quantity']);

        $anotherSupplier = Supplier::query()->create(['name' => 'Second supplier', 'active' => true]);
        $secondOrder = $this->postJson('/api/purchases', [
            'supplier_id' => $anotherSupplier->id, 'ordered_on' => now()->toDateString(),
            'items' => [['product_id' => $product->id, 'qty' => 2, 'unit_cost' => 125]],
        ])->assertCreated()->json('data.id');
        $secondItem = PurchaseOrderItem::query()->where('purchase_order_id', $secondOrder)->sole();
        $this->postJson("/api/purchases/{$secondOrder}/approve")->assertOk();
        $this->postJson('/api/receipts', [
            'purchase_order_id' => $secondOrder, 'received_on' => now()->toDateString(),
            'items' => [['purchase_order_item_id' => $secondItem->id, 'qty' => 2, 'lot_no' => 'E2E-LOT-B', 'expires_on' => now()->addMonths(8)->toDateString()]],
        ])->assertCreated();
        $this->assertDatabaseHas('stock_lots', ['product_id' => $product->id, 'supplier_id' => $anotherSupplier->id, 'lot_no' => 'E2E-LOT-B', 'unit_cost' => 125]);
        $this->getJson('/api/reports?report_type=central_stock&supplier_id='.$anotherSupplier->id)
            ->assertOk()->assertJsonPath('data.0.supplier', $anotherSupplier->name)
            ->assertJsonMissingPath('columns.reserved_quantity');
    }

    public function test_branch_role_cannot_approve_a_purchase_through_the_api_even_if_granted(): void
    {
        $branch = Branch::query()->create(['name' => 'Erebuni', 'code' => 'EREB', 'active' => true]);
        $role = Role::query()->create(['name' => 'branch', 'title' => 'Մասնաճյուղի պատասխանատու']);
        $permission = Permission::query()->create([
            'code' => 'purchases.approve',
            'title' => 'Գնում — Հաստատել',
            'module' => 'purchases',
        ]);
        $role->permissions()->attach($permission);

        $actor = new User(['active' => true, 'branch_id' => $branch->id]);
        $actor->setAttribute('id', 2);
        $actor->setRelation('branch', $branch);
        $actor->setRelation('role', $role);

        $this->actingAs($actor, 'sanctum')
            ->postJson('/api/purchases/1/approve')
            ->assertForbidden();
    }

    public function test_new_purchase_orders_download_as_pdf_before_and_after_approval_without_mutations(): void
    {
        [$actor, $orderId] = $this->documentOrder();
        $order = PurchaseOrder::query()->findOrFail($orderId);
        $before = $order->toArray();
        $audits = \App\Models\AuditLog::query()->count();
        $pdf = $this->getJson("/api/purchases/{$orderId}/pdf");
        $pdf->assertOk()->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Content-Disposition', 'attachment; filename="purchase-order-'.$orderId.'.pdf"');
        self::assertStringStartsWith('%PDF-', $pdf->getContent());
        self::assertGreaterThan(5000, strlen($pdf->getContent()));
        self::assertStringContainsString('no-store', $pdf->headers->get('Cache-Control'));
        self::assertSame($before, $order->fresh()->toArray());
        self::assertSame($audits, \App\Models\AuditLog::query()->count());
        self::assertSame(0, Receipt::query()->count());
        self::assertSame(0, Movement::query()->count());

        $this->postJson("/api/purchases/{$orderId}/approve")->assertOk();
        $approved = $order->fresh()->toArray();
        $this->getJson("/api/purchases/{$orderId}/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        self::assertSame($approved, $order->fresh()->toArray());
        self::assertSame($audits + 1, \App\Models\AuditLog::query()->count());
        self::assertSame((int) $actor->id, (int) $order->fresh()->approved_by);
    }

    public function test_purchase_documents_use_order_prices_ordered_quantities_and_exact_line_totals(): void
    {
        [, $orderId] = $this->documentOrder();
        $order = PurchaseOrder::query()->findOrFail($orderId);
        $order->items()->first()->update(['received_qty' => 1]);
        $order->supplier()->update(['active' => false]);
        $document = app(PurchasingService::class)->document($orderId);
        self::assertSame('25.77', $document['lines'][0]['amount']);
        self::assertSame('0.01', $document['lines'][1]['amount']);
        self::assertSame('25.78', $document['total']);
        self::assertSame('2.345', $document['lines'][0]['qty']);
        self::assertSame('10.99', $document['lines'][0]['unit_cost']);
        self::assertNull($document['lines'][1]['code']);
        self::assertSame('10.10.2026', $document['ordered_on']);
        self::assertSame('00042/Ա', $document['reference_no']);
        self::assertNull($document['expected_on']);
        self::assertSame('Սպասում է հաստատման', $document['status']);
        self::assertSame('12345678', $document['supplier']['tax_id']);
        self::assertSame('Երևան, Կոմիտաս 12', $document['supplier']['address']);
        self::assertSame('PDF buyer', $document['creator']);
        self::assertSame("Առաքել կենտրոնական պահեստ։\n<test> & տվյալներ", $document['note']);
        $this->getJson('/api/pages/purchases?search='.rawurlencode('00042/Ա'))
            ->assertOk()->assertJsonPath('data.0.reference_no', '00042/Ա')->assertJsonPath('pagination.total', 1);
        $export = $this->getJson('/api/pages/purchases/export?format=csv')->assertOk();
        self::assertStringContainsString('00042/Ա', $export->streamedContent());
        $this->getJson("/api/purchases/{$orderId}/pdf")->assertOk();
    }

    public function test_purchase_pdf_requires_an_active_purchase_viewer_and_an_existing_order(): void
    {
        $this->getJson('/api/purchases/999/pdf')->assertUnauthorized();
        [$actor, $orderId] = $this->documentOrder();
        $this->getJson('/api/purchases/999999/pdf')->assertNotFound();
        $this->getJson('/api/purchases/invalid/pdf')->assertNotFound();
        $central = $actor->branch;
        $viewer = $this->persistedActor($central, 'pdf-viewer', 'pdf-viewer@example.test', ['purchases.view']);
        $this->actingAs($viewer, 'sanctum')->getJson("/api/purchases/{$orderId}/pdf")->assertOk();
        $receiver = $this->persistedActor($central, 'pdf-receiver', 'pdf-receiver@example.test', ['receipts.view']);
        $this->actingAs($receiver, 'sanctum')->getJson("/api/purchases/{$orderId}/pdf")->assertForbidden();
        $actor->update(['active' => false]);
        $this->actingAs($actor->fresh(), 'sanctum')->getJson("/api/purchases/{$orderId}/pdf")->assertUnauthorized();
    }

    public function test_approved_purchase_order_without_receipts_can_be_deleted_after_confirmation_and_is_audited(): void
    {
        [$approver, $orderId] = $this->documentOrder();
        $url = "/api/purchases/{$orderId}";
        $this->actingAs($approver, 'sanctum')->postJson("{$url}/approve")->assertOk();
        $this->deleteJson($url, ['confirm' => true])->assertForbidden();

        $deleter = $this->persistedActor($approver->branch, 'purchase-deleter', 'purchase-deleter@example.test', ['purchases.view', 'purchases.delete']);
        $this->actingAs($deleter, 'sanctum');
        $this->getJson('/api/pages/purchases')->assertOk()->assertJsonPath('data.0.can_delete', true);
        $this->deleteJson($url)->assertUnprocessable()->assertJsonValidationErrors('confirm');
        $this->assertDatabaseHas('purchase_orders', ['id' => $orderId]);

        $this->deleteJson($url, ['confirm' => true])->assertOk();
        $this->assertDatabaseMissing('purchase_orders', ['id' => $orderId]);
        $this->assertDatabaseMissing('purchase_order_items', ['purchase_order_id' => $orderId]);
        $audit = AuditLog::query()->where('action', 'Գնման պատվերի ջնջում')->sole();
        self::assertSame($orderId, (int) $audit->entity_id);
        self::assertSame('approved', $audit->before_data['status']);
        self::assertCount(2, $audit->before_data['items']);
    }

    public function test_partial_receipt_after_the_list_was_loaded_blocks_purchase_order_deletion(): void
    {
        [$approver, $orderId] = $this->documentOrder();
        $url = "/api/purchases/{$orderId}";
        $this->actingAs($approver, 'sanctum')->postJson("{$url}/approve")->assertOk();
        $receiver = $this->persistedActor($approver->branch, 'receiver', 'receiver@example.test', ['purchases.view', 'purchases.delete', 'receipts.create']);
        $this->actingAs($receiver, 'sanctum')->getJson('/api/pages/purchases')->assertOk()->assertJsonPath('data.0.can_delete', true);

        $itemId = PurchaseOrderItem::query()->where('purchase_order_id', $orderId)->orderBy('id')->firstOrFail()->id;
        $this->postJson('/api/receipts', [
            'purchase_order_id' => $orderId, 'received_on' => now()->toDateString(),
            'items' => [['purchase_order_item_id' => $itemId, 'qty' => 1, 'lot_no' => 'PARTIAL-RECEIPT']],
        ])->assertCreated();

        $this->deleteJson($url, ['confirm' => true])->assertConflict();
        $this->getJson('/api/pages/purchases')->assertOk()
            ->assertJsonPath('data.0.has_remaining_items', true)
            ->assertJsonPath('data.0.can_delete', false);
        $this->assertDatabaseHas('purchase_orders', ['id' => $orderId]);
        $this->assertDatabaseHas('receipts', ['purchase_order_id' => $orderId]);
        $this->assertDatabaseHas('stock_lots', ['purchase_order_id' => $orderId, 'qty' => 1]);
    }

    public function test_a_pending_order_can_be_approved_and_received_atomically(): void
    {
        [$creator, $orderId] = $this->documentOrder();
        $itemId = PurchaseOrderItem::query()->where('purchase_order_id', $orderId)->orderBy('id')->firstOrFail()->id;
        $options = '/api/purchasing/receipts/options';
        $approvalOptions = "{$options}?approval_order_id={$orderId}";
        $receipt = [
            'purchase_order_id' => $orderId, 'approve_order' => true, 'received_on' => now()->toDateString(),
            'items' => [
                ['purchase_order_item_id' => $itemId, 'qty' => 1, 'lot_no' => ''],
                ['purchase_order_item_id' => $itemId, 'qty' => 0.5],
                ['purchase_order_item_id' => $itemId, 'qty' => 0.25, 'lot_no' => 'SUPPLIER-LOT'],
            ],
        ];

        $receiver = $this->persistedActor($creator->branch, 'receiver', 'receiver@example.test', ['receipts.view', 'receipts.create']);
        $this->actingAs($receiver, 'sanctum')->getJson($approvalOptions)->assertForbidden();
        $this->postJson('/api/receipts', $receipt)->assertForbidden();

        $approver = $this->persistedActor($creator->branch, 'purchase-receiver', 'purchase-receiver@example.test', [
            'purchases.view', 'purchases.approve', 'receipts.view', 'receipts.create',
        ]);
        $this->actingAs($approver, 'sanctum')->getJson($options)->assertOk()->assertJsonCount(0, 'data.orders');
        $this->getJson($approvalOptions)->assertOk()->assertJsonPath('data.orders.0.id', $orderId);

        DB::unprepared("CREATE TRIGGER reject_combined_receipt BEFORE INSERT ON receipts BEGIN SELECT RAISE(ABORT, 'Test receipt write failure'); END");
        $this->postJson('/api/receipts', $receipt)->assertServerError();
        DB::unprepared('DROP TRIGGER reject_combined_receipt');
        $this->assertDatabaseHas('purchase_orders', ['id' => $orderId, 'status' => 'pending', 'approved_by' => null]);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'Գնման պատվերը հաստատվեց', 'entity_id' => $orderId]);

        $this->postJson('/api/receipts', $receipt)->assertCreated();
        $this->assertDatabaseHas('purchase_orders', ['id' => $orderId, 'status' => 'approved', 'approved_by' => $approver->id]);
        $this->assertDatabaseHas('stock_lots', ['purchase_order_id' => $orderId, 'location_id' => 0, 'qty' => 1]);
        $this->assertDatabaseHas('purchase_order_items', ['id' => $itemId, 'received_qty' => 1.75]);
        $this->assertDatabaseHas('movements', ['type' => 'receipt', 'qty' => 1]);
        $lotNumbers = StockLot::query()->where('purchase_order_id', $orderId)->orderBy('id')->pluck('lot_no')->all();
        self::assertCount(3, $lotNumbers);
        self::assertStringStartsWith('AUTO-', $lotNumbers[0]);
        self::assertStringStartsWith('AUTO-', $lotNumbers[1]);
        self::assertNotSame($lotNumbers[0], $lotNumbers[1]);
        self::assertSame('SUPPLIER-LOT', $lotNumbers[2]);

        $this->postJson('/api/receipts', [...$receipt, 'approve_order' => false])
            ->assertUnprocessable()->assertJsonValidationErrors('items');
        $this->postJson('/api/receipts', $receipt)->assertConflict();
        $this->assertDatabaseCount('receipts', 1);
        $this->getJson($options)->assertOk()->assertJsonPath('data.orders.0.id', $orderId);
    }

    public function test_purchase_order_items_default_blank_or_omitted_prices_to_zero(): void
    {
        [$buyer, $existingOrderId] = $this->documentOrder();
        $existingOrder = PurchaseOrder::query()->findOrFail($existingOrderId);
        [$firstProduct, $secondProduct] = $existingOrder->items()->orderBy('id')->pluck('product_id')->all();

        $created = $this->actingAs($buyer, 'sanctum')->postJson('/api/purchases', [
            'supplier_id' => $existingOrder->supplier_id,
            'ordered_on' => now()->toDateString(),
            'items' => [
                ['product_id' => $firstProduct, 'qty' => 2],
                ['product_id' => $secondProduct, 'qty' => 3, 'unit_cost' => ''],
            ],
        ])->assertCreated();

        $items = PurchaseOrderItem::query()->where('purchase_order_id', $created->json('data.id'))->orderBy('id')->get();
        self::assertSame(['0.00', '0.00'], $items->pluck('unit_cost')->all());
        self::assertSame(['2.000', '3.000'], $items->pluck('ordered_qty')->all());
    }

    public function test_approved_order_edit_adds_receivable_products_without_changing_existing_receipts(): void
    {
        [$creator, $orderId] = $this->documentOrder();
        $editor = $this->persistedActor($creator->branch, 'order-editor', 'order-editor@example.test', [
            'purchases.view', 'purchases.edit', 'purchases.approve', 'receipts.view', 'receipts.create',
        ]);
        $url = "/api/purchases/{$orderId}";
        $this->actingAs($editor, 'sanctum')->postJson("{$url}/approve")->assertOk();
        $receivedItem = PurchaseOrderItem::query()->where('purchase_order_id', $orderId)->orderBy('id')->firstOrFail();
        $receipt = [
            'purchase_order_id' => $orderId, 'received_on' => now()->toDateString(),
            'items' => [['purchase_order_item_id' => $receivedItem->id, 'qty' => 1, 'lot_no' => 'ORIGINAL-LOT']],
        ];
        $this->postJson('/api/receipts', $receipt)->assertCreated();

        $reader = $this->persistedActor($creator->branch, 'unapproved-editor', 'unapproved-editor@example.test', ['purchases.view', 'purchases.edit']);
        $this->actingAs($reader, 'sanctum')->getJson($url)->assertForbidden();

        $snapshot = $this->actingAs($editor, 'sanctum')->getJson($url)->assertOk()
            ->assertJsonPath('data.order.locked_header', true)
            ->assertJsonPath('data.order.items.0.locked', true)
            ->assertJsonPath('data.order.items.1.locked', false)
            ->json('data.order');
        $newProduct = Product::query()->create([
            'code' => 'NEW-LINE', 'name' => 'New product for the same order', 'unit' => 'հատ', 'purchase_price' => 0,
            'lot_control' => true, 'expiry_control' => false, 'active' => true,
        ]);
        $items = $snapshot['items'];
        $items[0]['qty'] = 3.345;
        $unreceivedId = $items[1]['id'];
        $items[1]['unit_cost'] = 8;
        $items[] = ['product_id' => $newProduct->id, 'qty' => 2];
        $payload = [...$snapshot, 'items' => $items, 'note' => 'Additional supplier items'];
        $payload['reference_no'] = 'REF-00042-B';

        $this->putJson($url, [...$payload, 'items' => array_slice($items, 1)])->assertUnprocessable();
        $tooLittle = $items;
        $tooLittle[0]['qty'] = 0.999;
        $this->putJson($url, [...$payload, 'items' => $tooLittle])->assertUnprocessable();
        $changedCost = $items;
        $changedCost[0]['unit_cost'] = 20;
        $this->putJson($url, [...$payload, 'items' => $changedCost])->assertUnprocessable();
        $this->actingAs($reader, 'sanctum')->putJson($url, $payload)->assertForbidden();

        $this->actingAs($editor, 'sanctum')->putJson($url, $payload)->assertOk();
        $this->putJson($url, $payload)->assertConflict();
        $this->assertDatabaseHas('purchase_orders', [
            'id' => $orderId, 'order_no' => $snapshot['order_no'], 'reference_no' => 'REF-00042-B',
            'status' => 'approved', 'approved_by' => $editor->id,
        ]);
        $this->assertDatabaseHas('purchase_order_items', [
            'id' => $receivedItem->id, 'ordered_qty' => 3.345, 'received_qty' => 1, 'unit_cost' => 10.99,
        ]);
        $this->assertDatabaseHas('receipt_items', ['purchase_order_item_id' => $receivedItem->id, 'qty' => 1, 'unit_cost' => 10.99]);
        $this->assertDatabaseHas('stock_lots', ['lot_no' => 'ORIGINAL-LOT', 'qty' => 1, 'unit_cost' => 10.99]);
        $this->assertDatabaseMissing('purchase_order_items', ['id' => $unreceivedId]);
        $this->assertDatabaseCount('receipts', 1);
        $this->assertDatabaseCount('stock_lots', 1);
        $this->assertDatabaseHas('audit_logs', ['entity_id' => $orderId, 'action' => 'Գնման պատվերի խմբագրում']);

        $options = $this->getJson('/api/purchasing/receipts/options')->assertOk()
            ->assertJsonPath('data.orders.0.reference_no', 'REF-00042-B')->json('data.orders.0.items');
        $newItem = collect($options)->firstWhere('product_id', $newProduct->id);
        self::assertNotNull($newItem);
        $this->postJson('/api/receipts', [
            ...$receipt, 'items' => [['purchase_order_item_id' => $newItem['id'], 'qty' => 2, 'lot_no' => 'NEW-LOT']],
        ])->assertCreated();
        $this->assertDatabaseHas('stock_lots', ['product_id' => $newProduct->id, 'purchase_order_id' => $orderId, 'qty' => 2]);
    }

    public function test_a_draft_opened_before_reference_numbers_can_still_be_saved(): void
    {
        [$creator, $orderId] = $this->documentOrder(null);
        $editor = $this->persistedActor($creator->branch, 'legacy-draft-editor', 'legacy-draft-editor@example.test', [
            'purchases.view', 'purchases.edit',
        ]);
        $url = "/api/purchases/{$orderId}";
        $before = $this->actingAs($editor, 'sanctum')->getJson($url)->assertOk()->json('data.order');
        unset($before['reference_no'], $before['revision']);
        $revision = hash('sha256', json_encode($before, JSON_THROW_ON_ERROR));

        $this->putJson($url, [...$before, 'revision' => $revision, 'note' => 'Saved from an open draft'])->assertOk();
        $this->assertDatabaseHas('purchase_orders', ['id' => $orderId, 'note' => 'Saved from an open draft', 'reference_no' => null]);
    }

    public function test_pending_order_can_be_discarded_by_its_editor_or_an_approver_without_general_delete_access(): void
    {
        [$creator, $orderId] = $this->documentOrder();
        $url = "/api/purchases/{$orderId}";
        $editPermission = Permission::query()->firstOrCreate(
            ['code' => 'purchases.edit'],
            ['title' => 'purchases.edit', 'module' => 'purchases'],
        );
        $creator->role->permissions()->attach($editPermission);
        $otherEditor = $this->persistedActor($creator->branch, 'other-editor', 'other-editor@example.test', ['purchases.view', 'purchases.edit']);
        $this->actingAs($otherEditor, 'sanctum')->getJson('/api/pages/purchases')->assertOk()->assertJsonPath('data.0.can_discard', false);
        $this->postJson("{$url}/discard", ['confirm' => true])->assertForbidden();

        $this->actingAs($creator->fresh(), 'sanctum')->getJson('/api/pages/purchases')->assertOk()
            ->assertJsonPath('data.0.can_discard', true)->assertJsonPath('data.0.can_delete', false);
        $approver = $this->persistedActor($creator->branch, 'discard-approver', 'discard-approver@example.test', [
            'purchases.view', 'purchases.edit', 'purchases.approve',
        ]);
        $this->actingAs($approver, 'sanctum')->getJson('/api/pages/purchases')->assertOk()->assertJsonPath('data.0.can_discard', true);
        $this->postJson("{$url}/discard")->assertUnprocessable()->assertJsonValidationErrors('confirm');
        $this->deleteJson($url, ['confirm' => true])->assertForbidden();

        $retained = PurchaseOrder::query()->findOrFail($orderId)->replicate();
        $retained->order_no = 'APPROVED-ORDER';
        $retained->status = 'approved';
        $retained->save();
        $this->postJson("/api/purchases/{$retained->id}/discard", ['confirm' => true])->assertConflict();
        $this->postJson("{$url}/discard", ['confirm' => true])->assertOk();
        $this->assertDatabaseMissing('purchase_orders', ['id' => $orderId]);
        $this->assertDatabaseMissing('purchase_order_items', ['purchase_order_id' => $orderId]);
        $this->assertDatabaseHas('purchase_orders', ['id' => $retained->id]);
    }

    public function test_receipt_lot_choices_are_scoped_to_the_order_products_supplier_and_warehouse(): void
    {
        [$creator, $orderId] = $this->documentOrder();
        $order = PurchaseOrder::query()->findOrFail($orderId);
        $item = $order->items()->firstOrFail();
        $otherSupplier = Supplier::query()->create(['name' => 'Other supplier', 'active' => true]);
        $otherProduct = Product::query()->create([
            'code' => 'OUTSIDE-ORDER', 'name' => 'Outside order', 'unit' => 'հատ', 'purchase_price' => 0,
            'lot_control' => true, 'expiry_control' => false, 'active' => true,
        ]);
        $expiry = now()->addMonth()->toDateString();
        $base = [
            'product_id' => $item->product_id, 'location_id' => 0, 'supplier_id' => $order->supplier_id,
            'qty' => 3, 'unit_cost' => 0, 'received_on' => now()->toDateString(), 'expires_on' => $expiry,
        ];
        foreach ([
            ['lot_no' => 'SAME-LOT'],
            ['lot_no' => 'SAME-LOT'],
            ['lot_no' => 'LEGACY-LOT', 'supplier_id' => null, 'expires_on' => null],
            ['lot_no' => 'OTHER-SUPPLIER', 'supplier_id' => $otherSupplier->id],
            ['lot_no' => 'OTHER-PRODUCT', 'product_id' => $otherProduct->id],
            ['lot_no' => 'OTHER-LOCATION', 'location_id' => 42],
        ] as $lot) {
            StockLot::query()->create([...$base, ...$lot]);
        }
        $url = "/api/purchasing/receipts/{$orderId}/lots";
        $receiver = $this->persistedActor($creator->branch, 'lot-receiver', 'lot-receiver@example.test', ['receipts.view', 'receipts.create']);
        $this->actingAs($receiver, 'sanctum')->getJson($url)->assertForbidden();
        $approver = $this->persistedActor($creator->branch, 'lot-approver', 'lot-approver@example.test', [
            'receipts.view', 'receipts.create', 'purchases.view', 'purchases.approve',
        ]);
        $this->actingAs($approver, 'sanctum')->getJson($url)->assertOk()->assertJsonCount(2, 'data');
        $this->postJson("/api/purchases/{$orderId}/approve")->assertOk();
        $this->actingAs($receiver, 'sanctum')->getJson($url)->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.lot_no', 'SAME-LOT')->assertJsonPath('data.0.expires_on', $expiry)
            ->assertJsonPath('data.0.supplier', $order->supplier->name)
            ->assertJsonPath('data.1.lot_no', 'LEGACY-LOT')->assertJsonPath('data.1.expires_on', null)
            ->assertJsonPath('data.1.supplier', null);
    }

    private function documentOrder(?string $referenceNo = '00042/Ա'): array
    {
        $central = Branch::query()->create(['name' => 'Central', 'code' => 'CENTRAL', 'active' => true]);
        $actor = $this->persistedActor($central, 'pdf-buyer', 'pdf-buyer@example.test', ['purchases.view', 'purchases.create', 'purchases.approve', 'purchases.export']);
        $actor->update(['name' => 'PDF buyer']);
        $supplier = Supplier::query()->create(['name' => 'Հայկական մատակարար', 'tax_id' => '12345678', 'address' => 'Երևան, Կոմիտաս 12', 'active' => true]);
        $items = [];
        foreach ([['PDF-001', 2.345, 10.99], [null, 0.001, 5.00]] as [$code, $qty, $cost]) {
            $product = Product::query()->create(['code' => $code, 'name' => 'Լաբորատոր նյութ', 'unit' => 'հատ', 'purchase_price' => 999, 'lot_control' => false, 'expiry_control' => false, 'active' => true]);
            $items[] = ['product_id' => $product->id, 'qty' => $qty, 'unit_cost' => $cost];
        }
        $response = $this->actingAs($actor->fresh(), 'sanctum')->postJson('/api/purchases', [
            'supplier_id' => $supplier->id, 'ordered_on' => '2026-10-10', 'expected_on' => null,
            'reference_no' => $referenceNo,
            'note' => "Առաքել կենտրոնական պահեստ։\n<test> & տվյալներ", 'items' => $items,
        ])->assertCreated()->assertJsonPath('data.reference_no', $referenceNo);

        return [$actor->fresh(), (int) $response->json('data.id')];
    }

    private function centralActor(Branch $branch): User
    {
        $role = Role::query()->create(['name' => 'admin', 'title' => 'Համակարգի ադմինիստրատոր']);
        foreach (['purchases.create', 'purchases.approve', 'receipts.create'] as $code) {
            Permission::query()->create(['code' => $code, 'title' => $code, 'module' => explode('.', $code)[0]]);
        }

        $actor = new User(['active' => true, 'branch_id' => $branch->id]);
        $actor->setAttribute('id', 1);
        $actor->setRelation('branch', $branch);
        $actor->setRelation('role', $role);

        return $actor;
    }

    /** @param list<string> $permissions */
    private function persistedActor(Branch $branch, string $roleName, string $email, array $permissions): User
    {
        $role = Role::query()->create(['name' => $roleName, 'title' => $roleName]);
        foreach ($permissions as $code) {
            $permission = Permission::query()->firstOrCreate(
                ['code' => $code],
                ['title' => $code, 'module' => explode('.', $code)[0]],
            );
            $role->permissions()->attach($permission);
        }

        return User::query()->create([
            'name' => $roleName,
            'email' => $email,
            'password' => 'test-password',
            'role_id' => $role->id,
            'branch_id' => $branch->id,
            'active' => true,
        ]);
    }

    private function createSchema(): void
    {
        Schema::create('branches', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('code');
            $table->boolean('active');
        });
        Schema::create('roles', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('title');
        });
        Schema::create('permissions', function (Blueprint $table): void {
            $table->id();
            $table->string('code')->unique();
            $table->string('title');
            $table->string('module');
        });
        Schema::create('role_permissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('role_id');
            $table->unsignedBigInteger('permission_id');
            $table->primary(['role_id', 'permission_id']);
        });
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->unsignedBigInteger('role_id');
            $table->unsignedBigInteger('branch_id');
            $table->boolean('active');
        });
        Schema::create('categories', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });
        Schema::create('suppliers', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            foreach (['tax_id', 'address', 'contact_name', 'phone', 'email', 'contract_no'] as $column) {
                $table->string($column)->nullable();
            }
            $table->boolean('active');
        });
        Schema::create('products', function (Blueprint $table): void {
            $table->id();
            $table->string('code')->nullable();
            $table->string('name');
            $table->string('unit');
            $table->decimal('purchase_price', 14, 2)->default(0);
            $table->unsignedBigInteger('category_id')->nullable();
            $table->unsignedBigInteger('supplier_id')->nullable();
            $table->decimal('min_qty', 12, 3)->default(0);
            $table->decimal('optimal_qty', 12, 3)->default(0);
            $table->decimal('max_qty', 12, 3)->default(0);
            $table->boolean('lot_control');
            $table->boolean('expiry_control');
            $table->boolean('active');
        });
        Schema::create('purchase_orders', function (Blueprint $table): void {
            $table->id();
            $table->string('order_no');
            $table->unsignedBigInteger('supplier_id');
            $table->string('status');
            $table->date('ordered_on');
            $table->date('expected_on')->nullable();
            $table->unsignedBigInteger('created_by');
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->dateTime('approved_at')->nullable();
            $table->text('note')->nullable();
            $table->dateTime('created_at')->nullable();
        });
        Schema::create('purchase_order_items', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('purchase_order_id');
            $table->unsignedBigInteger('product_id');
            $table->decimal('ordered_qty', 12, 3);
            $table->decimal('received_qty', 12, 3);
            $table->decimal('unit_cost', 14, 2);
        });
        Schema::create('receipts', function (Blueprint $table): void {
            $table->id();
            $table->string('receipt_no');
            $table->unsignedBigInteger('purchase_order_id')->nullable();
            $table->unsignedBigInteger('supplier_id');
            $table->string('invoice_no')->nullable();
            $table->string('contract_no')->nullable();
            $table->unsignedBigInteger('received_by');
            $table->date('received_on');
            $table->text('note')->nullable();
            $table->dateTime('created_at')->nullable();
        });
        Schema::create('receipt_items', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('receipt_id');
            $table->unsignedBigInteger('purchase_order_item_id')->nullable();
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('lot_id')->nullable();
            $table->decimal('qty', 12, 3);
            $table->decimal('unit_cost', 14, 2);
        });
        Schema::create('stock_lots', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('purchase_order_id')->nullable();
            $table->unsignedBigInteger('location_id');
            $table->string('lot_no');
            $table->date('expires_on')->nullable();
            $table->date('received_on');
            $table->unsignedBigInteger('supplier_id')->nullable();
            $table->decimal('unit_cost', 14, 2);
            $table->string('bin_location')->nullable();
            $table->decimal('qty', 12, 3);
        });
        Schema::create('movements', function (Blueprint $table): void {
            $table->id();
            $table->string('movement_no');
            $table->string('type');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('lot_id');
            $table->unsignedBigInteger('from_location')->nullable();
            $table->unsignedBigInteger('to_location')->nullable();
            $table->decimal('qty', 12, 3);
            $table->decimal('unit_cost', 14, 4);
            $table->string('reference');
            $table->string('reason');
            $table->unsignedBigInteger('actor_id');
            $table->dateTime('happened_at');
            $table->dateTime('created_at')->nullable();
        });
        Schema::create('stock_requests', function (Blueprint $table): void {
            $table->id();
            $table->string('request_no');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('requested_by');
            $table->string('status');
            $table->string('urgency');
            $table->text('reason')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->unsignedBigInteger('sent_by')->nullable();
            $table->unsignedBigInteger('received_by')->nullable();
            $table->dateTime('sent_at')->nullable();
            $table->dateTime('received_at')->nullable();
            $table->dateTime('created_at')->nullable();
        });
        Schema::create('request_items', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('request_id');
            $table->unsignedBigInteger('product_id');
            $table->decimal('requested_qty', 12, 3);
            $table->decimal('approved_qty', 12, 3);
            $table->string('note')->nullable();
        });
        Schema::create('transfers', function (Blueprint $table): void {
            $table->id();
            $table->string('transfer_no');
            $table->unsignedBigInteger('from_branch');
            $table->unsignedBigInteger('to_branch');
            $table->string('status');
        });
        Schema::create('transfer_items', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('transfer_id');
            $table->unsignedBigInteger('product_id');
            $table->decimal('qty', 12, 3);
        });
        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('actor_id');
            $table->string('action');
            $table->string('entity');
            $table->unsignedBigInteger('entity_id')->nullable();
            $table->json('before_data')->nullable();
            $table->json('after_data')->nullable();
            $table->string('ip_address')->nullable();
            $table->dateTime('created_at')->nullable();
        });
    }
}

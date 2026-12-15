<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Movement;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Role;
use App\Models\StockLot;
use App\Models\Transfer;
use App\Models\TransferItem;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class StockConsumptionApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createSchema();
    }

    protected function tearDown(): void
    {
        foreach ([
            'audit_logs', 'movements', 'stock_lots', 'transfer_items', 'transfers', 'products',
            'role_permissions', 'permissions', 'users', 'roles', 'branches',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_branch_stock_list_and_export_show_only_current_or_historical_branch_products(): void
    {
        $central = Branch::query()->create(['name' => 'Central', 'code' => 'CENTRAL', 'active' => true]);
        $branch = Branch::query()->create(['name' => 'Erebuni', 'code' => 'EREB', 'active' => true]);
        $other = Branch::query()->create(['name' => 'Gyumri', 'code' => 'GYUM', 'active' => true]);
        $actor = $this->branchUser($branch, 10);
        $actor->role->permissions->push(new Permission(['code' => 'stock.view']), new Permission(['code' => 'stock.export']));
        $this->actingAs($actor, 'sanctum');

        foreach (['Available', 'Depleted', 'Received earlier', 'Sent earlier', 'Other branch', 'Pending dispatch', 'Pending transfer', 'Never stocked'] as $name) {
            $products[$name] = Product::query()->create(['code' => 'STOCK-'.$name, 'name' => $name, 'unit' => 'հատ']);
        }
        $expiry = now()->addMonth()->toDateString();
        $this->lot($products['Available'], $branch->id, 'LOCAL-1', 1.5, $expiry);
        $this->lot($products['Available'], $branch->id, 'LOCAL-2', 2, $expiry);
        $this->lot($products['Available'], $other->id, 'OTHER-1', 50, $expiry);
        $this->lot($products['Depleted'], $branch->id, 'ZERO', 0, $expiry);
        $this->lot($products['Other branch'], $other->id, 'OTHER-2', 5, $expiry);
        foreach ([
            ['Received earlier', 'branch_in', 0, $branch->id],
            ['Sent earlier', 'transfer_sent', $branch->id, $other->id],
            ['Other branch', 'branch_in', 0, $other->id],
            ['Pending dispatch', 'branch_out', 0, $branch->id],
            ['Pending transfer', 'transfer_sent', $other->id, $branch->id],
        ] as [$name, $type, $from, $to]) {
            Movement::query()->create([
                'movement_no' => 'MOV-'.$name, 'type' => $type, 'product_id' => $products[$name]->id,
                'from_location' => $from, 'to_location' => $to, 'qty' => 1, 'unit_cost' => 100,
                'reason' => '', 'actor_id' => $actor->id, 'happened_at' => now(),
            ]);
        }

        $data = $this->getJson('/api/pages/stock')->assertOk()->assertJsonPath('pagination.total', 4)->json('data');
        self::assertSame(['Available', 'Depleted', 'Received earlier', 'Sent earlier'], array_column($data, 'name'));
        self::assertSame([3.5, 0.0, 0.0, 0.0], array_map('floatval', array_column($data, 'quantity')));
        $this->getJson('/api/pages/stock?search=Pending')->assertOk()->assertJsonPath('pagination.total', 0);
        foreach (['csv', 'xlsx'] as $format) {
            $export = $this->get('/api/pages/stock/export?format='.$format)->assertOk()->streamedContent();
            self::assertStringContainsString('Received earlier', $export);
            self::assertStringNotContainsString('Other branch', $export);
            self::assertStringNotContainsString('Pending transfer', $export);
        }

        $actor->branch_id = $central->id;
        $actor->setRelation('branch', $central);
        $this->getJson('/api/pages/stock')->assertOk()->assertJsonPath('pagination.total', 8);
    }

    public function test_branch_consumption_uses_fefo_and_rejects_reserved_or_excess_quantity(): void
    {
        Branch::query()->create(['name' => 'Central', 'code' => 'CENTRAL', 'active' => true]);
        $branch = Branch::query()->create(['name' => 'Erebuni', 'code' => 'EREB', 'active' => true]);
        $product = Product::query()->create([
            'code' => 'USE-001', 'name' => 'FEFO consumption product', 'unit' => 'հատ',
            'purchase_price' => 100, 'lot_control' => true, 'expiry_control' => true, 'active' => true,
        ]);
        $nearLot = $this->lot($product, (int) $branch->id, 'NEAR', 2, now()->addMonths(2)->toDateString());
        $farLot = $this->lot($product, (int) $branch->id, 'FAR', 4, now()->addMonths(5)->toDateString());
        $reservation = Transfer::query()->create([
            'transfer_no' => 'TR-RESERVED', 'from_branch' => $branch->id, 'to_branch' => 1, 'status' => 'approved',
        ]);
        TransferItem::query()->create(['transfer_id' => $reservation->id, 'product_id' => $product->id, 'qty' => 2]);
        $actor = $this->branchUser($branch, 10);
        $this->actingAs($actor, 'sanctum');

        $this->postJson('/api/stock/consume', [
            'product_id' => $product->id, 'qty' => 3, 'location_id' => $branch->id, 'issue_type' => 'usage',
        ])->assertOk();

        self::assertEquals(0.0, (float) $nearLot->fresh()->qty);
        self::assertEquals(3.0, (float) $farLot->fresh()->qty);
        self::assertSame(['NEAR', 'FAR'], Movement::query()->orderBy('id')->get()->map(fn (Movement $movement) => $movement->lot->lot_no)->all());
        self::assertSame((int) $branch->id, (int) Movement::query()->firstOrFail()->from_location);
        self::assertSame('usage', Movement::query()->firstOrFail()->reason);

        $this->postJson('/api/stock/consume', [
            'product_id' => $product->id, 'qty' => 2, 'issue_type' => 'usage',
        ])->assertUnprocessable();

        $reservation->update(['status' => 'cancelled']);
        $this->postJson('/api/stock/consume', [
            'product_id' => $product->id, 'qty' => 4, 'issue_type' => 'usage',
        ])->assertUnprocessable();

        self::assertEquals(0.0, (float) $nearLot->fresh()->qty);
        self::assertEquals(3.0, (float) $farLot->fresh()->qty);
        self::assertSame(2, Movement::query()->count());
    }

    public function test_consumption_rejects_unrepresentable_quantity_and_preserves_stock(): void
    {
        $branch = Branch::query()->create(['name' => 'Erebuni', 'code' => 'EREB', 'active' => true]);
        $product = Product::query()->create([
            'code' => 'USE-PRECISION', 'name' => 'Fractional stock', 'unit' => 'լիտր',
            'purchase_price' => 100, 'lot_control' => true, 'expiry_control' => true, 'active' => true,
        ]);
        $lot = $this->lot($product, (int) $branch->id, 'PRECISION', 1, now()->addMonth()->toDateString());
        $this->actingAs($this->branchUser($branch, 10), 'sanctum');

        $this->postJson('/api/stock/consume', [
            'product_id' => $product->id, 'qty' => '0.000001', 'issue_type' => 'usage',
        ])->assertUnprocessable()->assertJsonValidationErrors('qty');

        self::assertSame('1.000', $lot->fresh()->qty);
        self::assertSame(0, Movement::query()->count());

        $this->postJson('/api/stock/consume', [
            'product_id' => $product->id, 'qty' => '0.001', 'issue_type' => 'usage',
        ])->assertOk();

        self::assertSame('0.999', $lot->fresh()->qty);
        self::assertSame('0.001', Movement::query()->sole()->qty);
    }

    public function test_stock_adjustment_rejects_increasing_an_expired_lot_but_allows_reducing_it(): void
    {
        $central = Branch::query()->create(['name' => 'Central', 'code' => 'CENTRAL', 'active' => true]);
        $branch = Branch::query()->create(['name' => 'Erebuni', 'code' => 'EREB', 'active' => true]);
        $product = Product::query()->create([
            'code' => 'ADJUST-EXPIRY', 'name' => 'Expired adjustment item', 'unit' => 'հատ',
            'purchase_price' => 100, 'lot_control' => true, 'expiry_control' => true, 'active' => true,
        ]);
        $lot = $this->lot($product, (int) $branch->id, 'EXPIRED', 5, now()->subDay()->toDateString());
        $actor = $this->branchUser($central, 10);
        $actor->role->permissions->push(new Permission(['code' => 'stock.edit']));
        $this->actingAs($actor, 'sanctum');
        $data = ['product_id' => $product->id, 'location_id' => $branch->id, 'lot_id' => $lot->id, 'reason' => 'Physical stock correction'];

        $this->postJson('/api/stock/adjust', [...$data, 'delta_qty' => 1])->assertUnprocessable();
        self::assertEquals(5.0, (float) $lot->fresh()->qty);
        self::assertSame(0, Movement::query()->count());

        $this->postJson('/api/stock/adjust', [...$data, 'delta_qty' => -1])->assertOk();
        self::assertEquals(4.0, (float) $lot->fresh()->qty);
        self::assertEquals(1.0, (float) Movement::query()->sole()->qty);
    }

    public function test_central_stock_adjustment_requires_the_canonical_zero_location(): void
    {
        $central = Branch::query()->create(['name' => 'Central', 'code' => 'CENTRAL', 'active' => true]);
        $product = Product::query()->create([
            'code' => 'CENTRAL-LOCATION', 'name' => 'Canonical central stock', 'unit' => 'հատ',
            'purchase_price' => 100, 'lot_control' => true, 'expiry_control' => false, 'active' => true,
        ]);
        $actor = $this->branchUser($central, 10);
        $actor->role->permissions->push(new Permission(['code' => 'stock.edit']));
        $this->actingAs($actor, 'sanctum');
        $data = ['product_id' => $product->id, 'lot_no' => 'CENTRAL-LOT', 'delta_qty' => 1, 'reason' => 'Physical stock correction'];

        $this->postJson('/api/stock/adjust', [...$data, 'location_id' => $central->id])->assertUnprocessable();
        self::assertSame(0, StockLot::query()->count());
        self::assertSame(0, Movement::query()->count());

        $this->postJson('/api/stock/adjust', [...$data, 'location_id' => 0])->assertOk();
        self::assertSame(0, (int) StockLot::query()->sole()->location_id);
        self::assertSame('CENTRAL-LOT', StockLot::query()->sole()->lot_no);
        self::assertSame(0.0, (float) StockLot::query()->sole()->unit_cost);
        self::assertSame(0, (int) Movement::query()->sole()->to_location);
        self::assertSame(0.0, (float) Movement::query()->sole()->unit_cost);
    }

    public function test_stock_adjustment_assigns_a_distinct_number_when_new_lot_number_is_blank_or_omitted(): void
    {
        $central = Branch::query()->create(['name' => 'Central', 'code' => 'CENTRAL', 'active' => true]);
        $branch = Branch::query()->create(['name' => 'Erebuni', 'code' => 'EREB', 'active' => true]);
        $product = Product::query()->create([
            'code' => 'OPENING', 'name' => 'Opening stock item', 'unit' => 'հատ',
            'lot_control' => true, 'expiry_control' => true,
        ]);
        $actor = $this->branchUser($central, 10);
        $actor->role->permissions->push(new Permission(['code' => 'stock.edit']));
        $this->actingAs($actor, 'sanctum');
        $data = ['product_id' => $product->id, 'location_id' => $branch->id, 'delta_qty' => 7, 'reason' => 'Opening stock'];

        $this->postJson('/api/stock/adjust', $data)->assertUnprocessable()->assertJsonValidationErrors('expires_on');

        $data['expires_on'] = now()->addMonth()->toDateString();
        $this->postJson('/api/stock/adjust', $data)->assertOk();
        $this->postJson('/api/stock/adjust', [...$data, 'lot_no' => ''])->assertOk();

        $lots = StockLot::query()->orderBy('id')->get();
        self::assertCount(2, $lots);
        self::assertNotSame($lots[0]->lot_no, $lots[1]->lot_no);
        foreach ($lots as $lot) {
            self::assertStringStartsWith('AUTO-', $lot->lot_no);
            self::assertSame('7.000', $lot->qty);
            self::assertSame((int) $branch->id, (int) $lot->location_id);
        }
        self::assertSame($lots->modelKeys(), Movement::query()->orderBy('id')->pluck('lot_id')->all());
    }

    private function lot(Product $product, int $location, string $lotNo, float $quantity, string $expiresOn): StockLot
    {
        return StockLot::query()->create([
            'product_id' => $product->id, 'location_id' => $location, 'lot_no' => $lotNo,
            'expires_on' => $expiresOn, 'received_on' => now()->subDays(2)->toDateString(),
            'unit_cost' => 100, 'qty' => $quantity,
        ]);
    }

    private function branchUser(Branch $branch, int $id): User
    {
        $role = Role::query()->create(['name' => 'branch', 'title' => 'Մասնաճյուղի պատասխանատու']);
        $permission = Permission::query()->create([
            'code' => 'stock.create', 'title' => 'Պաշարի ելք', 'module' => 'stock',
        ]);
        $role->setRelation('permissions', collect([$permission]));

        $user = new User(['name' => 'Branch user', 'email' => 'branch@example.test', 'active' => true, 'branch_id' => $branch->id]);
        $user->setAttribute('id', $id);
        $user->setRelation('branch', $branch);
        $user->setRelation('role', $role);

        return $user;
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
            $table->string('password')->nullable();
            $table->unsignedBigInteger('role_id')->nullable();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->boolean('active')->default(true);
        });
        Schema::create('products', function (Blueprint $table): void {
            $table->id();
            $table->string('code');
            $table->string('name');
            $table->string('unit');
            $table->decimal('min_qty', 12, 3)->default(0);
            $table->decimal('purchase_price', 14, 2)->default(0);
            $table->boolean('lot_control')->default(false);
            $table->boolean('expiry_control')->default(false);
            $table->boolean('active')->default(true);
        });
        Schema::create('stock_lots', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('location_id');
            $table->string('lot_no');
            $table->date('expires_on')->nullable();
            $table->date('received_on');
            $table->string('bin_location')->nullable();
            $table->decimal('unit_cost', 14, 2)->default(0);
            $table->decimal('qty', 12, 3)->default(0);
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
        Schema::create('movements', function (Blueprint $table): void {
            $table->id();
            $table->string('movement_no');
            $table->string('type');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('lot_id')->nullable();
            $table->unsignedBigInteger('from_location')->nullable();
            $table->unsignedBigInteger('to_location')->nullable();
            $table->decimal('qty', 12, 3);
            $table->decimal('unit_cost', 14, 4);
            $table->string('reference')->nullable();
            $table->text('reason');
            $table->unsignedBigInteger('actor_id');
            $table->timestamp('happened_at');
            $table->timestamp('created_at')->nullable();
        });
        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('action');
            $table->string('entity');
            $table->unsignedBigInteger('entity_id')->nullable();
            $table->json('before_data')->nullable();
            $table->json('after_data')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }
}

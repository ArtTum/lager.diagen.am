<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Movement;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Role;
use App\Models\StockLot;
use App\Models\User;
use App\Services\StockService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class StockMatrixApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createSchema();
    }

    protected function tearDown(): void
    {
        foreach (['movements', 'stock_lots', 'products', 'role_permissions', 'permissions', 'users', 'roles', 'branches'] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_central_matrix_aggregates_lots_and_returns_all_active_locations(): void
    {
        $central = Branch::query()->create(['name' => 'Central', 'code' => 'CENTRAL', 'active' => true]);
        $erebuni = Branch::query()->create(['name' => 'Erebuni', 'code' => 'EREB', 'active' => true]);
        $inactive = Branch::query()->create(['name' => 'Inactive', 'code' => 'OFF', 'active' => false]);
        $role = $this->roleWithStockView();
        $actor = User::query()->create([
            'name' => 'Central storekeeper', 'email' => 'central@example.test', 'password' => 'password',
            'role_id' => $role->id, 'branch_id' => $central->id, 'active' => true,
        ]);
        $this->actingAs($actor, 'sanctum');

        $product = Product::query()->create(['code' => 'DIS-055', 'name' => 'Disinfectant', 'unit' => 'լիտր', 'active' => true]);
        Product::query()->create(['code' => 'DIS-OFF', 'name' => 'Inactive product', 'unit' => 'հատ', 'active' => false]);
        $this->lot((int) $product->id, 0, 2.5);
        $this->lot((int) $product->id, 0, 1.5);
        $this->lot((int) $product->id, (int) $erebuni->id, 7);
        $this->lot((int) $product->id, (int) $inactive->id, 99);

        $this->getJson('/api/stock/matrix')
            ->assertOk()
            ->assertJsonPath('locations.0.id', 0)
            ->assertJsonPath('locations.0.name', 'Կենտրոնական պահեստ')
            ->assertJsonPath('locations.1.id', $erebuni->id)
            ->assertJsonMissing(['name' => 'Inactive'])
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0.quantities.0', 4)
            ->assertJsonPath('data.0.quantities.'.$erebuni->id, 7)
            ->assertJsonPath('data.0.total', 11);
    }

    public function test_branch_matrix_only_exposes_its_location_and_search_pagination(): void
    {
        $central = Branch::query()->create(['name' => 'Central', 'code' => 'CENTRAL', 'active' => true]);
        $erebuni = Branch::query()->create(['name' => 'Erebuni', 'code' => 'EREB', 'active' => true]);
        $gyumri = Branch::query()->create(['name' => 'Gyumri', 'code' => 'GYUM', 'active' => true]);
        $role = $this->roleWithStockView();
        $actor = User::query()->create([
            'name' => 'Branch storekeeper', 'email' => 'branch@example.test', 'password' => 'password',
            'role_id' => $role->id, 'branch_id' => $erebuni->id, 'active' => true,
        ]);
        $this->actingAs($actor, 'sanctum');

        for ($index = 1; $index <= 6; $index++) {
            $product = Product::query()->create([
                'code' => sprintf('ITEM-%02d', $index), 'name' => sprintf('Item %02d', $index), 'unit' => 'հատ', 'active' => true,
            ]);
            $this->lot((int) $product->id, (int) $central->id, 100 + $index);
            $this->lot((int) $product->id, (int) $erebuni->id, $index);
            $this->lot((int) $product->id, (int) $gyumri->id, 200 + $index);
        }

        $unrelated = Product::query()->create(['code' => 'ITEM-00', 'name' => 'Item 00 other branch', 'unit' => 'հատ']);
        $this->lot($unrelated->id, $gyumri->id, 10);
        $depleted = Product::query()->create(['code' => 'ITEM-07', 'name' => 'Item 07 depleted', 'unit' => 'հատ']);
        $this->lot($depleted->id, $erebuni->id, 0);
        $received = Product::query()->create(['code' => 'ITEM-08', 'name' => 'Item 08 received', 'unit' => 'հատ']);
        $pending = Product::query()->create(['code' => 'ITEM-09', 'name' => 'Item 09 in transit', 'unit' => 'հատ']);
        foreach ([[$received, 'branch_in'], [$pending, 'branch_out']] as [$product, $type]) {
            Movement::query()->create([
                'product_id' => $product->id, 'type' => $type, 'from_location' => 0, 'to_location' => $erebuni->id, 'qty' => 3,
            ]);
        }

        $this->getJson('/api/stock/matrix?per_page=5&page=2&search=ITEM-')
            ->assertOk()
            ->assertJsonCount(1, 'locations')
            ->assertJsonPath('locations.0.id', $erebuni->id)
            ->assertJsonPath('pagination.current_page', 2)
            ->assertJsonPath('pagination.last_page', 2)
            ->assertJsonPath('pagination.total', 8)
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.code', 'ITEM-06')
            ->assertJsonPath('data.0.quantities.'.$erebuni->id, 6)
            ->assertJsonPath('data.0.total', 6)
            ->assertJsonPath('data.1.code', 'ITEM-07')
            ->assertJsonPath('data.1.total', 0)
            ->assertJsonPath('data.2.code', 'ITEM-08')
            ->assertJsonPath('data.2.total', 0)
            ->assertJsonMissingPath('data.0.quantities.'.$central->id)
            ->assertJsonMissingPath('data.0.quantities.'.$gyumri->id);

        $this->getJson('/api/stock/matrix?search=ITEM-00')->assertOk()->assertJsonPath('pagination.total', 0);
        $csv = $this->get('/api/stock/matrix/export?search=ITEM-')->assertOk()->streamedContent();
        self::assertStringContainsString('ITEM-07', $csv);
        self::assertStringContainsString('ITEM-08', $csv);
        self::assertStringNotContainsString('ITEM-00', $csv);
        self::assertStringNotContainsString('ITEM-09', $csv);
        self::assertStringNotContainsString('Gyumri', $csv);
    }

    public function test_matrix_export_includes_each_product_once_across_chunks_with_names_out_of_id_order(): void
    {
        $central = Branch::query()->create(['name' => 'Central', 'code' => 'CENTRAL', 'active' => true]);
        $actor = new User(['active' => true, 'branch_id' => $central->id]);
        $actor->setRelation('branch', $central);
        $codes = [];
        for ($index = 1; $index <= 501; $index++) {
            $code = sprintf('EXPORT-%03d', $index);
            $codes[] = $code;
            Product::query()->create([
                'code' => $code, 'name' => sprintf('Product %03d', 502 - $index), 'unit' => 'հատ', 'active' => true,
            ]);
        }
        Product::query()->create(['code' => 'OTHER', 'name' => 'Other', 'unit' => 'հատ', 'active' => true]);
        Product::query()->create(['code' => 'EXPORT-OFF', 'name' => 'Inactive', 'unit' => 'հատ', 'active' => false]);
        $exported = [];

        app(StockService::class)->eachMatrixExportRow($actor, 'EXPORT-', function (array $row) use (&$exported): void {
            $exported[] = $row[0];
        });

        self::assertCount(501, $exported);
        self::assertSame($codes, array_values(array_unique($exported)));
    }

    private function roleWithStockView(): Role
    {
        $role = Role::query()->create(['name' => 'stock_test', 'title' => 'Stock access']);
        foreach (['stock.view' => 'View stock', 'stock.export' => 'Export stock'] as $code => $title) {
            $role->permissions()->attach(Permission::query()->create(['code' => $code, 'title' => $title, 'module' => 'stock']));
        }

        return $role;
    }

    private function lot(int $productId, int $locationId, float $qty): void
    {
        StockLot::query()->create(['product_id' => $productId, 'location_id' => $locationId, 'lot_no' => 'LOT-'.bin2hex(random_bytes(3)), 'qty' => $qty]);
    }

    private function createSchema(): void
    {
        Schema::create('branches', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('code');
            $table->boolean('active')->default(true);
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
            $table->boolean('active')->default(true);
        });
        Schema::create('stock_lots', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('location_id');
            $table->string('lot_no');
            $table->decimal('qty', 12, 3)->default(0);
        });
        Schema::create('movements', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->string('type');
            $table->unsignedBigInteger('from_location')->nullable();
            $table->unsignedBigInteger('to_location')->nullable();
            $table->decimal('qty', 12, 3);
        });
    }
}

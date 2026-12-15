<?php

namespace Tests\Feature;

use App\Events\DataChanged;
use App\Models\AuditLog;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\ProductDeletionService;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ProductPermanentDeletionApiTest extends TestCase
{
    private const REFERENCE_TABLES = [
        'stock_lots', 'movements', 'purchase_order_items', 'receipt_items', 'request_items',
        'transfer_items', 'transfers', 'returns', 'inventory_lines',
    ];

    private Product $product;

    private Product $other;

    private Product $active;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createSchema();
        $this->product = Product::query()->create([
            'code' => 'REMOVE-ME', 'barcode' => 'REMOVE-BARCODE', 'name' => 'Unused inactive product',
            'unit' => 'pcs', 'purchase_price' => 25.5, 'min_qty' => 1, 'optimal_qty' => 2, 'max_qty' => 3, 'active' => false,
        ]);
        $this->other = Product::query()->create(['code' => 'KEEP-INACTIVE', 'name' => 'Other inactive', 'unit' => 'pcs', 'active' => false]);
        $this->active = Product::query()->create(['code' => 'KEEP-ACTIVE', 'name' => 'Active product', 'unit' => 'pcs', 'active' => true]);
        $this->actor = $this->actingWithPermissions(['products.view', 'products.export', 'products.delete']);
        Event::fake([DataChanged::class]);
    }

    protected function tearDown(): void
    {
        Product::flushEventListeners();
        AuditLog::flushEventListeners();
        foreach (['audit_logs', ...self::REFERENCE_TABLES, 'products', 'categories', 'suppliers', 'users'] as $table) {
            Schema::dropIfExists($table);
        }
        parent::tearDown();
    }

    public function test_only_the_unused_inactive_product_is_deleted_with_a_complete_audit_snapshot(): void
    {
        $snapshot = $this->product->fresh()->getAttributes();
        $prior = AuditLog::query()->create([
            'actor_id' => 1, 'action' => 'Earlier product change', 'entity' => 'products', 'entity_id' => $this->product->id,
            'before_data' => ['name' => 'Old value'], 'after_data' => ['name' => $this->product->name], 'created_at' => now(),
        ]);
        foreach (self::REFERENCE_TABLES as $table) {
            DB::table($table)->insert(['product_id' => $this->other->id]);
        }

        $this->deleteJson($this->endpoint(), ['confirm' => true])->assertOk();

        $this->assertDatabaseMissing('products', ['id' => $this->product->id]);
        $this->assertDatabaseHas('products', ['id' => $this->other->id, 'active' => false]);
        $this->assertDatabaseHas('products', ['id' => $this->active->id, 'active' => true]);
        foreach (self::REFERENCE_TABLES as $table) {
            $this->assertDatabaseCount($table, 1);
            $this->assertDatabaseHas($table, ['product_id' => $this->other->id]);
        }
        $this->assertDatabaseCount('audit_logs', 2);
        self::assertSame(['name' => 'Old value'], $prior->fresh()->before_data);
        $audit = AuditLog::query()->where('action', 'Ապրանքը վերջնական ջնջվեց')->sole();
        self::assertSame($snapshot, $audit->before_data);
        self::assertNull($audit->after_data);
        self::assertSame('products', $audit->entity);
        self::assertSame($this->product->id, $audit->entity_id);
        self::assertSame(1, $audit->actor_id);
        self::assertSame('127.0.0.1', $audit->ip_address);
        Event::assertDispatchedTimes(DataChanged::class, 1);

        foreach ([[], ['activity' => 'active'], ['activity' => 'inactive'], ['activity' => 'all']] as $filters) {
            $response = $this->getJson('/api/pages/products?'.http_build_query($filters))->assertOk();
            self::assertNotContains($this->product->id, array_column($response->json('data'), 'id'));
        }
        foreach (['active', 'inactive', 'all'] as $activity) {
            foreach (['csv', 'xlsx'] as $format) {
                $content = $this->getJson('/api/pages/products/export?'.http_build_query(compact('activity', 'format')))
                    ->assertOk()->streamedContent();
                self::assertFalse(str_contains($content, 'REMOVE-ME'));
                self::assertFalse(str_contains($content, 'Unused inactive product'));
            }
        }
        $this->getJson('/api/catalog/products/'.$this->product->id)->assertNotFound();
        $this->deleteJson($this->endpoint(), ['confirm' => true])->assertNotFound();
        $this->assertDatabaseCount('audit_logs', 2);
    }

    #[DataProvider('referenceTables')]
    public function test_every_product_reference_blocks_deletion_without_attempting_a_delete(string $table): void
    {
        DB::table($table)->insert(['product_id' => $this->product->id]);
        $deletes = 0;
        Product::deleting(static function () use (&$deletes): void { $deletes++; });

        $this->deleteJson($this->endpoint(), ['confirm' => true])->assertUnprocessable()->assertJsonValidationErrors('product');

        self::assertSame(0, $deletes);
        $this->assertDatabaseHas('products', ['id' => $this->product->id, 'active' => false]);
        $this->assertDatabaseHas($table, ['product_id' => $this->product->id]);
        $this->assertDatabaseCount('audit_logs', 0);
        Event::assertNotDispatched(DataChanged::class);
        if ($table === 'stock_lots') {
            $this->assertDatabaseHas('stock_lots', ['product_id' => $this->product->id, 'qty' => 0]);
        }
    }

    public static function referenceTables(): array
    {
        return array_combine(self::REFERENCE_TABLES, array_map(static fn ($table): array => [$table], self::REFERENCE_TABLES));
    }

    public function test_active_products_are_rejected(): void
    {
        $this->deleteJson($this->endpoint($this->active->id), ['confirm' => true])
            ->assertUnprocessable()->assertJsonValidationErrors('product');
        $this->assertDatabaseHas('products', ['id' => $this->active->id, 'active' => true]);
        $this->assertDatabaseCount('audit_logs', 0);
        Event::assertNotDispatched(DataChanged::class);
    }

    #[DataProvider('invalidConfirmations')]
    public function test_confirmation_must_be_an_accepted_boolean(array $payload): void
    {
        $this->deleteJson($this->endpoint(), $payload)->assertUnprocessable()->assertJsonValidationErrors('confirm');
        $this->assertDatabaseHas('products', ['id' => $this->product->id]);
        $this->assertDatabaseCount('audit_logs', 0);
        Event::assertNotDispatched(DataChanged::class);
    }

    public static function invalidConfirmations(): array
    {
        return [
            'omitted' => [[]], 'false' => [['confirm' => false]], 'null' => [['confirm' => null]],
            'zero' => [['confirm' => 0]], 'blank' => [['confirm' => '']], 'nonboolean yes' => [['confirm' => 'yes']],
            'array' => [['confirm' => [true]]],
        ];
    }

    #[DataProvider('acceptedConfirmations')]
    public function test_accepted_boolean_representations_allow_deletion(mixed $confirm): void
    {
        $this->deleteJson($this->endpoint(), compact('confirm'))->assertOk();
        $this->assertDatabaseMissing('products', ['id' => $this->product->id]);
        $this->assertDatabaseCount('audit_logs', 1);
    }

    public static function acceptedConfirmations(): array
    {
        return ['true' => [true], 'numeric one' => [1], 'string one' => ['1']];
    }

    public function test_authentication_active_account_and_permission_are_required_before_validation(): void
    {
        $this->app['auth']->forgetGuards();
        $this->deleteJson($this->endpoint())->assertUnauthorized();
        $this->actingWithPermissions(['products.delete'], false);
        $this->deleteJson($this->endpoint())->assertUnauthorized();
        $this->actingWithPermissions(['products.view']);
        $this->deleteJson($this->endpoint())->assertForbidden();
        $this->assertDatabaseHas('products', ['id' => $this->product->id]);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_service_also_rejects_a_caller_without_delete_permission(): void
    {
        $actor = $this->actingWithPermissions(['products.view']);
        try {
            app(ProductDeletionService::class)->delete($actor, '127.0.0.1', $this->product->id);
            self::fail('Service should reject callers without products.delete.');
        } catch (HttpException $exception) {
            self::assertSame(403, $exception->getStatusCode());
        }
        $this->assertDatabaseHas('products', ['id' => $this->product->id]);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_numeric_route_and_missing_product_return_not_found(): void
    {
        $this->deleteJson('/api/catalog/products/not-numeric/permanent', ['confirm' => true])->assertNotFound();
        $this->deleteJson('/api/catalog/products/2147483647/permanent', ['confirm' => true])->assertNotFound();
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_a_reference_added_after_the_guard_is_safely_rejected_by_the_foreign_key(): void
    {
        Product::deleting(static function (Product $product): void {
            DB::table('movements')->insert(['product_id' => $product->id]);
        });

        $this->deleteJson($this->endpoint(), ['confirm' => true])->assertUnprocessable()->assertJsonValidationErrors('product');

        $this->assertDatabaseHas('products', ['id' => $this->product->id]);
        $this->assertDatabaseCount('movements', 0);
        $this->assertDatabaseCount('audit_logs', 0);
        Event::assertNotDispatched(DataChanged::class);
    }

    public function test_mysql_delete_foreign_key_error_is_reported_as_validation_failure(): void
    {
        Product::deleting(static function (Product $product): void {
            $previous = new \PDOException('Cannot delete or update a parent row: a foreign key constraint fails', 23000);
            $previous->errorInfo = ['23000', 1451, 'Cannot delete or update a parent row'];
            throw new QueryException('mysql', 'delete from `products` where `id` = ?', [$product->id], $previous);
        });

        $this->deleteJson($this->endpoint(), ['confirm' => true])->assertUnprocessable()->assertJsonValidationErrors('product');
        $this->assertDatabaseHas('products', ['id' => $this->product->id]);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_an_audit_insert_foreign_key_failure_rolls_back_the_product_and_stays_a_server_error(): void
    {
        DB::table('users')->where('id', 1)->delete();

        $this->deleteJson($this->endpoint(), ['confirm' => true])->assertServerError();

        $this->assertDatabaseHas('products', ['id' => $this->product->id, 'active' => false]);
        $this->assertDatabaseCount('audit_logs', 0);
        Event::assertNotDispatched(DataChanged::class);
    }

    public function test_an_audit_application_failure_rolls_back_the_product(): void
    {
        AuditLog::creating(static function (): void { throw new \RuntimeException('Audit storage unavailable'); });

        $this->deleteJson($this->endpoint(), ['confirm' => true])->assertServerError();

        $this->assertDatabaseHas('products', ['id' => $this->product->id, 'active' => false]);
        $this->assertDatabaseCount('audit_logs', 0);
        Event::assertNotDispatched(DataChanged::class);
    }

    public function test_existing_delete_endpoint_still_only_deactivates(): void
    {
        $this->deleteJson('/api/catalog/products/'.$this->active->id)->assertOk();
        $this->assertDatabaseHas('products', ['id' => $this->active->id, 'active' => false]);
        self::assertSame('Ապաակտիվացում', AuditLog::query()->sole()->action);
    }

    private function endpoint(?int $id = null): string
    {
        return '/api/catalog/products/'.($id ?? $this->product->id).'/permanent';
    }

    private function actingWithPermissions(array $codes, bool $active = true): User
    {
        $role = new Role(['name' => 'product_editor']);
        $role->setRelation('permissions', collect(array_map(static fn (string $code): Permission => new Permission(['code' => $code]), $codes)));
        $actor = new User(compact('active'));
        $actor->id = 1;
        $actor->setRelation('role', $role);
        $this->actingAs($actor, 'sanctum');

        return $actor;
    }

    private function createSchema(): void
    {
        Schema::create('users', static function (Blueprint $table): void { $table->id(); });
        DB::table('users')->insert(['id' => 1]);
        foreach (['categories', 'suppliers'] as $name) {
            Schema::create($name, static function (Blueprint $table): void { $table->id(); $table->string('name'); });
        }
        Schema::create('products', static function (Blueprint $table): void {
            $table->id();
            $table->string('code')->nullable()->unique();
            $table->string('barcode')->nullable()->unique();
            $table->string('name');
            $table->unsignedBigInteger('category_id')->nullable();
            $table->unsignedBigInteger('supplier_id')->nullable();
            $table->string('unit');
            $table->decimal('purchase_price', 14, 2)->default(0);
            $table->decimal('min_qty', 12, 3)->default(0);
            $table->decimal('optimal_qty', 12, 3)->default(0);
            $table->decimal('max_qty', 12, 3)->default(0);
            $table->boolean('active')->default(true);
        });
        foreach (self::REFERENCE_TABLES as $name) {
            Schema::create($name, static function (Blueprint $table) use ($name): void {
                $table->id();
                $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
                if ($name === 'stock_lots') { $table->decimal('qty', 12, 3)->default(0); }
            });
        }
        Schema::create('audit_logs', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('action');
            $table->string('entity');
            $table->unsignedBigInteger('entity_id');
            $table->json('before_data')->nullable();
            $table->json('after_data')->nullable();
            $table->string('ip_address')->nullable();
            $table->timestamp('created_at');
        });
    }
}

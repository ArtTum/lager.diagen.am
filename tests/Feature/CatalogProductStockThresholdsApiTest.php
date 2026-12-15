<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CatalogProductStockThresholdsApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('products', static function (Blueprint $table): void {
            $table->id();
            $table->string('code')->nullable()->unique();
            $table->string('barcode')->nullable()->unique();
            $table->string('name');
            $table->string('unit');
            $table->decimal('purchase_price', 14, 2)->default(0);
            $table->decimal('min_qty', 12, 3)->default(0);
            $table->decimal('optimal_qty', 12, 3)->default(0);
            $table->decimal('max_qty', 12, 3)->default(0);
            $table->boolean('active')->default(true);
        });
        Product::query()->create([
            'name' => 'Existing product', 'unit' => 'pcs',
            'min_qty' => 5, 'optimal_qty' => 10, 'max_qty' => 20,
        ]);
        Schema::create('audit_logs', static function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('actor_id');
            $table->string('action');
            $table->string('entity');
            $table->unsignedBigInteger('entity_id');
            $table->json('before_data')->nullable();
            $table->json('after_data')->nullable();
            $table->string('ip_address')->nullable();
            $table->timestamp('created_at');
        });
        $role = new Role(['name' => 'catalog_editor']);
        $role->setRelation('permissions', collect(array_map(
            static fn (string $code): Permission => new Permission(['code' => $code]),
            ['products.create', 'products.edit', 'purchases.view'],
        )));
        $actor = new User(['active' => true]);
        $actor->id = 1;
        $actor->setRelation('role', $role);
        $this->actingAs($actor, 'sanctum');
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('products');
        parent::tearDown();
    }

    public static function blankThresholds(): array
    {
        return [
            'omitted' => [[]],
            'empty' => [['optimal_qty' => '', 'max_qty' => '']],
            'whitespace' => [['optimal_qty' => '   ', 'max_qty' => '   ']],
            'null' => [['optimal_qty' => null, 'max_qty' => null]],
        ];
    }

    #[DataProvider('blankThresholds')]
    public function test_create_requires_only_minimum_stock_threshold(array $thresholds): void
    {
        $id = $this->postJson('/api/catalog/products', $this->payload($thresholds))
            ->assertCreated()->assertJsonPath('data.optimal_qty', '0.000')
            ->assertJsonPath('data.max_qty', '0.000')->json('data.id');
        $this->assertDatabaseHas('products', ['id' => $id, 'min_qty' => 5, 'optimal_qty' => 0, 'max_qty' => 0]);
    }

    #[DataProvider('blankThresholds')]
    public function test_edit_preserves_omitted_thresholds_and_clears_blank_thresholds(array $thresholds): void
    {
        $this->putJson('/api/catalog/products/1', $this->payload($thresholds))->assertOk();
        $this->assertDatabaseHas('products', [
            'id' => 1, 'min_qty' => 5,
            'optimal_qty' => array_key_exists('optimal_qty', $thresholds) ? 0 : 10,
            'max_qty' => array_key_exists('max_qty', $thresholds) ? 0 : 20,
        ]);
    }

    public function test_minimum_stock_is_still_required_for_create_and_edit(): void
    {
        foreach ([[], ['min_qty' => null], ['min_qty' => '']] as $minimum) {
            $payload = array_replace(['name' => 'Product', 'unit' => 'pcs', 'purchase_price' => 0], $minimum);
            $this->postJson('/api/catalog/products', $payload)->assertUnprocessable()->assertJsonValidationErrors('min_qty');
            $this->putJson('/api/catalog/products/1', $payload)->assertUnprocessable()->assertJsonValidationErrors('min_qty');
        }
    }

    public function test_current_catalog_ignores_the_legacy_target_when_editing_stock_limits(): void
    {
        $this->putJson('/api/catalog/products/1', $this->payload(['max_qty' => 7]))->assertOk();
        foreach ([['min_qty' => 8], ['max_qty' => 4]] as $thresholds) {
            $this->putJson('/api/catalog/products/1', $this->payload($thresholds))
                ->assertUnprocessable()->assertJsonValidationErrors('max_qty');
        }
        $this->assertDatabaseHas('products', ['id' => 1, 'min_qty' => 5, 'optimal_qty' => 10, 'max_qty' => 7]);
        $this->assertDatabaseCount('audit_logs', 1);
    }

    public function test_valid_optional_thresholds_and_zero_minimum_can_be_saved(): void
    {
        $this->postJson('/api/catalog/products', $this->payload(['min_qty' => 0, 'optimal_qty' => '7.125', 'max_qty' => 10]))
            ->assertCreated()->assertJsonPath('data.min_qty', '0.000')->assertJsonPath('data.optimal_qty', '7.125');
        $this->postJson('/api/catalog/products', $this->payload(['optimal_qty' => 11, 'max_qty' => 10]))
            ->assertUnprocessable()->assertJsonValidationErrors('max_qty');
    }

    private function payload(array $thresholds = []): array
    {
        return array_replace(['name' => 'Product with optional stock thresholds', 'unit' => 'pcs', 'min_qty' => 5], $thresholds);
    }
}

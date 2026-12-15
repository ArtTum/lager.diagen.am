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

class ProductActivityFilterApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createSchema();
        foreach ([
            ['ACT-ALPHA', 'BAR-ALPHA', 'Alpha active', true],
            ['INACT-BETA', 'BAR-BETA', 'Beta inactive', false],
            ['ACT-GAMMA', 'BAR-GAMMA', 'Gamma active', true],
            ['INACT-DELTA', 'BAR-DELTA', 'Delta inactive', false],
        ] as [$code, $barcode, $name, $active]) {
            Product::query()->create(compact('code', 'barcode', 'name', 'active') + ['unit' => 'pcs']);
        }
        $this->actingWithPermissions([
            'products.view', 'products.export', 'products.edit', 'stock.view', 'requests.view', 'transfers.view',
        ]);
    }

    protected function tearDown(): void
    {
        foreach (['audit_logs', 'stock_lots', 'products', 'categories', 'suppliers', 'branches', 'roles'] as $table) {
            Schema::dropIfExists($table);
        }
        parent::tearDown();
    }

    #[DataProvider('activityQueries')]
    public function test_list_filters_activity_and_defaults_to_active(array $query, array $expected): void
    {
        $response = $this->call('GET', '/api/pages/products', $query, [], [], ['HTTP_ACCEPT' => 'application/json'])
            ->assertOk()->assertJsonPath('pagination.total', count($expected));

        self::assertSame($expected, array_column($response->json('data'), 'code'));
        $this->assertDatabaseCount('products', 4);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public static function activityQueries(): array
    {
        $active = ['ACT-ALPHA', 'ACT-GAMMA'];

        return [
            'omitted defaults active' => [[], $active],
            'null defaults active' => [['activity' => null], $active],
            'blank defaults active' => [['activity' => ''], $active],
            'whitespace defaults active' => [['activity' => '   '], $active],
            'explicit active' => [['activity' => 'active'], $active],
            'inactive' => [['activity' => 'inactive'], ['INACT-BETA', 'INACT-DELTA']],
            'all' => [['activity' => 'all'], ['ACT-ALPHA', 'INACT-BETA', 'INACT-DELTA', 'ACT-GAMMA']],
        ];
    }

    public function test_activity_search_and_exact_barcode_filters_are_combined(): void
    {
        foreach ([
            ['inactive', 'Beta', 'BAR-BETA', ['INACT-BETA']],
            ['inactive', 'Beta', 'INACT-BETA', ['INACT-BETA']],
            ['all', 'Alpha', 'BAR-BETA', []],
            ['active', 'Beta', 'BAR-BETA', []],
            ['all', 'Beta', 'BAR-BET', []],
        ] as [$activity, $search, $barcode, $expected]) {
            $response = $this->getJson('/api/pages/products?'.http_build_query(compact('activity', 'search', 'barcode')))->assertOk();
            self::assertSame($expected, array_column($response->json('data'), 'code'));
        }
    }

    public function test_pagination_counts_only_the_selected_activity(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            Product::query()->create(['code' => 'INACT-PAGE-'.$i, 'name' => 'Paged inactive '.$i, 'unit' => 'pcs', 'active' => false]);
        }

        $response = $this->getJson('/api/pages/products?activity=inactive&per_page=5&page=2')
            ->assertOk()->assertJsonPath('pagination.total', 7)->assertJsonPath('pagination.last_page', 2)
            ->assertJsonPath('pagination.current_page', 2)->assertJsonCount(2, 'data');

        self::assertSame(['INACT-PAGE-4', 'INACT-PAGE-5'], array_column($response->json('data'), 'code'));
        self::assertSame([false, false], array_column($response->json('data'), 'active'));
    }

    #[DataProvider('exportQueries')]
    public function test_csv_and_xlsx_export_the_selected_activity(string $format, array $query, array $expected): void
    {
        $response = $this->getJson('/api/pages/products/export?'.http_build_query(['format' => $format] + $query))->assertOk();
        $content = $response->streamedContent();

        if ($format === 'csv') {
            self::assertStringStartsWith("\xEF\xBB\xBF", $content);
            $lines = explode("\n", rtrim(substr($content, 3), "\r\n"));
            $names = array_map(static fn (string $line): string => str_getcsv($line, ',', '"', '')[0], array_slice($lines, 1));
            self::assertSame($expected, $names);
        } else {
            self::assertStringStartsWith("PK\x03\x04", $content);
            self::assertSame(count($expected) + 1, substr_count($content, '<row r="'));
            foreach (['Alpha active', 'Beta inactive', 'Delta inactive', 'Gamma active'] as $name) {
                self::assertSame(in_array($name, $expected, true), str_contains($content, '>'.$name.'</t>'), 'XLSX membership for '.$name);
            }
        }
        self::assertStringNotContainsString('ACT-ALPHA', $content);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public static function exportQueries(): array
    {
        $cases = [];
        foreach (['csv', 'xlsx'] as $format) {
            foreach (['omitted defaults active', 'explicit active', 'inactive', 'all'] as $activity) {
                [$query, $codes] = self::activityQueries()[$activity];
                $expected = array_map(static fn (string $code): string => match ($code) {
                    'ACT-ALPHA' => 'Alpha active',
                    'INACT-BETA' => 'Beta inactive',
                    'INACT-DELTA' => 'Delta inactive',
                    'ACT-GAMMA' => 'Gamma active',
                }, $codes);
                $cases[$format.' '.$activity] = [$format, $query, $expected];
            }
            $cases[$format.' combined search and barcode'] = [$format, ['activity' => 'all', 'search' => 'Beta', 'barcode' => 'BAR-BETA'], ['Beta inactive']];
        }

        return $cases;
    }

    #[DataProvider('invalidActivities')]
    public function test_invalid_activity_is_rejected_for_lists_and_exports(mixed $activity): void
    {
        foreach (['/api/pages/products', '/api/pages/products/export?format=csv', '/api/pages/products/export?format=xlsx'] as $endpoint) {
            $separator = str_contains($endpoint, '?') ? '&' : '?';
            $this->getJson($endpoint.$separator.http_build_query(['activity' => $activity]))
                ->assertUnprocessable()->assertJsonValidationErrors('activity');
        }
    }

    public static function invalidActivities(): array
    {
        return ['unknown' => ['archived'], 'wrong case' => ['ACTIVE'], 'array' => [['active']], 'numeric' => [1]];
    }

    public function test_activity_filter_does_not_expand_view_or_export_permissions(): void
    {
        $this->actingWithPermissions([]);
        $this->getJson('/api/pages/products?activity=all')->assertForbidden();
        $this->getJson('/api/pages/products/export?activity=inactive&format=xlsx')->assertForbidden();

        $this->actingWithPermissions(['products.view']);
        $this->getJson('/api/pages/products?activity=inactive')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/pages/products/export?activity=all&format=csv')->assertForbidden();
    }

    public function test_stock_and_mutation_selectors_stay_active_only(): void
    {
        $response = $this->getJson('/api/pages/stock?activity=all')->assertOk();
        self::assertSame(['ACT-ALPHA', 'ACT-GAMMA'], array_column($response->json('data'), 'code'));

        foreach (['products', 'stock', 'requests', 'transfers'] as $kind) {
            $options = $this->getJson('/api/catalog/'.$kind.'/options?activity=all')->assertOk();
            self::assertSame(['ACT-ALPHA', 'ACT-GAMMA'], array_column($options->json('data.products'), 'code'));
        }
    }

    public function test_inactive_products_can_be_read_and_reactivated_with_existing_edit_permission(): void
    {
        $id = Product::query()->where('code', 'INACT-BETA')->value('id');
        $this->getJson('/api/catalog/products/'.$id)->assertOk()->assertJsonPath('data.active', false);
        $this->putJson('/api/catalog/products/'.$id, ['name' => 'Beta inactive', 'unit' => 'pcs', 'min_qty' => 0, 'active' => true])
            ->assertOk()->assertJsonPath('data.active', true);

        $this->assertDatabaseHas('products', ['id' => $id, 'active' => true]);
        $this->assertDatabaseHas('products', ['code' => 'INACT-DELTA', 'active' => false]);
        $this->getJson('/api/pages/products')->assertOk()->assertJsonPath('pagination.total', 3);
        $this->getJson('/api/pages/products?activity=inactive')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.code', 'INACT-DELTA');
        $this->assertDatabaseCount('audit_logs', 1);
    }

    private function actingWithPermissions(array $codes): void
    {
        $role = new Role(['name' => 'catalog_viewer']);
        $role->setRelation('permissions', collect(array_map(static fn (string $code): Permission => new Permission(['code' => $code]), $codes)));
        $actor = new User(['active' => true]);
        $actor->id = 1;
        $actor->setRelation('role', $role);
        $this->actingAs($actor, 'sanctum');
    }

    private function createSchema(): void
    {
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
            $table->boolean('expiry_control')->default(false);
            $table->boolean('active')->default(true);
        });
        Schema::create('categories', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->unsignedBigInteger('parent_id')->nullable();
        });
        Schema::create('suppliers', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->boolean('active')->default(true);
        });
        Schema::create('branches', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('code');
            $table->boolean('active')->default(true);
        });
        Schema::create('roles', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('title');
        });
        Schema::create('stock_lots', static function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('location_id');
            $table->decimal('qty', 12, 3);
            $table->decimal('unit_cost', 14, 2)->default(0);
        });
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
    }
}

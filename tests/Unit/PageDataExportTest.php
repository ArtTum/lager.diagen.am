<?php

namespace Tests\Unit;

use App\Models\AuditLog;
use App\Models\User;
use App\Repositories\PageDataRepository;
use App\Services\PageDataService;
use App\Services\TabularExportService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PageDataExportTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('page_export_fixtures', function ($table): void {
            $table->id();
            $table->string('name');
            $table->string('status')->nullable();
            $table->boolean('active')->nullable();
            $table->text('before_data')->nullable();
            $table->text('after_data')->nullable();
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('page_export_fixtures');
        parent::tearDown();
    }

    public function test_export_applies_the_same_search_filter_and_column_order(): void
    {
        ExportFixtureRow::query()->create(['name' => 'Alpha']);
        ExportFixtureRow::query()->create(['name' => 'Beta']);
        $service = new PageDataService($this->repository(['name' => 'Անուն'], ['name']));

        $export = $service->export('products', 0, ['search' => 'alp'], $this->actor());

        self::assertSame(['Անուն'], array_values($export['columns']));
        self::assertSame([['Alpha']], iterator_to_array($export['rows']));
    }

    public function test_audit_export_redacts_sensitive_values_without_cost_permission(): void
    {
        ExportFixtureRow::query()->create([
            'name' => 'Audit entry',
            'before_data' => json_encode(['purchase_price' => 10, 'nested' => ['unit_cost' => 5, 'status' => 'old']]),
            'after_data' => json_encode(['status' => 'new']),
        ]);
        $columns = ['name' => 'Անուն', 'before_data' => 'Մինչև', 'after_data' => 'Հետո'];
        $service = new PageDataService($this->repository($columns, array_keys($columns)));

        $export = $service->export('audit', 0, [], $this->actor());
        $row = iterator_to_array($export['rows'])[0];

        self::assertSame('Audit entry', $row[0]);
        self::assertSame(['nested' => ['status' => 'old']], json_decode($row[1], true));
        self::assertSame(['status' => 'new'], json_decode($row[2], true));
    }

    #[DataProvider('auditFormatsAndPermissions')]
    public function test_audit_exports_serialize_cast_json_payloads_for_each_format_and_permission(string $format, bool $showCosts): void
    {
        $before = ['name' => 'Սրվակ', 'purchase_price' => 10, 'nested' => ['unit_cost' => 5, 'status' => 'old']];
        $after = ['name' => 'Նոր սրվակ', 'purchase_price' => 12.5, 'nested' => ['unit_cost' => 6, 'status' => 'new']];
        $fixture = (new AuditLog)->setTable('page_export_fixtures');
        $fixture->forceFill(['name' => 'Audit entry', 'before_data' => $before, 'after_data' => $after])->save();
        $empty = (new AuditLog)->setTable('page_export_fixtures');
        $empty->forceFill(['name' => 'Empty payload', 'before_data' => null, 'after_data' => null])->save();
        $columns = ['name' => 'Անուն', 'before_data' => 'Մինչև', 'after_data' => 'Հետո'];
        $service = new PageDataService($this->repository($columns, array_keys($columns), true));

        $export = $service->export('audit', 0, [], $this->actor($showCosts));
        $rows = iterator_to_array($export['rows']);
        if (! $showCosts) {
            unset($before['purchase_price'], $before['nested']['unit_cost'], $after['purchase_price'], $after['nested']['unit_cost']);
        }
        self::assertSame($before, json_decode($rows[0][1], true, 512, JSON_THROW_ON_ERROR));
        self::assertSame($after, json_decode($rows[0][2], true, 512, JSON_THROW_ON_ERROR));
        self::assertSame(['Empty payload', null, null], $rows[1]);

        $response = app(TabularExportService::class)->download(array_values($columns), $rows, $format, 'audit');
        ob_start();
        try {
            $response->sendContent();
            $content = ob_get_contents();
        } finally {
            ob_end_clean();
        }

        if ($format === 'csv') {
            $lines = explode("\n", substr($content, 3));
            $cells = str_getcsv($lines[1], ',', '"', '');
            self::assertSame($before, json_decode($cells[1], true, 512, JSON_THROW_ON_ERROR));
            self::assertSame($after, json_decode($cells[2], true, 512, JSON_THROW_ON_ERROR));
        } else {
            self::assertStringStartsWith("PK\x03\x04", $content);
            foreach ([$before, $after] as $payload) {
                self::assertStringContainsString(htmlspecialchars(json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ENT_XML1 | ENT_QUOTES, 'UTF-8'), $content);
            }
        }
        self::assertSame(2, $fixture->newQuery()->count());
        self::assertSame(10, $fixture->fresh()->before_data['purchase_price']);
    }

    public static function auditFormatsAndPermissions(): array
    {
        return [
            'privileged CSV' => ['csv', true],
            'privileged XLSX' => ['xlsx', true],
            'redacted CSV' => ['csv', false],
            'redacted XLSX' => ['xlsx', false],
        ];
    }

    #[DataProvider('workflowStatuses')]
    public function test_export_uses_shared_workflow_labels_without_changing_stored_codes(string $workflow, ?string $status, ?string $expected): void
    {
        $fixture = ExportFixtureRow::query()->create(['name' => 'Document', 'status' => $status]);
        $service = new PageDataService($this->repository(['status' => 'Կարգավիճակ'], ['name']));

        $export = $service->export($workflow, 0, [], $this->actor());

        self::assertSame([[$expected]], iterator_to_array($export['rows']));
        self::assertSame($status, $fixture->fresh()->status);
        if ($status !== null && $status !== 'future_phase') {
            $catalog = json_decode(file_get_contents(resource_path('js/workflowStatuses.json')), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame($catalog[$workflow][$status]['label'] ?? $catalog['generic'][$status]['label'], $expected);
        }
    }

    public static function workflowStatuses(): array
    {
        return [
            'request submitted' => ['requests', 'sent', 'Սպասում է ստուգման'],
            'goods dispatched' => ['requests', 'shipped', 'Ապրանքն ուղարկված է'],
            'transfer received' => ['transfers', 'completed', 'Տեղափոխումն ավարտված է'],
            'purchase approved' => ['purchases', 'approved', 'Գնումը հաստատված է'],
            'legacy purchase completed' => ['purchases', 'completed', 'Ավարտված է'],
            'inventory counted' => ['inventory', 'counted', 'Սպասում է այլ աշխատակցի հաստատմանը'],
            'inventory closed' => ['inventory', 'closed', 'Գույքագրումն ավարտված է'],
            'posted return generic fallback' => ['returns', 'posted', 'Գրանցված է'],
            'unknown workflow generic fallback' => ['legacy_workflow', 'sent', 'Սպասում է ստուգման'],
            'unknown status preserved' => ['requests', 'future_phase', 'future_phase'],
            'missing status preserved' => ['requests', null, null],
        ];
    }

    public function test_activity_export_labels_match_the_shared_catalog_and_page_data_remains_raw(): void
    {
        ExportFixtureRow::query()->create(['name' => 'Enabled', 'status' => 'sent', 'active' => true]);
        ExportFixtureRow::query()->create(['name' => 'Disabled', 'status' => 'shipped', 'active' => false]);
        $columns = ['name' => 'Անուն', 'status' => 'Կարգավիճակ', 'active' => 'Ակտիվ'];
        $service = new PageDataService($this->repository($columns, ['name']));
        $actor = $this->actor();
        $screen = $service->page('products', 0, [], $actor);
        $export = $service->export('products', 0, [], $actor);
        $catalog = json_decode(file_get_contents(resource_path('js/workflowStatuses.json')), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(['sent', 'shipped'], array_map(static fn ($row) => $row->status, $screen['data']));
        self::assertSame([1, 0], array_map(static fn ($row) => $row->active, $screen['data']));
        self::assertSame([
            ['Enabled', $catalog['generic']['sent']['label'], $catalog['activity']['active']['label']],
            ['Disabled', $catalog['generic']['shipped']['label'], $catalog['activity']['inactive']['label']],
        ], iterator_to_array($export['rows']));
        self::assertNotSame($catalog['generic']['sent']['label'], $catalog['generic']['shipped']['label']);
    }

    private function repository(array $columns, array $searchFields, bool $auditModel = false): PageDataRepository
    {
        $repository = $this->getMockBuilder(PageDataRepository::class)->onlyMethods(['definition'])->getMock();
        $query = $auditModel ? (new AuditLog)->setTable('page_export_fixtures')->newQuery() : ExportFixtureRow::query();
        $repository->method('definition')->willReturn([$columns, $query, $searchFields]);

        return $repository;
    }

    private function actor(bool $showCosts = false): User
    {
        $actor = $this->createMock(User::class);
        $actor->method('hasPermissionCode')->willReturn($showCosts);

        return $actor;
    }
}

class ExportFixtureRow extends Model
{
    protected $table = 'page_export_fixtures';

    public $timestamps = false;

    protected $guarded = [];
}

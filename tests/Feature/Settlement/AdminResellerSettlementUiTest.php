<?php

namespace Tests\Feature\Settlement;

use App\Models\User;
use Feeder\Core\Authorization\Menu\AdminMenu;
use Feeder\Core\Authorization\Services\PermissionService;
use Feeder\Core\Contracts\PermissionServiceInterface;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Enums\UserType;
use Feeder\Core\Models\Currency;
use Feeder\Core\Models\Market;
use Feeder\Core\Models\ResellerSettlementBatch;
use Feeder\Core\Services\UuidService;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Mockery;
use Tests\Support\UsesIsolatedSqliteResellerSettlementDatabase;
use Tests\TestCase;

class AdminResellerSettlementUiTest extends TestCase
{
    use UsesIsolatedSqliteResellerSettlementDatabase;

    /** @var list<string> */
    private array $allowedPermissions = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpIsolatedSqliteResellerSettlementDatabase();
        config(['cache.default' => 'array']);
        $this->allowPermissions(['settlements.resellers.view', 'dashboard.view']);
    }

    public function test_reseller_settlement_menu_has_payment_batches_plus_and_minus(): void
    {
        $titles = [];
        foreach (AdminMenu::build()->getSections() as $section) {
            foreach ($section->getItems() as $item) {
                if ($item->getTitle() !== 'Reseller Settlement') {
                    continue;
                }
                foreach ($item->getChildren() as $child) {
                    $titles[] = $child->getTitle();
                }
            }
        }

        $this->assertSame(['Payment Batches', 'Plus Report', 'Minus Report'], $titles);
        $this->assertNotContains('Daily Generation', $titles);
        $this->assertNotContains('Overview', $titles);
    }

    public function test_payment_batches_page_renders_empty_state_without_mock_data(): void
    {
        $this->actingAs($this->makeAdmin())
            ->get(route('settlements.resellers.batches'))
            ->assertOk()
            ->assertSee('Payment Batches')
            ->assertSee('id="adminResellerSettlementBatchesPage"', false)
            ->assertSee('id="resellerSettlementBatchesEmptyState"', false)
            ->assertSee('No settlement batches found')
            ->assertDontSee('RSI-MOCK')
            ->assertDontSee('Nova Retail LK')
            ->assertDontSee('Generate Settlement Invoice')
            ->assertDontSee('Coming soon');
    }

    public function test_payment_batches_page_renders_real_batch_row(): void
    {
        $currency = Currency::query()->create(['code' => 'LKR']);
        $market = Market::query()->create([
            'code' => 'lk',
            'currency_id' => $currency->id,
            'is_active' => true,
        ]);
        $admin = $this->makeAdmin();

        $batch = ResellerSettlementBatch::query()->create([
            'uuid' => UuidService::generate(),
            'batch_number' => 'RSB-LK-20261015-DAILY-1',
            'market_id' => $market->id,
            'market_code_snapshot' => 'LK',
            'timezone_snapshot' => 'Asia/Colombo',
            'settlement_date' => '2026-10-15',
            'kind' => ResellerSettlementBatch::KIND_DAILY,
            'sequence' => 1,
            'status' => ResellerSettlementBatch::STATUS_OPEN,
            'generation_source' => ResellerSettlementBatch::GENERATION_SOURCE_MANUAL,
            'generated_by' => $admin->id,
            'generated_at' => now(),
        ]);

        $this->actingAs($admin)
            ->get(route('settlements.resellers.batches'))
            ->assertOk()
            ->assertSee($batch->batch_number)
            ->assertSee('2026-10-15')
            ->assertSee('id="resellerSettlementBatchReportTabs"', false)
            ->assertSee('id="resellerSettlementBatchTabAll"', false)
            ->assertDontSee('RSI-MOCK');
    }

    public function test_payment_batches_tabs_filter_by_persisted_report_type(): void
    {
        $currency = Currency::query()->create(['code' => 'LKR']);
        $market = Market::query()->create([
            'code' => 'lk',
            'currency_id' => $currency->id,
            'is_active' => true,
        ]);
        $admin = $this->makeAdmin();

        $plus = $this->createBatch($market->id, $admin->id, 'RSB-LK-20261015-PLUS-DAILY-1', ResellerSettlementBatch::REPORT_TYPE_PLUS, '2026-10-15');
        $minus = $this->createBatch($market->id, $admin->id, 'RSB-LK-20261015-MINUS-DAILY-1', ResellerSettlementBatch::REPORT_TYPE_MINUS, '2026-10-15');
        $combined = $this->createBatch($market->id, $admin->id, 'RSB-LK-20261014-DAILY-1', ResellerSettlementBatch::REPORT_TYPE_COMBINED, '2026-10-14');

        $this->actingAs($admin)
            ->get(route('settlements.resellers.batches'))
            ->assertOk()
            ->assertSee($plus->batch_number)
            ->assertSee($minus->batch_number)
            ->assertSee($combined->batch_number)
            ->assertSee('class="filter-chip is-active"', false)
            ->assertSee('id="resellerSettlementBatchTabAll"', false);

        $plusResponse = $this->actingAs($admin)
            ->get(route('settlements.resellers.batches', ['report_type' => 'PLUS']))
            ->assertOk()
            ->assertSee($plus->batch_number)
            ->assertDontSee($minus->batch_number)
            ->assertDontSee($combined->batch_number);

        $this->assertStringContainsString(
            'id="resellerSettlementBatchTabPlus"',
            $plusResponse->getContent()
        );
        $this->assertMatchesRegularExpression(
            '/class="filter-chip\s+is-active"[^>]*id="resellerSettlementBatchTabPlus"|id="resellerSettlementBatchTabPlus"[^>]*class="filter-chip\s+is-active"/',
            $plusResponse->getContent()
        );

        $minusResponse = $this->actingAs($admin)
            ->get(route('settlements.resellers.batches', ['report_type' => 'MINUS']))
            ->assertOk()
            ->assertSee($minus->batch_number)
            ->assertDontSee($plus->batch_number)
            ->assertDontSee($combined->batch_number);

        $this->assertMatchesRegularExpression(
            '/class="filter-chip\s+is-active"[^>]*id="resellerSettlementBatchTabMinus"|id="resellerSettlementBatchTabMinus"[^>]*class="filter-chip\s+is-active"/',
            $minusResponse->getContent()
        );
    }

    public function test_legacy_overview_route_serves_payment_batches(): void
    {
        $this->actingAs($this->makeAdmin())
            ->get(route('settlements.resellers'))
            ->assertOk()
            ->assertSee('id="adminResellerSettlementBatchesPage"', false)
            ->assertDontSee('RSI-MOCK');
    }

    public function test_unauthorized_user_cannot_view_payment_batches(): void
    {
        $this->allowPermissions([]);

        $this->actingAs($this->makeAdmin())
            ->get(route('settlements.resellers.batches'))
            ->assertForbidden();
    }

    private function allowPermissions(array $permissions): void
    {
        $this->allowedPermissions = $permissions;

        $mock = Mockery::mock(PermissionService::class);
        $mock->shouldReceive('hasPermission')
            ->andReturnUsing(fn ($user, string $permission): bool => in_array($permission, $this->allowedPermissions, true));
        $this->app->instance(PermissionService::class, $mock);
        $this->app->instance(PermissionServiceInterface::class, $mock);
    }

    private function makeAdmin(): User
    {
        return User::query()->create([
            'uuid' => UuidService::generate(),
            'email' => 'admin-'.Str::lower(Str::random(8)).'@example.test',
            'password' => Hash::make('password'),
            'user_type' => UserType::SUPER_ADMIN->value,
            'status' => UserStatus::ACTIVE->value,
        ]);
    }

    private function createBatch(
        int $marketId,
        int $generatedBy,
        string $batchNumber,
        string $reportType,
        string $settlementDate,
    ): ResellerSettlementBatch {
        return ResellerSettlementBatch::query()->create([
            'uuid' => UuidService::generate(),
            'batch_number' => $batchNumber,
            'market_id' => $marketId,
            'market_code_snapshot' => 'LK',
            'timezone_snapshot' => 'Asia/Colombo',
            'settlement_date' => $settlementDate,
            'kind' => ResellerSettlementBatch::KIND_DAILY,
            'sequence' => 1,
            'report_type' => $reportType,
            'status' => ResellerSettlementBatch::STATUS_OPEN,
            'generation_source' => ResellerSettlementBatch::GENERATION_SOURCE_MANUAL,
            'generated_by' => $generatedBy,
            'generated_at' => now(),
        ]);
    }
}

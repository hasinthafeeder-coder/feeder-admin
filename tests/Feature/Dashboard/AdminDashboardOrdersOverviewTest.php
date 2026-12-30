<?php

namespace Tests\Feature\Dashboard;

use App\Services\Dashboard\AdminDashboardOrdersOverviewService;
use Feeder\Core\Enums\OrderStatus;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsAdminDashboardFixtures;
use Tests\TestCase;

/**
 * Admin dashboard Orders Overview card against an isolated database.
 *
 * Never uses the shared dropshipping database.
 */
class AdminDashboardOrdersOverviewTest extends TestCase
{
    use BuildsAdminDashboardFixtures;

    /**
     * @return array<string, array{OrderStatus, string|null}>
     */
    public static function statusGroups(): array
    {
        return [
            'pending' => [OrderStatus::PENDING, 'pending'],
            'first attempt' => [OrderStatus::FIRST_ATTEMPT, 'pending'],
            'second attempt' => [OrderStatus::SECOND_ATTEMPT, 'pending'],
            'third attempt' => [OrderStatus::THIRD_ATTEMPT, 'pending'],
            'hold' => [OrderStatus::HOLD, 'pending'],
            'confirmed boundary' => [OrderStatus::CONFIRMED, null],
            'print' => [OrderStatus::PRINT, 'confirmed'],
            'printed' => [OrderStatus::PRINTED, 'confirmed'],
            'packing' => [OrderStatus::PACKING, 'confirmed'],
            'dispatched' => [OrderStatus::DISPATCHED, 'dispatched'],
            'delivered' => [OrderStatus::DELIVERED, null],
            'returned' => [OrderStatus::RETURNED, null],
            'cancelled' => [OrderStatus::CANCELLED, null],
        ];
    }

    #[DataProvider('statusGroups')]
    public function test_each_status_contributes_only_to_its_group(OrderStatus $status, ?string $group): void
    {
        $this->makeOrder($status, '2026-06-10 10:00:00');

        $overview = $this->overview();

        foreach (['pending', 'confirmed', 'dispatched'] as $key) {
            $this->assertSame($key === $group ? 1 : 0, $overview[$key], $key);
        }
    }

    public function test_every_order_status_has_an_explicit_group_expectation(): void
    {
        $covered = array_map(static fn (array $case): OrderStatus => $case[0], array_values(self::statusGroups()));

        $this->assertEqualsCanonicalizing(
            array_column(OrderStatus::cases(), 'value'),
            array_column($covered, 'value'),
        );
    }

    public function test_counts_are_system_wide_and_include_unassigned_orders_once(): void
    {
        $north = $this->makeCompany('North Reseller Co');
        $south = $this->makeCompany('South Reseller Co');

        $this->makeOrder(OrderStatus::PENDING, '2026-06-10 10:00:00', [
            'reseller_company_id' => $north->id,
            'supplier_id' => 1,
        ]);
        $this->makeOrder(OrderStatus::HOLD, '2024-01-10 10:00:00', [
            'reseller_id' => 2,
            'reseller_company_id' => $south->id,
            'supplier_id' => 2,
        ]);
        $this->makeOrder(OrderStatus::PENDING, '2026-06-10 10:00:00', [
            'reseller_id' => null,
            'reseller_company_id' => null,
            'supplier_id' => null,
            'cca_id' => null,
        ]);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $overview = $this->overview();
        $queries = DB::getQueryLog();

        $this->assertSame(3, $overview['pending']);
        $this->assertCount(1, $queries);
        $this->assertStringNotContainsString(' join ', strtolower($queries[0]['query']));
        $this->assertStringNotContainsString(' where ', strtolower($queries[0]['query']));
    }

    public function test_monthly_totals_use_calendar_month_boundaries_and_every_status(): void
    {
        $this->makeOrder(OrderStatus::PENDING, '2026-04-30 23:59:59');
        $this->makeOrder(OrderStatus::PENDING, '2026-05-01 00:00:00');
        $this->makeOrder(OrderStatus::DELIVERED, '2026-05-31 23:59:59');
        $this->makeOrder(OrderStatus::CANCELLED, '2026-06-01 00:00:00');
        $this->makeOrder(OrderStatus::CONFIRMED, '2026-06-30 23:59:59');
        $this->makeOrder(OrderStatus::PENDING, '2026-07-01 00:00:00');

        $overview = $this->overview();

        $this->assertSame(2, $overview['last_month_orders']);
        $this->assertSame(2, $overview['this_month_orders']);
    }

    public function test_last_month_is_correct_on_the_last_day_of_a_longer_month(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-03-31 12:00:00', 'UTC'));
        $this->makeOrder(OrderStatus::PENDING, '2026-02-15 10:00:00');
        $this->makeOrder(OrderStatus::PENDING, '2026-03-15 10:00:00');

        $overview = $this->overview();

        $this->assertSame(1, $overview['last_month_orders']);
        $this->assertSame(1, $overview['this_month_orders']);
    }

    /**
     * @return array<string, array{int, int, float, string}>
     */
    public static function monthlyComparisons(): array
    {
        return [
            'increase clamps the fill' => [6, 5, 100.0, '20% increase this month'],
            'decrease lowers the fill' => [3, 4, 75.0, '25% decrease this month'],
            'fraction keeps one decimal' => [2, 3, 66.7, '33.3% decrease this month'],
            'equal months' => [2, 2, 100.0, '0% change this month'],
            'no orders this month' => [0, 2, 0.0, '100% decrease this month'],
            'no orders last month' => [2, 0, 100.0, 'New orders this month'],
            'no orders in either month' => [0, 0, 0.0, '0% change this month'],
        ];
    }

    #[DataProvider('monthlyComparisons')]
    public function test_progress_and_growth_follow_monthly_counts(
        int $thisMonth,
        int $lastMonth,
        float $progress,
        string $growthText,
    ): void {
        for ($i = 0; $i < $thisMonth; $i++) {
            $this->makeOrder(OrderStatus::PENDING, '2026-06-10 10:00:00');
        }
        for ($i = 0; $i < $lastMonth; $i++) {
            $this->makeOrder(OrderStatus::PENDING, '2026-05-10 10:00:00');
        }

        $overview = $this->overview();

        $this->assertSame($progress, $overview['progress']);
        $this->assertSame($growthText, $overview['growth_text']);
    }

    public function test_dashboard_renders_the_live_overview_card(): void
    {
        $this->makeOrder(OrderStatus::PENDING, '2026-06-10 10:00:00');
        $this->makeOrder(OrderStatus::PACKING, '2026-05-10 10:00:00');
        $this->makeOrder(OrderStatus::DISPATCHED, '2026-05-11 10:00:00');

        $response = $this->actingAs($this->makeAdmin(['dashboard.view']))->get(route('dashboard'));

        $response->assertOk()
            ->assertSeeInOrder(['Orders Overview', 'Pending', '1', 'Confirmed', '1', 'Dispatched', '1'])
            ->assertSee('aria-valuenow="50"', false)
            ->assertSee('style="width: 50%"', false)
            ->assertSee('50% decrease this month')
            ->assertDontSee('9,586')
            ->assertDontSee('20% Increase in');
    }

    /**
     * @return array<string, int|float|string>
     */
    private function overview(): array
    {
        return app(AdminDashboardOrdersOverviewService::class)->overview();
    }
}

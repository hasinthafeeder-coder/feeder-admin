<?php

namespace Tests\Feature\Dashboard;

use App\Services\Dashboard\AdminDashboardTotalSalesService;
use Feeder\Core\Enums\OrderStatus;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsAdminDashboardFixtures;
use Tests\TestCase;

/**
 * Admin dashboard Total Sales chart against an isolated database.
 *
 * Never uses the shared dropshipping database.
 */
class AdminDashboardTotalSalesTest extends TestCase
{
    use BuildsAdminDashboardFixtures;

    public function test_dashboard_loads_with_all_time_selected_and_four_period_filters(): void
    {
        $admin = $this->makeAdmin(['dashboard.view']);
        $this->makeOrder(OrderStatus::PENDING, '2026-06-17 10:00:00', [
            'customer_payable_amount' => 40,
        ]);

        $response = $this->actingAs($admin)->get(route('dashboard'));

        $response->assertOk()
            ->assertSee('Total Sales')
            ->assertSee('All Time')
            ->assertSee('Today')
            ->assertSee('This Week')
            ->assertSee('This Month')
            ->assertSee('data-period="all_time"', false)
            ->assertSee('data-live-total-sales="1"', false)
            ->assertSee('adminTotalSalesChartData', false)
            ->assertSee('admin-dashboard-total-sales.js', false)
            ->assertDontSee('Year 2025');

        $html = $response->getContent();
        $this->assertMatchesRegularExpression(
            '/id="totalSalesPeriodToggle"[^>]*>\s*All Time\s*</',
            $html
        );
        $this->assertStringContainsString('admin-dashboard-total-sales.js', $html);
        $this->assertStringContainsString('Today Total Sale', $html);
    }

    public function test_all_four_filters_return_the_expected_date_range_and_buckets(): void
    {
        $admin = $this->makeAdmin(['dashboard.view']);
        $this->makeOrder(OrderStatus::DELIVERED, '2026-06-17 09:15:00', [
            'customer_payable_amount' => 100,
        ]);
        $this->makeOrder(OrderStatus::PENDING, '2026-06-16 11:00:00', [
            'customer_payable_amount' => 50,
        ]);
        $this->makeOrder(OrderStatus::CONFIRMED, '2026-06-02 08:00:00', [
            'customer_payable_amount' => 25,
        ]);
        $this->makeOrder(OrderStatus::HOLD, '2026-05-20 08:00:00', [
            'customer_payable_amount' => 10,
        ]);

        $today = $this->actingAs($admin)->getJson(route('dashboard.total-sales', ['period' => 'today']));
        $today->assertOk()
            ->assertJsonPath('period', 'today')
            ->assertJsonPath('interval', 'hour')
            ->assertJsonCount(24, 'labels')
            ->assertJsonPath('labels.9', '09:00')
            ->assertJsonPath('completed_orders.9', 1)
            ->assertJsonPath('incomplete_orders.9', 0);

        $week = $this->actingAs($admin)->getJson(route('dashboard.total-sales', ['period' => 'this_week']));
        $week->assertOk()
            ->assertJsonPath('period', 'this_week')
            ->assertJsonPath('interval', 'day')
            ->assertJsonCount(7, 'labels');
        $this->assertSame(1, array_sum($week->json('completed_orders')));
        $this->assertSame(1, array_sum($week->json('incomplete_orders')));

        $month = $this->actingAs($admin)->getJson(route('dashboard.total-sales', ['period' => 'this_month']));
        $month->assertOk()
            ->assertJsonPath('period', 'this_month')
            ->assertJsonPath('interval', 'day')
            ->assertJsonCount(30, 'labels');
        $this->assertSame(1, array_sum($month->json('completed_orders')));
        $this->assertSame(2, array_sum($month->json('incomplete_orders')));

        $allTime = $this->actingAs($admin)->getJson(route('dashboard.total-sales', ['period' => 'all_time']));
        $allTime->assertOk()
            ->assertJsonPath('period', 'all_time')
            ->assertJsonPath('interval', 'month');
        $this->assertSame(1, array_sum($allTime->json('completed_orders')));
        $this->assertSame(3, array_sum($allTime->json('incomplete_orders')));
        $this->assertContains('May 2026', $allTime->json('labels'));
        $this->assertContains('Jun 2026', $allTime->json('labels'));
    }

    public function test_pending_and_in_progress_orders_are_incompleted_and_completed_criteria_are_applied(): void
    {
        $admin = $this->makeAdmin(['dashboard.view']);
        $this->makeOrder(OrderStatus::PENDING, '2026-06-17 10:00:00', ['customer_payable_amount' => 11]);
        $this->makeOrder(OrderStatus::DISPATCHED, '2026-06-17 11:00:00', ['customer_payable_amount' => 22]);
        $this->makeOrder(OrderStatus::DELIVERED, '2026-06-17 12:00:00', ['customer_payable_amount' => 33]);
        $this->makeOrder(OrderStatus::RETURNED, '2026-06-17 13:00:00', ['customer_payable_amount' => 44]);
        $this->makeOrder(OrderStatus::CANCELLED, '2026-06-17 14:00:00', ['customer_payable_amount' => 55]);

        $payload = $this->actingAs($admin)
            ->getJson(route('dashboard.total-sales', ['period' => 'today']))
            ->assertOk()
            ->json();

        $this->assertSame(2, array_sum($payload['completed_orders']));
        $this->assertSame(3, array_sum($payload['incomplete_orders']));
        $this->assertEquals(33.0, array_sum($payload['completed_sales']));
        $this->assertEquals(88.0, array_sum($payload['incomplete_sales']));
        $this->assertSame(
            array_sum($payload['completed_orders']) + array_sum($payload['incomplete_orders']),
            5
        );
    }

    public function test_delivered_orders_awaiting_settlement_remain_completed(): void
    {
        $admin = $this->makeAdmin(['dashboard.view']);
        $this->makeOrder(OrderStatus::DELIVERED, '2026-06-17 12:00:00', [
            'customer_payable_amount' => 70,
        ]);

        $payload = $this->actingAs($admin)
            ->getJson(route('dashboard.total-sales', ['period' => 'today']))
            ->assertOk()
            ->json();

        $this->assertSame(1, array_sum($payload['completed_orders']));
        $this->assertSame(0, array_sum($payload['incomplete_orders']));
        $this->assertEquals(70.0, array_sum($payload['completed_sales']));
        $this->assertEquals(0.0, array_sum($payload['incomplete_sales']));
    }

    public function test_orders_from_different_companies_and_unassigned_cca_are_included(): void
    {
        $admin = $this->makeAdmin(['dashboard.view']);
        $north = $this->makeCompany('North Reseller Co');
        $south = $this->makeCompany('South Reseller Co');

        $this->makeOrder(OrderStatus::PENDING, '2026-06-17 10:00:00', [
            'reseller_company_id' => $north->id,
            'cca_id' => null,
            'customer_payable_amount' => 15,
        ]);
        $this->makeOrder(OrderStatus::DELIVERED, '2026-06-17 11:00:00', [
            'reseller_company_id' => $south->id,
            'cca_id' => null,
            'customer_payable_amount' => 35,
        ]);

        $payload = $this->actingAs($admin)
            ->getJson(route('dashboard.total-sales', ['period' => 'today']))
            ->assertOk()
            ->json();

        $this->assertSame(1, array_sum($payload['completed_orders']));
        $this->assertSame(1, array_sum($payload['incomplete_orders']));
        $this->assertEquals(35.0, array_sum($payload['completed_sales']));
        $this->assertEquals(15.0, array_sum($payload['incomplete_sales']));
    }

    public function test_chart_query_does_not_join_related_tables_or_duplicate_orders(): void
    {
        $admin = $this->makeAdmin(['dashboard.view']);
        $this->makeOrder(OrderStatus::DELIVERED, '2026-06-17 12:00:00', [
            'customer_payable_amount' => 20,
        ]);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $payload = $this->actingAs($admin)
            ->getJson(route('dashboard.total-sales', ['period' => 'today']))
            ->assertOk()
            ->json();

        $this->assertSame(1, array_sum($payload['completed_orders']));

        foreach (DB::getQueryLog() as $query) {
            $sql = strtolower((string) $query['query']);
            if (! str_contains($sql, 'from "orders"') && ! str_contains($sql, 'from `orders`') && ! str_contains($sql, 'from orders')) {
                continue;
            }

            $this->assertStringNotContainsString(' join ', $sql);
            $this->assertStringNotContainsString('reseller_settlement', $sql);
            $this->assertStringNotContainsString('shipments', $sql);
        }
    }

    public function test_missing_buckets_are_zero_filled_and_series_stay_aligned(): void
    {
        $admin = $this->makeAdmin(['dashboard.view']);
        $this->makeOrder(OrderStatus::PENDING, '2026-06-17 03:10:00', [
            'customer_payable_amount' => 12,
        ]);

        $payload = $this->actingAs($admin)
            ->getJson(route('dashboard.total-sales', ['period' => 'today']))
            ->assertOk()
            ->json();

        $this->assertCount(24, $payload['labels']);
        $this->assertCount(24, $payload['completed_orders']);
        $this->assertCount(24, $payload['incomplete_orders']);
        $this->assertCount(24, $payload['completed_sales']);
        $this->assertCount(24, $payload['incomplete_sales']);
        $this->assertSame(1, $payload['incomplete_orders'][3]);
        $this->assertSame(0, $payload['incomplete_orders'][4]);
        $this->assertSame(0, $payload['completed_orders'][3]);
    }

    public function test_invalid_period_is_rejected_and_endpoint_requires_dashboard_permission(): void
    {
        $this->getJson(route('dashboard.total-sales'))
            ->assertUnauthorized();

        $employee = $this->makeAdmin(['orders.view']);
        $this->actingAs($employee)
            ->getJson(route('dashboard.total-sales'))
            ->assertForbidden();

        $admin = $this->makeAdmin(['dashboard.view']);
        $this->actingAs($admin)
            ->getJson(route('dashboard.total-sales', ['period' => 'this_year']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('period');
    }

    public function test_default_json_period_is_all_time(): void
    {
        $admin = $this->makeAdmin(['dashboard.view']);

        $this->actingAs($admin)
            ->getJson(route('dashboard.total-sales'))
            ->assertOk()
            ->assertJsonPath('period', AdminDashboardTotalSalesService::DEFAULT_PERIOD)
            ->assertJsonPath('period_label', 'All Time');
    }

    public function test_mixed_currencies_do_not_combine_sales_amounts(): void
    {
        $admin = $this->makeAdmin(['dashboard.view']);
        $this->makeOrder(OrderStatus::DELIVERED, '2026-06-17 10:00:00', [
            'customer_payable_amount' => 20,
            'currency_code_snapshot' => 'LKR',
        ]);
        $this->makeOrder(OrderStatus::DELIVERED, '2026-06-17 11:00:00', [
            'customer_payable_amount' => 30,
            'currency_code_snapshot' => 'MYR',
            'market_code_snapshot' => 'my',
        ]);

        $payload = $this->actingAs($admin)
            ->getJson(route('dashboard.total-sales', ['period' => 'today']))
            ->assertOk()
            ->json();

        $this->assertSame(2, array_sum($payload['completed_orders']));
        $this->assertTrue($payload['mixed_currencies']);
        $this->assertFalse($payload['sales_available']);
        $this->assertEquals(0.0, array_sum($payload['completed_sales']));
    }

    public function test_all_time_uses_yearly_buckets_when_history_is_longer_than_the_monthly_limit(): void
    {
        $admin = $this->makeAdmin(['dashboard.view']);
        $this->makeOrder(OrderStatus::DELIVERED, '2022-01-15 10:00:00', [
            'customer_payable_amount' => 18,
        ]);
        $this->makeOrder(OrderStatus::PENDING, '2026-06-17 10:00:00', [
            'customer_payable_amount' => 9,
        ]);

        $payload = $this->actingAs($admin)
            ->getJson(route('dashboard.total-sales', ['period' => 'all_time']))
            ->assertOk()
            ->json();

        $this->assertSame('year', $payload['interval']);
        $this->assertSame(['2022', '2023', '2024', '2025', '2026'], $payload['labels']);
        $this->assertSame(1, $payload['completed_orders'][0]);
        $this->assertSame(1, $payload['incomplete_orders'][4]);
    }
}

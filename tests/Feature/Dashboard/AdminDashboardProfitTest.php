<?php

namespace Tests\Feature\Dashboard;

use App\Services\Dashboard\AdminDashboardProfitService;
use Feeder\Core\Enums\OrderStatus;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsAdminDashboardFixtures;
use Tests\TestCase;

/**
 * Admin dashboard Profit chart against an isolated database.
 *
 * Test time is Wednesday 2026-06-17 15:30 UTC, so the previous periods are
 * 16 Jun, 8-14 Jun, May 2026 and 2025.
 */
class AdminDashboardProfitTest extends TestCase
{
    use BuildsAdminDashboardFixtures;

    public function test_each_filter_covers_its_period_with_exact_date_boundaries(): void
    {
        foreach ([
            '2024-12-31' => '1.00',
            '2025-01-01' => '2.00',
            '2025-12-31' => '4.00',
            '2026-04-30' => '8.00',
            '2026-05-01' => '16.00',
            '2026-05-31' => '32.00',
            '2026-06-07' => '64.00',
            '2026-06-08' => '128.00',
            '2026-06-14' => '256.00',
            '2026-06-15' => '512.00',
            '2026-06-16' => '1024.00',
            '2026-06-17' => '2048.00',
        ] as $date => $gross) {
            $this->remit($date, $gross);
        }

        $expected = [
            'last_day' => ['1024.00', 'day', 1, '16 Jun', '16 Jun'],
            'last_week' => ['384.00', 'day', 7, 'Mon 08', 'Sun 14'],
            'last_month' => ['48.00', 'day', 31, '01 May', '31 May'],
            'last_year' => ['6.00', 'month', 12, 'Jan 2025', 'Dec 2025'],
            'all_time' => ['4095.00', 'month', 19, 'Dec 2024', 'Jun 2026'],
        ];

        foreach ($expected as $period => [$total, $interval, $count, $first, $last]) {
            $chart = $this->chart($period);

            $this->assertSame($period, $chart['period']);
            $this->assertSame($interval, $chart['interval'], $period);
            $this->assertCount($count, $chart['labels'], $period);
            $this->assertSame($first, $chart['labels'][0]);
            $this->assertSame($last, $chart['labels'][$count - 1]);
            $this->assertSame($total, $chart['series'][0]['total'], $period);
            $this->assertCount($count, $chart['series'][0]['profit']);
            $this->assertSame($total, $this->sum($chart['series'][0]['profit']));
        }
    }

    public function test_profit_deducts_each_paid_component_once_on_its_payment_date(): void
    {
        $this->remit('2026-05-10', '1000.00', '100.10');
        $this->pay('reseller', '200.20', '2026-05-12 23:59:59');
        $this->pay('supplier', '300.30', '2026-05-13 00:00:00');
        $this->payIntroducer('50.05', '2026-05-31');

        $series = $this->chart('last_month')['series'][0];

        $this->assertSame('899.90', $series['revenue']);
        $this->assertSame('200.20', $series['reseller_paid']);
        $this->assertSame('300.30', $series['supplier_paid']);
        $this->assertSame('50.05', $series['introducer_paid']);
        $this->assertSame('349.35', $series['total']);
        $this->assertSame('LKR 349.35', $series['total_label']);
        $this->assertSame('899.90', $series['profit'][9]);
        $this->assertSame('-200.20', $series['profit'][11]);
        $this->assertSame('-300.30', $series['profit'][12]);
        $this->assertSame('-50.05', $series['profit'][30]);
        $this->assertSame('0.00', $series['profit'][0]);
    }

    public function test_payments_outside_the_period_and_unpaid_settlements_are_not_deducted(): void
    {
        $this->remit('2026-05-10', '1000.00');
        $this->makeInvoice('reseller', '400.00');
        $this->makeInvoice('supplier', '500.00');
        DB::table('introducer_bonus_monthly_batches')->insert(['payable_total' => 60]);
        $this->pay('reseller', '10.00', '2026-04-30 23:59:59');
        $this->pay('supplier', '20.00', '2026-06-01 00:00:00');
        $this->payIntroducer('30.00', '2026-06-01');

        $this->assertSame('1000.00', $this->chart('last_month')['series'][0]['total']);
        $this->assertSame('940.00', $this->chart('all_time')['series'][0]['total']);
    }

    public function test_partial_payments_and_reversals_use_actual_cash_and_their_own_dates(): void
    {
        $this->remit('2026-05-01', '1000.00');
        $invoice = $this->makeInvoice('reseller', '600.00');
        $this->pay('reseller', '150.00', '2026-05-05 10:00:00', $invoice);
        $this->pay('reseller', '250.00', '2026-05-06 10:00:00', $invoice);
        $this->pay('reseller', '250.00', '2026-05-20 10:00:00', $invoice, 'REVERSAL');

        $series = $this->chart('last_month')['series'][0];

        $this->assertSame('150.00', $series['reseller_paid']);
        $this->assertSame('850.00', $series['total']);
        $this->assertSame('-250.00', $series['profit'][5]);
        $this->assertSame('250.00', $series['profit'][19]);
    }

    public function test_payments_on_voided_settlements_are_not_deducted(): void
    {
        $this->remit('2026-05-01', '100.00');
        $this->pay('supplier', '10.00', '2026-05-05 10:00:00', $this->makeInvoice('supplier', '10.00', 'VOIDED'));
        $this->pay('reseller', '20.00', '2026-05-05 10:00:00', $this->makeInvoice('reseller', '20.00', 'ISSUED', true));

        $this->assertSame('100.00', $this->chart('last_month')['series'][0]['total']);
    }

    public function test_revenue_uses_the_existing_income_basis_and_never_order_value_or_two_sources(): void
    {
        // Order value of 100 is ignored; an order without a remittance earns nothing.
        $this->remit('2026-05-01', '70.00', '20.00');
        $this->makeOrder(OrderStatus::DELIVERED, '2026-05-01 10:00:00');

        // One approved transfer replaces the gross amount.
        $this->submitTransfer($this->remit('2026-05-02', '0.00', '20.00'), '500.00');

        // Two approved transfers are ambiguous, so the gross amount is kept.
        $ambiguous = $this->remit('2026-05-03', '90.00', '20.00');
        $this->submitTransfer($ambiguous, '90.00');
        $this->submitTransfer($ambiguous, '90.00');

        // A transfer that is not approved is not income.
        $this->submitTransfer($this->remit('2026-05-04', '30.00', '20.00'), '999.00', 'PENDING');

        $profit = $this->chart('last_month')['series'][0]['profit'];

        $this->assertSame(['50.00', '480.00', '70.00', '10.00'], array_slice($profit, 0, 4));
        $this->assertSame('610.00', $this->sum($profit));
    }

    public function test_remittance_without_a_business_date_uses_the_market_local_applied_day(): void
    {
        $market = DB::table('markets')->insertGetId(['code' => 'lk']);
        // 18:29 UTC is 23:59 in Colombo; 18:30 UTC is midnight on the next day.
        $this->remit(null, '10.00', '0.00', ['applied_at' => '2026-04-30 18:29:00'], ['market_id' => $market]);
        $this->remit(null, '20.00', '0.00', ['applied_at' => '2026-04-30 18:30:00'], ['market_id' => $market]);
        $this->remit(null, '40.00', '0.00', ['applied_at' => '2026-05-31 18:30:00'], ['market_id' => $market]);

        $chart = $this->chart('last_month');

        $this->assertSame('20.00', $chart['series'][0]['total']);
        $this->assertSame('20.00', $chart['series'][0]['profit'][0]);
        $this->assertSame('70.00', $this->chart('all_time')['series'][0]['total']);
        $this->assertSame(0, $chart['omitted_remittances']);
    }

    public function test_remittances_are_grouped_by_the_resolved_currency_alias(): void
    {
        $market = DB::table('markets')->insertGetId(['code' => 'lk']);

        foreach (['2026-05-10', null] as $businessDate) {
            $applied = ['applied_at' => '2026-05-10 10:00:00'];
            $order = ['market_id' => $market, 'currency_code_snapshot' => 'LKR'];

            $this->remit($businessDate, '10.00', '0.00', $applied, $order);
            $this->remit($businessDate, '20.00', '0.00', ['currency_code' => 'lkr', ...$applied], $order);
            $this->remit($businessDate, '40.00', '0.00', ['currency_code' => '', ...$applied], $order);
            $this->remit($businessDate, '80.00', '0.00', ['currency_code' => null, ...$applied], $order);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        $series = $this->chart('last_month')['series'];
        $queries = array_values(array_filter(
            array_column(DB::getQueryLog(), 'query'),
            static fn (string $sql): bool => str_contains($sql, 'courier_remittance_applications'),
        ));
        DB::disableQueryLog();

        $this->assertSame(['LKR'], array_column($series, 'currency_code'));
        $this->assertSame('300.00', $series[0]['total']);
        $this->assertCount(2, $queries);

        // MySQL accepts a repeated expression that MariaDB rejects with error 1055,
        // so the grouping itself is asserted as well as the result.
        foreach ($queries as $sql) {
            $this->assertMatchesRegularExpression('/group by [`"]entry_currency[`"], /', $sql);
        }
    }

    public function test_incomplete_remittances_are_reported_and_left_out(): void
    {
        $this->remit('2026-05-01', '100.00');
        $this->remit('2026-05-01', null);
        $this->remit('2026-05-02', '80.00', null);

        $chart = $this->chart('last_month');

        $this->assertSame('100.00', $chart['series'][0]['total']);
        $this->assertSame(2, $chart['omitted_remittances']);
    }

    public function test_all_companies_are_included_and_currencies_are_never_added_together(): void
    {
        $this->remit('2026-05-01', '100.00', '0.00', [], ['reseller_id' => 1, 'reseller_company_id' => 1]);
        $this->remit('2026-05-01', '200.00', '0.00', [], ['reseller_id' => 2, 'reseller_company_id' => 2]);
        $this->remit('2026-05-01', '30.00', '0.00', ['currency_code' => null], ['currency_code_snapshot' => 'MYR']);
        $this->pay('supplier', '5.00', '2026-05-02 10:00:00', null, 'PAYMENT', 'MYR');

        $series = $this->chart('last_month')['series'];

        $this->assertSame(['LKR', 'MYR'], array_column($series, 'currency_code'));
        $this->assertSame(['300.00', '25.00'], array_column($series, 'total'));
    }

    public function test_a_period_without_records_is_zero_filled_and_empty(): void
    {
        $chart = $this->chart('last_month');

        $this->assertFalse($chart['has_data']);
        $this->assertSame([], $chart['series']);
        $this->assertCount(31, $chart['labels']);
        $this->assertCount(1, $this->chart('all_time')['labels']);
    }

    public function test_all_time_switches_to_years_for_long_history(): void
    {
        $this->remit('2022-02-01', '10.00');
        $this->remit('2026-06-17', '20.00');

        $chart = $this->chart('all_time');

        $this->assertSame(['2022', '2023', '2024', '2025', '2026'], $chart['labels']);
        $this->assertSame(['10.00', '0.00', '0.00', '0.00', '20.00'], $chart['series'][0]['profit']);
    }

    public function test_query_count_does_not_grow_with_records(): void
    {
        $this->remit('2026-05-01', '10.00');
        $this->pay('supplier', '1.00', '2026-05-01 10:00:00');
        $few = $this->countQueries();

        for ($i = 0; $i < 10; $i++) {
            $this->remit('2026-05-02', '10.00');
            $this->pay('supplier', '1.00', '2026-05-02 10:00:00');
        }

        $this->assertSame($few, $this->countQueries());
    }

    public function test_dashboard_renders_the_live_chart_with_last_month_selected(): void
    {
        $this->remit('2026-05-10', '1234.50');

        $html = $this->actingAs($this->makeAdmin(['dashboard.view', 'finance.overview.view']))
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('LKR 1,234.50')
            ->assertSee('data-live-profit="1"', false)
            ->assertSee('admin-dashboard-profit.js', false)
            ->assertDontSee('$359K')
            ->getContent();

        $this->assertMatchesRegularExpression('/id="profitPeriodToggle"[^>]*>\s*Last Month\s*</', $html);

        foreach (array_keys(AdminDashboardProfitService::PERIOD_LABELS) as $period) {
            $this->assertStringContainsString('data-period="'.$period.'"', $html);
        }
    }

    public function test_profit_requires_the_financial_overview_permission(): void
    {
        $this->remit('2026-05-10', '1234.50');
        $this->getJson(route('dashboard.profit'))->assertUnauthorized();

        $employee = $this->makeAdmin(['dashboard.view']);
        $this->actingAs($employee)->getJson(route('dashboard.profit'))->assertForbidden();
        $this->actingAs($employee)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('View Financial Overview permission')
            ->assertDontSee('1,234.50')
            ->assertDontSee('adminProfitChartData', false);
    }

    public function test_endpoint_defaults_to_last_month_and_rejects_unknown_periods(): void
    {
        $this->actingAs($this->makeAdmin(['dashboard.view', 'finance.overview.view']));

        $this->getJson(route('dashboard.profit'))
            ->assertOk()
            ->assertJsonPath('period', 'last_month')
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->getJson(route('dashboard.profit', ['period' => 'all_time']))
            ->assertOk()
            ->assertJsonPath('period_label', 'All Time');
        $this->getJson(route('dashboard.profit', ['period' => 'this_week']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('period');
    }

    /**
     * @return array<string, mixed>
     */
    private function chart(string $period): array
    {
        return $this->app->make(AdminDashboardProfitService::class)->chart($period);
    }

    private function countQueries(): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->chart('all_time');
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    /**
     * @param  list<string>  $amounts
     */
    private function sum(array $amounts): string
    {
        return array_reduce($amounts, static fn (string $sum, string $amount): string => bcadd($sum, $amount, 2), '0.00');
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @param  array<string, mixed>  $order
     */
    private function remit(
        ?string $businessDate,
        ?string $gross,
        ?string $charge = '0.00',
        array $overrides = [],
        array $order = [],
    ): int {
        $orderId = $this->makeOrder(OrderStatus::DELIVERED, '2026-05-01 10:00:00', $order)->id;

        DB::table('courier_remittance_applications')->insert(array_merge([
            'order_id' => $orderId,
            'gross_remittance_amount' => $gross,
            'courier_charge_amount' => $charge,
            'currency_code' => 'LKR',
            'business_date' => $businessDate,
            'applied_at' => '2026-06-17 10:00:00',
        ], $overrides));

        return $orderId;
    }

    private function submitTransfer(int $orderId, string $amount, string $reviewStatus = 'APPROVED'): void
    {
        DB::table('order_payment_submissions')->insert([
            'order_id' => $orderId,
            'method' => 'BANK_TRANSFER',
            'review_status' => $reviewStatus,
            'amount' => $amount,
        ]);
    }

    private function makeInvoice(string $side, string $total, string $status = 'ISSUED', bool $voidedBatch = false): int
    {
        return DB::table($side.'_settlement_invoices')->insertGetId([
            'batch_id' => DB::table($side.'_settlement_batches')->insertGetId([
                'voided_at' => $voidedBatch ? '2026-05-06 10:00:00' : null,
            ]),
            'instruction_status' => $status,
            'total' => $total,
        ]);
    }

    private function pay(
        string $side,
        string $amount,
        string $confirmedAt,
        ?int $invoiceId = null,
        string $entryType = 'PAYMENT',
        string $currency = 'LKR',
    ): void {
        DB::table($side.'_payments')->insert([
            'entry_type' => $entryType,
            'invoice_id' => $invoiceId ?? $this->makeInvoice($side, $amount),
            'currency_code_snapshot' => $currency,
            'amount' => $amount,
            'confirmed_at' => $confirmedAt,
        ]);
    }

    private function payIntroducer(string $amount, string $paidOn): void
    {
        DB::table('introducer_bonus_payments')->insert([
            'batch_id' => DB::table('introducer_bonus_monthly_batches')->insertGetId(['payable_total' => $amount]),
            'currency_code_snapshot' => 'LKR',
            'amount' => $amount,
            'paid_on' => $paidOn,
        ]);
    }
}

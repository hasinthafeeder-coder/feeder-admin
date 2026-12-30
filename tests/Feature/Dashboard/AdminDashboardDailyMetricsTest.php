<?php

namespace Tests\Feature\Dashboard;

use App\Services\Dashboard\AdminDashboardDailyMetricsService;
use Feeder\Core\Enums\OrderStatus;
use Feeder\Core\Models\Order;
use Feeder\Core\Services\IntroducerBonus\IntroducerBonusMonthlySettlementService;
use Feeder\Core\Services\Order\SupplierReturnScanService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\Support\BuildsAdminDashboardFixtures;
use Tests\TestCase;

/**
 * Orders Overview figures and Today Total Sale against an isolated database.
 *
 * The clock is 2026-06-17 21:00 in Sri Lanka, so in UTC yesterday runs from
 * 2026-06-15 18:30 to 2026-06-16 18:30 and today ends at 2026-06-17 18:30.
 *
 * Never uses the shared dropshipping database.
 */
class AdminDashboardDailyMetricsTest extends TestCase
{
    use BuildsAdminDashboardFixtures {
        setUp as setUpDashboard;
    }

    private const YESTERDAY = '2026-06-16 08:00:00';

    private const TODAY = '2026-06-17 08:00:00';

    private int $lk;

    private int $my;

    protected function setUp(): void
    {
        $this->setUpDashboard();

        $this->lk = $this->market('lk', 'LKR');
        $this->my = $this->market('my', 'MYR');
    }

    public function test_a_day_without_records_shows_real_zeros(): void
    {
        $this->assertSame([
            'paid_orders_value' => 'LKR 0.00',
            'paid_orders_count' => '0',
            'money_received_orders' => '0',
            'return_orders' => '0',
            'company_bonus' => 'LKR 0.00',
            'collected_service_charge' => 'LKR 0.00',
            'today_sales' => 'LKR 0.00',
            'today_orders' => '0',
        ], array_map(static fn (array $metric): ?string => $metric['value'], $this->metrics()));
    }

    public function test_every_figure_counts_only_sri_lanka_market_orders(): void
    {
        foreach ([[$this->lk, 'lk', 'LKR'], [$this->my, 'my', 'MYR']] as [$market, $code, $currency]) {
            $attributes = [
                'market_id' => $market,
                'market_code_snapshot' => $code,
                'currency_code_snapshot' => $currency,
            ];
            $delivered = $this->makeOrder(OrderStatus::DELIVERED, self::TODAY, $attributes);
            $returned = $this->makeOrder(OrderStatus::RETURNED, '2026-06-01 08:00:00', $attributes);
            $this->remit($delivered, '500.00', '2026-06-16', ['currency_code' => $currency]);
            $this->event($delivered, OrderStatus::DELIVERED, self::YESTERDAY);
            $this->event($returned, OrderStatus::RETURNED, self::YESTERDAY, SupplierReturnScanService::HISTORY_REASON_COURIER_REPORT);
            $this->paidInvoice([[$delivered, '75.00']], self::TODAY, currency: $currency);
        }

        $this->assertValues([
            'paid_orders_value' => 'LKR 500.00',
            'paid_orders_count' => '1',
            'money_received_orders' => '1',
            'return_orders' => '1',
            'collected_service_charge' => 'LKR 75.00',
            'today_sales' => 'LKR 100.00',
            'today_orders' => '1',
        ]);
    }

    public function test_paid_value_uses_cod_or_the_approved_transfer_but_never_both(): void
    {
        $cod = $this->lkOrder(OrderStatus::DELIVERED);
        $this->remit($cod, '1000.00', '2026-06-16');

        $transfer = $this->lkOrder(OrderStatus::DELIVERED);
        $this->remit($transfer, '700.00', '2026-06-16');
        $this->transfer($transfer, 'APPROVED', '900.50');
        $this->transfer($transfer, 'REJECTED', '900.50');

        $rejected = $this->lkOrder(OrderStatus::DELIVERED);
        $this->remit($rejected, '300.00', '2026-06-16');
        $this->transfer($rejected, 'REJECTED', '5000.00');

        $this->assertValues(['paid_orders_value' => 'LKR 2,200.50', 'paid_orders_count' => '3']);
    }

    public function test_paid_orders_use_the_settlement_date_with_the_applied_time_as_fallback(): void
    {
        foreach (['2026-06-15', '2026-06-17'] as $otherDay) {
            $this->remit($this->lkOrder(OrderStatus::DELIVERED), '1.00', $otherDay, ['applied_at' => self::YESTERDAY]);
        }

        foreach ([
            '2026-06-15 18:29:59' => '10.00',
            '2026-06-15 18:30:00' => '20.00',
            '2026-06-16 18:29:59' => '40.00',
            '2026-06-16 18:30:00' => '80.00',
        ] as $appliedAt => $amount) {
            $this->remit($this->lkOrder(OrderStatus::DELIVERED), $amount, null, ['applied_at' => $appliedAt]);
        }

        $this->assertValues(['paid_orders_value' => 'LKR 60.00', 'paid_orders_count' => '2']);
    }

    public function test_paid_orders_are_grouped_by_the_resolved_currency_alias(): void
    {
        foreach (['LKR' => '10.00', 'lkr' => '20.00', '' => '40.00', 'MYR' => '5.00'] as $currency => $amount) {
            $order = $this->lkOrder(OrderStatus::DELIVERED, overrides: ['currency_code_snapshot' => 'LKR']);
            $this->remit($order, $amount, '2026-06-16', ['currency_code' => $currency]);
        }

        $order = $this->lkOrder(OrderStatus::DELIVERED, overrides: ['currency_code_snapshot' => 'LKR']);
        $this->remit($order, '80.00', '2026-06-16', ['currency_code' => null]);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $metrics = $this->metrics();
        $queries = array_values(array_filter(
            array_column(DB::getQueryLog(), 'query'),
            static fn (string $sql): bool => str_contains($sql, 'courier_remittance_applications'),
        ));
        DB::disableQueryLog();

        $this->assertSame('LKR 150.00 + MYR 5.00', $metrics['paid_orders_value']['value']);
        $this->assertSame('5', $metrics['paid_orders_count']['value']);

        // MySQL accepts a repeated expression that MariaDB rejects with error 1055,
        // so the grouping itself is asserted as well as the result.
        $this->assertCount(1, $queries);
        $this->assertMatchesRegularExpression('/group by [`"]currency[`"]$/', $queries[0]);
    }

    public function test_unpaid_and_unrecorded_settlements_are_not_counted_as_paid(): void
    {
        $this->lkOrder(OrderStatus::DELIVERED);
        $this->remit($this->lkOrder(OrderStatus::DELIVERED), '0.00', '2026-06-16');
        $this->remit($this->lkOrder(OrderStatus::DELIVERED), '250.00', '2026-06-16');
        $this->remit($this->lkOrder(OrderStatus::DELIVERED), null, '2026-06-16');

        $metrics = $this->metrics();

        $this->assertSame('LKR 250.00', $metrics['paid_orders_value']['value']);
        $this->assertSame('1', $metrics['paid_orders_count']['value']);
        $this->assertSame('1 settled order has no recorded amount and is not included.', $metrics['paid_orders_value']['note']);
    }

    public function test_paid_value_is_unavailable_when_no_settled_order_has_an_amount(): void
    {
        $this->remit($this->lkOrder(OrderStatus::DELIVERED), null, '2026-06-16');

        $this->assertValues(['paid_orders_value' => null, 'paid_orders_count' => '0']);
    }

    public function test_delivered_and_returned_orders_use_the_event_time_and_count_each_order_once(): void
    {
        $delivered = $this->lkOrder(OrderStatus::DELIVERED);
        $this->event($delivered, OrderStatus::DELIVERED, '2026-06-15 18:30:00');
        $this->event($delivered, OrderStatus::DELIVERED, '2026-06-16 18:29:59');
        $this->event($this->lkOrder(OrderStatus::DELIVERED), OrderStatus::DELIVERED, '2026-06-15 18:29:59');
        $this->event($this->lkOrder(OrderStatus::DELIVERED), OrderStatus::DELIVERED, '2026-06-16 18:30:00');
        // Currently delivered, but without a recorded event on any day.
        $this->lkOrder(OrderStatus::DELIVERED);

        $reason = SupplierReturnScanService::HISTORY_REASON_COURIER_REPORT;
        $returned = $this->lkOrder(OrderStatus::RETURNED);
        $this->event($returned, OrderStatus::RETURNED, self::YESTERDAY, $reason);
        $this->event($returned, OrderStatus::RETURNED, self::YESTERDAY, $reason);
        $this->event($this->lkOrder(OrderStatus::RETURNED), OrderStatus::RETURNED, self::TODAY, $reason);

        $this->assertValues(['money_received_orders' => '1', 'return_orders' => '1']);
    }

    public function test_supplier_scanned_returns_are_not_courier_returns(): void
    {
        $this->event($this->lkOrder(OrderStatus::RETURNED), OrderStatus::RETURNED, self::YESTERDAY, SupplierReturnScanService::HISTORY_REASON);

        $this->assertValues(['return_orders' => '0']);
    }

    public function test_company_bonus_adds_only_the_canonical_lines_dated_today(): void
    {
        $this->confirmImport(self::TODAY);
        $this->mock(IntroducerBonusMonthlySettlementService::class)
            ->shouldReceive('preview')
            ->once()
            ->withArgs(fn ($market, int $year, int $month): bool => $market->id === $this->lk && $year === 2026 && $month === 6)
            ->andReturn([
                'currency_code' => 'LKR',
                'lines' => [
                    ['business_date' => '2026-06-16', 'amount' => '50.00'],
                    ['business_date' => '2026-06-17', 'amount' => '50.00'],
                    ['business_date' => '2026-06-17', 'amount' => '50.00'],
                ],
            ]);

        $this->assertValues(['company_bonus' => 'LKR 100.00']);
        $this->assertDatabaseCount('introducer_bonus_monthly_batches', 0);
    }

    public function test_company_bonus_ignores_bonus_payments_and_skips_the_preview_without_a_confirmed_import(): void
    {
        $this->confirmImport(self::YESTERDAY);
        $this->confirmImport(self::TODAY, 'PREVIEWED');
        DB::table('introducer_bonus_payments')->insert([
            'batch_id' => 1, 'currency_code_snapshot' => 'LKR', 'amount' => '900.00', 'paid_on' => '2026-06-17',
        ]);
        $this->mock(IntroducerBonusMonthlySettlementService::class)->shouldNotReceive('preview');

        $this->assertValues(['company_bonus' => 'LKR 0.00']);
    }

    public function test_company_bonus_is_unavailable_when_the_canonical_calculation_rejects_the_data(): void
    {
        $this->confirmImport(self::TODAY);
        $this->mock(IntroducerBonusMonthlySettlementService::class)
            ->shouldReceive('preview')
            ->andThrow(ValidationException::withMessages(['order' => 'Order A has conflicting dates.']));

        $metric = $this->metrics()['company_bonus'];

        $this->assertNull($metric['value']);
        $this->assertSame('Order A has conflicting dates.', $metric['note']);
    }

    public function test_service_charge_is_collected_once_when_the_invoice_is_fully_paid(): void
    {
        $lines = [[$this->lkOrder(OrderStatus::DELIVERED), '75.00'], [$this->lkOrder(OrderStatus::DELIVERED), '80.25']];
        $invoice = $this->paidInvoice($lines, self::TODAY);
        // An earlier part payment of the same invoice must not repeat its charges.
        $this->payment($invoice, 'PAYMENT', '2026-06-17 07:00:00');

        $offset = [[$this->lkOrder(OrderStatus::DELIVERED), '10.00']];
        $this->paidInvoice($offset, self::TODAY, 'OFFSET_AND_PAID');

        $this->assertValues(['collected_service_charge' => 'LKR 165.25']);
    }

    public function test_uncollected_service_charges_are_left_out(): void
    {
        $line = fn (): array => [[$this->lkOrder(OrderStatus::DELIVERED), '75.00']];

        $this->paidInvoice($line(), self::TODAY, 'PARTIALLY_PAID');
        $this->paidInvoice($line(), self::TODAY, 'PAID', 'VOIDED');
        $this->paidInvoice($line(), '2026-06-16 18:29:59');
        $this->paidInvoice($line(), '2026-06-17 18:30:00');

        $reversed = $this->paidInvoice($line(), self::TODAY);
        $this->payment($reversed, 'REVERSAL', '2026-06-17 09:00:00');
        DB::table('reseller_settlement_invoices')->where('id', $reversed)
            ->update(['payment_status' => 'UNPAID', 'effective_payment_id' => null]);

        $this->assertValues(['collected_service_charge' => 'LKR 0.00']);
    }

    public function test_today_sales_include_every_status_created_today_and_exclude_other_days(): void
    {
        foreach (OrderStatus::cases() as $status) {
            $order = $this->lkOrder($status, self::TODAY);
        }

        // Related rows must not multiply the order amount.
        DB::table('order_items')->insert([
            ['order_id' => $order->id, 'quantity' => 1],
            ['order_id' => $order->id, 'quantity' => 2],
        ]);
        $this->lkOrder(OrderStatus::PENDING, '2026-06-16 18:29:59');
        $this->lkOrder(OrderStatus::PENDING, '2026-06-17 18:30:00');
        $this->lkOrder(OrderStatus::PENDING, '2026-06-16 18:30:00', ['customer_payable_amount' => '1234.56']);

        $count = count(OrderStatus::cases());

        $this->assertValues([
            'today_sales' => 'LKR '.number_format($count * 100 + 1234.56, 2),
            'today_orders' => (string) ($count + 1),
        ]);
    }

    public function test_one_failing_source_does_not_hide_the_other_figures(): void
    {
        $this->lkOrder(OrderStatus::PENDING, self::TODAY);
        Schema::drop('order_status_histories');

        $this->assertValues([
            'money_received_orders' => null,
            'return_orders' => null,
            'paid_orders_count' => '0',
            'today_sales' => 'LKR 100.00',
        ]);
    }

    public function test_the_dashboard_shows_the_figures_and_no_static_values(): void
    {
        $order = $this->lkOrder(OrderStatus::DELIVERED, self::TODAY, ['customer_payable_amount' => '4321.00']);
        $this->remit($order, '8765.00', '2026-06-16');

        $html = $this->actingAs($this->makeAdmin(['dashboard.view']))
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSeeInOrder([
                'Paid Orders Value', 'LKR 8,765.00',
                'Paid Orders (Count)',
                'Money Received Orders',
                'Return Orders',
                'Today Company Bonus',
                'Collected Service Charge',
                'adminTotalSalesCard',
                'Today Total Sale', 'LKR 4,321.00',
                '1 order created today',
            ], false)
            ->getContent();

        foreach (['Delivered Orders', '$84,127', '5,278', '$15,278', '$20,705', '4.75%'] as $removed) {
            $this->assertStringNotContainsString($removed, $html);
        }
    }

    /**
     * @return array<string, array{value: string|null, note: string|null}>
     */
    private function metrics(): array
    {
        return app(AdminDashboardDailyMetricsService::class)->metrics();
    }

    /**
     * @param  array<string, string|null>  $expected
     */
    private function assertValues(array $expected): void
    {
        $metrics = $this->metrics();

        foreach ($expected as $key => $value) {
            $this->assertSame($value, $metrics[$key]['value'], $key);
        }
    }

    private function market(string $code, string $currency): int
    {
        return DB::table('markets')->insertGetId([
            'code' => $code,
            'currency_id' => DB::table('currencies')->insertGetId(['iso_code' => $currency]),
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function lkOrder(OrderStatus $status, string $createdAt = '2026-06-01 08:00:00', array $overrides = []): Order
    {
        return $this->makeOrder($status, $createdAt, ['market_id' => $this->lk, ...$overrides]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function remit(Order $order, ?string $gross, ?string $businessDate, array $overrides = []): void
    {
        DB::table('courier_remittance_applications')->insert([
            'order_id' => $order->id,
            'gross_remittance_amount' => $gross,
            'courier_charge_amount' => '35.00',
            'currency_code' => 'LKR',
            'business_date' => $businessDate,
            'applied_at' => self::TODAY,
            ...$overrides,
        ]);
    }

    private function transfer(Order $order, string $reviewStatus, string $amount): void
    {
        DB::table('order_payment_submissions')->insert([
            'order_id' => $order->id,
            'method' => 'BANK_TRANSFER',
            'review_status' => $reviewStatus,
            'amount' => $amount,
        ]);
    }

    private function event(Order $order, OrderStatus $status, string $at, ?string $reason = null): void
    {
        DB::table('order_status_histories')->insert([
            'order_id' => $order->id,
            'to_status' => $status->value,
            'reason' => $reason,
            'created_at' => $at,
        ]);
    }

    private function confirmImport(string $at, string $status = 'CONFIRMED'): void
    {
        DB::table('courier_receipt_imports')->insert(['status' => $status, 'confirmed_at' => $at]);
    }

    /**
     * @param  list<array{0: Order, 1: string}>  $lines
     */
    private function paidInvoice(
        array $lines,
        string $paidAt,
        string $paymentStatus = 'PAID',
        string $instructionStatus = 'ACTIVE',
        string $currency = 'LKR',
    ): int {
        $invoice = DB::table('reseller_settlement_invoices')->insertGetId([
            'batch_id' => DB::table('reseller_settlement_batches')->insertGetId(['voided_at' => null]),
            'instruction_status' => $instructionStatus,
            'payment_status' => $paymentStatus,
            'total' => '1000.00',
        ]);

        foreach ($lines as [$order, $serviceCharge]) {
            DB::table('reseller_settlement_invoice_lines')->insert([
                'invoice_id' => $invoice,
                'order_id' => $order->id,
                'service_charge_snapshot' => $serviceCharge,
                'currency_code_snapshot' => $currency,
            ]);
        }

        DB::table('reseller_settlement_invoices')->where('id', $invoice)
            ->update(['effective_payment_id' => $this->payment($invoice, 'PAYMENT', $paidAt, $currency)]);

        return $invoice;
    }

    private function payment(int $invoice, string $type, string $at, string $currency = 'LKR'): int
    {
        return DB::table('reseller_payments')->insertGetId([
            'entry_type' => $type,
            'invoice_id' => $invoice,
            'currency_code_snapshot' => $currency,
            'amount' => '1000.00',
            'confirmed_at' => $at,
        ]);
    }
}

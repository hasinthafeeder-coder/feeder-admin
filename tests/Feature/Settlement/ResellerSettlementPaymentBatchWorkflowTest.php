<?php

namespace Tests\Feature\Settlement;

use Carbon\CarbonImmutable;
use Feeder\Core\Enums\ResellerDebtObligationType;
use Feeder\Core\Enums\ResellerReturnReason;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Enums\UserType;
use Feeder\Core\Exceptions\ResellerSettlementException;
use Feeder\Core\Models\Company;
use Feeder\Core\Models\Currency;
use Feeder\Core\Models\Market;
use Feeder\Core\Models\Order;
use Feeder\Core\Models\ResellerDebtObligation;
use Feeder\Core\Models\ResellerEarningObligation;
use Feeder\Core\Models\ResellerPayment;
use Feeder\Core\Models\ResellerSettlementBatch;
use Feeder\Core\Models\ResellerSettlementInvoice;
use Feeder\Core\Models\ResellerSettlementInvoiceLine;
use Feeder\Core\Models\ResellerSettlementReviewItem;
use Feeder\Core\Models\User;
use Feeder\Core\Services\Settlement\ResellerSettlementBatchService;
use Feeder\Core\Services\Settlement\ResellerSettlementGenerationService;
use Feeder\Core\Services\Settlement\ResellerSettlementLockService;
use Feeder\Core\Services\Settlement\ResellerSettlementPaymentService;
use Feeder\Core\Services\UuidService;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Support\UsesIsolatedSqliteResellerSettlementDatabase;
use Tests\TestCase;

/**
 * Core reseller payment-batch workflow tests on an isolated database.
 */
class ResellerSettlementPaymentBatchWorkflowTest extends TestCase
{
    use UsesIsolatedSqliteResellerSettlementDatabase;

    private User $actor;

    private User $reseller;

    private Market $market;

    private Currency $currency;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpIsolatedSqliteResellerSettlementDatabase();
        config([
            'cache.default' => 'array',
            'feeder.markets.timezones.lk' => 'Asia/Colombo',
        ]);

        $this->currency = Currency::query()->create([
            'code' => 'LKR',
        ]);

        $this->market = Market::query()->create([
            'code' => 'lk',
            'currency_id' => $this->currency->id,
            'is_active' => true,
        ]);

        $company = Company::query()->create([
            'uuid' => UuidService::generate(),
            'name' => 'Test Reseller Co',
        ]);

        $this->actor = User::query()->create([
            'uuid' => UuidService::generate(),
            'name' => 'Settlement Actor',
            'email' => 'actor-'.Str::lower(Str::random(6)).'@example.test',
            'password' => Hash::make('password'),
            'user_type' => UserType::SUPER_ADMIN->value,
            'status' => UserStatus::ACTIVE->value,
            'company_id' => null,
        ]);

        $this->reseller = User::query()->create([
            'uuid' => UuidService::generate(),
            'name' => 'Reseller One',
            'email' => 'reseller-'.Str::lower(Str::random(6)).'@example.test',
            'password' => Hash::make('password'),
            'user_type' => 'RESELLER',
            'status' => UserStatus::ACTIVE->value,
            'company_id' => $company->id,
        ]);
    }

    public function test_generation_groups_by_reseller_market_currency_and_allocates_oldest_debt_first(): void
    {
        $this->seedEarning(1001, '2026-10-15', '500.00');
        $this->seedEarning(1002, '2026-10-15', '200.00');
        $olderDebt = $this->seedDebt(2001, '2026-10-01', '100.00');
        $newerDebt = $this->seedDebt(2002, '2026-10-10', '50.00');

        $batch = $this->createDailyBatch('2026-10-15');
        $result = app(ResellerSettlementGenerationService::class)->generate($batch);

        $this->assertSame(1, $result['invoice_count']);
        $this->assertSame(2, $result['earning_line_count']);
        $this->assertSame('700.00', $result['gross_earnings_total']);
        $this->assertSame('150.00', $result['debt_deduction_total']);
        $this->assertSame('550.00', $result['net_payable_total']);

        $invoice = ResellerSettlementInvoice::query()->where('batch_id', $batch->id)->firstOrFail();
        $this->assertSame('700.00', number_format((float) $invoice->gross_earnings_total, 2, '.', ''));
        $this->assertSame('150.00', number_format((float) $invoice->debt_deduction_total, 2, '.', ''));
        $this->assertSame('0.00', number_format((float) $invoice->adjustment_total, 2, '.', ''));
        $this->assertSame('550.00', number_format((float) $invoice->net_payable, 2, '.', ''));

        $allocations = $invoice->debtAllocations()->orderBy('allocation_sequence')->get();
        $this->assertCount(2, $allocations);
        $this->assertSame((int) $olderDebt->id, (int) $allocations[0]->debt_obligation_id);
        $this->assertSame('100.00', number_format((float) $allocations[0]->allocated_amount, 2, '.', ''));
        $this->assertSame((int) $newerDebt->id, (int) $allocations[1]->debt_obligation_id);
        $this->assertSame('50.00', number_format((float) $allocations[1]->allocated_amount, 2, '.', ''));

        $this->assertSame('0.00', number_format((float) $olderDebt->fresh()->outstanding_amount, 2, '.', ''));
        $this->assertSame('0.00', number_format((float) $newerDebt->fresh()->outstanding_amount, 2, '.', ''));
    }

    public function test_partial_debt_allocation_leaves_remaining_outstanding(): void
    {
        $this->seedEarning(1101, '2026-10-15', '80.00');
        $debt = $this->seedDebt(2101, '2026-10-01', '100.00');

        $batch = $this->createDailyBatch('2026-10-15');
        app(ResellerSettlementGenerationService::class)->generate($batch);

        $invoice = ResellerSettlementInvoice::query()->where('batch_id', $batch->id)->firstOrFail();
        $this->assertSame('80.00', number_format((float) $invoice->debt_deduction_total, 2, '.', ''));
        $this->assertSame('0.00', number_format((float) $invoice->net_payable, 2, '.', ''));
        $this->assertSame('0.00', number_format((float) $invoice->outstanding_balance, 2, '.', ''));
        $this->assertSame('0.00', number_format((float) $invoice->amount_paid, 2, '.', ''));
        $this->assertSame(ResellerSettlementInvoice::PAYMENT_STATUS_UNPAID, $invoice->payment_status);
        $this->assertNull($invoice->effective_payment_id);
        $this->assertSame(0, ResellerPayment::query()->where('invoice_id', $invoice->id)->count());
        $this->assertSame('20.00', number_format((float) $debt->fresh()->outstanding_amount, 2, '.', ''));
    }

    public function test_negative_gross_is_flagged_for_review_and_excluded_from_invoices(): void
    {
        $this->seedEarning(1201, '2026-10-15', '100.00');
        $this->seedEarning(1202, '2026-10-15', '-25.00');

        $batch = $this->createDailyBatch('2026-10-15');
        $result = app(ResellerSettlementGenerationService::class)->generate($batch);

        $this->assertSame(1, $result['invoice_count']);
        $this->assertSame(1, $result['review_item_count']);
        $this->assertSame(1, ResellerSettlementReviewItem::query()->where('batch_id', $batch->id)->count());
        $this->assertSame(
            1,
            ResellerSettlementInvoiceLine::query()
                ->whereHas('invoice', fn ($q) => $q->where('batch_id', $batch->id))
                ->count()
        );
    }

    public function test_duplicate_generation_does_not_duplicate_allocations_for_same_earnings(): void
    {
        $this->seedEarning(1301, '2026-10-15', '300.00');
        $debt = $this->seedDebt(2301, '2026-10-01', '40.00');

        $batch = $this->createDailyBatch('2026-10-15');
        $generation = app(ResellerSettlementGenerationService::class);
        $generation->generate($batch);
        $generation->generate($batch->fresh());

        $this->assertSame(1, ResellerSettlementInvoice::query()->where('batch_id', $batch->id)->count());
        $this->assertSame(1, ResellerSettlementInvoiceLine::query()->count());
        $this->assertSame(1, $batch->fresh()->debtAllocations()->count());
        $this->assertSame('0.00', number_format((float) $debt->fresh()->outstanding_amount, 2, '.', ''));
    }

    public function test_already_allocated_earning_is_excluded_from_new_catch_up_batch(): void
    {
        $this->seedEarning(1401, '2026-10-15', '120.00');

        $daily = $this->createDailyBatch('2026-10-15');
        app(ResellerSettlementGenerationService::class)->generate($daily);
        app(ResellerSettlementLockService::class)->lock($daily->fresh(), $this->actor);

        $catchUp = app(ResellerSettlementBatchService::class)->createCatchUpBatch(
            $this->market,
            $this->actor,
            CarbonImmutable::parse('2026-10-15 12:00:00', 'Asia/Colombo'),
        );
        $result = app(ResellerSettlementGenerationService::class)->generate($catchUp);

        $this->assertSame(0, $result['invoice_count']);
        $this->assertSame(1, $result['skipped_already_allocated_count']);
    }

    public function test_partial_payment_and_overpayment_prevention(): void
    {
        $this->seedEarning(1501, '2026-10-15', '200.00');
        $batch = $this->createDailyBatch('2026-10-15');
        app(ResellerSettlementGenerationService::class)->generate($batch);
        app(ResellerSettlementLockService::class)->lock($batch->fresh(), $this->actor);

        $invoice = ResellerSettlementInvoice::query()->where('batch_id', $batch->id)->firstOrFail();
        $payments = app(ResellerSettlementPaymentService::class);

        $first = $payments->record(
            $invoice,
            $this->actor,
            '50.00',
            (int) $this->currency->id,
            'pay-key-1',
            true,
            'REF-1',
        );

        $invoice->refresh();
        $this->assertSame(ResellerSettlementInvoice::PAYMENT_STATUS_PARTIALLY_PAID, $invoice->payment_status);
        $this->assertSame('50.00', number_format((float) $invoice->amount_paid, 2, '.', ''));
        $this->assertSame('150.00', number_format((float) $invoice->outstanding_balance, 2, '.', ''));
        $this->assertSame((int) $first->id, (int) $invoice->effective_payment_id);

        try {
            $payments->record(
                $invoice->fresh(),
                $this->actor,
                '200.00',
                (int) $this->currency->id,
                'pay-key-over',
                true,
            );
            $this->fail('Expected overpayment exception');
        } catch (ResellerSettlementException $exception) {
            $this->assertSame('RESELLER_SETTLEMENT_PAYMENT_OVERPAYMENT', $exception->errorCode);
        }

        $payments->record(
            $invoice->fresh(),
            $this->actor,
            '150.00',
            (int) $this->currency->id,
            'pay-key-2',
            true,
        );

        $invoice->refresh();
        $this->assertSame(ResellerSettlementInvoice::PAYMENT_STATUS_PAID, $invoice->payment_status);
        $this->assertSame('0.00', number_format((float) $invoice->outstanding_balance, 2, '.', ''));
        $this->assertSame(2, ResellerPayment::query()->where('invoice_id', $invoice->id)->count());
    }

    public function test_payment_idempotency_returns_same_row(): void
    {
        $this->seedEarning(1601, '2026-10-15', '90.00');
        $batch = $this->createDailyBatch('2026-10-15');
        app(ResellerSettlementGenerationService::class)->generate($batch);
        app(ResellerSettlementLockService::class)->lock($batch->fresh(), $this->actor);
        $invoice = ResellerSettlementInvoice::query()->where('batch_id', $batch->id)->firstOrFail();

        $payments = app(ResellerSettlementPaymentService::class);
        $first = $payments->record($invoice, $this->actor, '90.00', (int) $this->currency->id, 'idem-90', true);
        $second = $payments->record($invoice->fresh(), $this->actor, '90.00', (int) $this->currency->id, 'idem-90', true);

        $this->assertSame((int) $first->id, (int) $second->id);
        $this->assertSame(1, ResellerPayment::query()->count());
    }

    public function test_print_totals_match_persisted_invoice_totals(): void
    {
        $this->seedEarning(1701, '2026-10-15', '250.00');
        $this->seedDebt(2701, '2026-10-01', '30.00');

        $batch = $this->createDailyBatch('2026-10-15');
        app(ResellerSettlementGenerationService::class)->generate($batch);
        $invoice = ResellerSettlementInvoice::query()
            ->where('batch_id', $batch->id)
            ->with(['earningLines', 'debtAllocations'])
            ->firstOrFail();

        $html = view('pages.settlements.resellers.invoice-print', [
            'batch' => $batch->fresh(),
            'invoice' => $invoice,
        ])->render();

        $this->assertStringContainsString(
            number_format((float) $invoice->gross_earnings_total, 2),
            $html
        );
        $this->assertStringContainsString(
            number_format((float) $invoice->debt_deduction_total, 2),
            $html
        );
        $this->assertStringContainsString(
            number_format((float) $invoice->net_payable, 2),
            $html
        );
        $this->assertStringNotContainsString('RSI-MOCK', $html);
    }

    public function test_pdf_view_totals_match_persisted_invoice_totals(): void
    {
        $this->seedEarning(1702, '2026-10-15', '180.00');
        $this->seedDebt(2702, '2026-10-01', '25.00');

        $batch = $this->createDailyBatch('2026-10-15');
        app(ResellerSettlementGenerationService::class)->generate($batch);
        $invoice = ResellerSettlementInvoice::query()
            ->where('batch_id', $batch->id)
            ->with(['earningLines', 'debtAllocations'])
            ->firstOrFail();

        $html = view('pages.settlements.resellers.invoice-pdf', [
            'batch' => $batch->fresh(),
            'invoice' => $invoice,
        ])->render();

        $this->assertStringContainsString(
            number_format((float) $invoice->gross_earnings_total, 2),
            $html
        );
        $this->assertStringContainsString(
            number_format((float) $invoice->debt_deduction_total, 2),
            $html
        );
        $this->assertStringContainsString(
            number_format((float) $invoice->net_payable, 2),
            $html
        );
        $this->assertStringContainsString('persisted invoice values only', $html);
    }

    public function test_generation_leaves_positive_net_unpaid_without_payment_row(): void
    {
        $this->seedEarning(1801, '2026-10-15', '175.00');

        $batch = $this->createDailyBatch('2026-10-15');
        app(ResellerSettlementGenerationService::class)->generate($batch);

        $invoice = ResellerSettlementInvoice::query()->where('batch_id', $batch->id)->firstOrFail();
        $this->assertSame(ResellerSettlementInvoice::PAYMENT_STATUS_UNPAID, $invoice->payment_status);
        $this->assertSame('0.00', number_format((float) $invoice->amount_paid, 2, '.', ''));
        $this->assertSame('175.00', number_format((float) $invoice->outstanding_balance, 2, '.', ''));
        $this->assertNull($invoice->effective_payment_id);
        $this->assertSame(0, ResellerPayment::query()->where('invoice_id', $invoice->id)->count());
    }

    public function test_lkr_and_myr_obligations_are_not_combined_in_market_batch(): void
    {
        $myr = Currency::query()->create(['code' => 'MYR']);

        $this->seedEarning(1901, '2026-10-15', '100.00');

        Order::query()->create([
            'id' => 1902,
            'uuid' => UuidService::generate(),
            'order_number' => 'ORD-1902',
            'reseller_id' => $this->reseller->id,
            'market_id' => $this->market->id,
            'currency_id' => $myr->id,
            'status' => 'DELIVERED',
        ]);

        ResellerEarningObligation::query()->create([
            'uuid' => UuidService::generate(),
            'obligation_number' => 'REO-1902',
            'reseller_id' => $this->reseller->id,
            'reseller_company_id' => $this->reseller->company_id,
            'order_id' => 1902,
            'market_id' => $this->market->id,
            'currency_id' => $myr->id,
            'currency_code_snapshot' => 'MYR',
            'business_date' => '2026-10-15',
            'cod_amount_snapshot' => '150.00',
            'service_charge_snapshot' => '10.00',
            'courier_charge_snapshot' => '20.00',
            'company_commission_snapshot' => '20.00',
            'gross_reseller_profit' => '80.00',
            'source_type' => ResellerEarningObligation::SOURCE_COURIER_RECEIPT_CONFIRMATION,
            'source_idempotency_key' => 'earning:order:1902',
            'recorded_by' => $this->actor->id,
        ]);

        $batch = $this->createDailyBatch('2026-10-15');
        $result = app(ResellerSettlementGenerationService::class)->generate($batch);

        $this->assertSame(1, $result['invoice_count']);
        $this->assertSame(1, $result['skipped_currency_mismatch_count']);
        $this->assertSame(['LKR' => '100.00'], $result['payable_totals_by_currency']);

        $invoice = ResellerSettlementInvoice::query()->where('batch_id', $batch->id)->firstOrFail();
        $this->assertSame('LKR', $invoice->currency_code_snapshot);
        $this->assertSame(1, $invoice->earningLines()->count());
        $this->assertSame(
            0,
            ResellerSettlementInvoiceLine::query()
                ->where('currency_code_snapshot', 'MYR')
                ->count()
        );
    }

    public function test_return_fine_debt_is_allocated_once_and_excess_carries_forward(): void
    {
        $this->seedEarning(2001, '2026-10-15', '60.00');
        $debt = $this->seedDebt(3001, '2026-10-02', '90.00');

        $batch = $this->createDailyBatch('2026-10-15');
        app(ResellerSettlementGenerationService::class)->generate($batch);
        app(ResellerSettlementGenerationService::class)->generate($batch->fresh());

        $invoice = ResellerSettlementInvoice::query()->where('batch_id', $batch->id)->firstOrFail();
        $this->assertSame('60.00', number_format((float) $invoice->debt_deduction_total, 2, '.', ''));
        $this->assertSame(1, $invoice->debtAllocations()->count());
        $this->assertSame('30.00', number_format((float) $debt->fresh()->outstanding_amount, 2, '.', ''));
    }

    public function test_payment_rejected_on_open_batch_and_effective_payment_fk_set_when_paid(): void
    {
        $this->seedEarning(2101, '2026-10-15', '40.00');
        $batch = $this->createDailyBatch('2026-10-15');
        app(ResellerSettlementGenerationService::class)->generate($batch);
        $invoice = ResellerSettlementInvoice::query()->where('batch_id', $batch->id)->firstOrFail();

        try {
            app(ResellerSettlementPaymentService::class)->record(
                $invoice,
                $this->actor,
                '40.00',
                (int) $this->currency->id,
                'open-batch-pay',
                true,
            );
            $this->fail('Expected payment rejection on OPEN batch');
        } catch (ResellerSettlementException $exception) {
            $this->assertSame('RESELLER_SETTLEMENT_BATCH_NOT_LOCKED', $exception->errorCode);
        }

        app(ResellerSettlementLockService::class)->lock($batch->fresh(), $this->actor);
        $payment = app(ResellerSettlementPaymentService::class)->record(
            $invoice->fresh(),
            $this->actor,
            '40.00',
            (int) $this->currency->id,
            'locked-batch-pay',
            true,
            'REF-40',
        );

        $invoice->refresh();
        $this->assertSame(ResellerSettlementInvoice::PAYMENT_STATUS_PAID, $invoice->payment_status);
        $this->assertSame((int) $payment->id, (int) $invoice->effective_payment_id);
        $this->assertSame((int) $invoice->id, (int) $payment->invoice_id);
    }

    private function createDailyBatch(string $settlementDate): ResellerSettlementBatch
    {
        return app(ResellerSettlementBatchService::class)->createOrGetDailyBatch(
            $this->market,
            $this->actor,
            CarbonImmutable::parse($settlementDate.' 12:00:00', 'Asia/Colombo'),
        );
    }

    private function seedEarning(int $orderId, string $businessDate, string $gross): ResellerEarningObligation
    {
        Order::query()->create([
            'id' => $orderId,
            'uuid' => UuidService::generate(),
            'order_number' => 'ORD-'.$orderId,
            'reseller_id' => $this->reseller->id,
            'market_id' => $this->market->id,
            'currency_id' => $this->currency->id,
            'status' => 'DELIVERED',
        ]);

        return ResellerEarningObligation::query()->create([
            'uuid' => UuidService::generate(),
            'obligation_number' => 'REO-'.$orderId,
            'reseller_id' => $this->reseller->id,
            'reseller_company_id' => $this->reseller->company_id,
            'order_id' => $orderId,
            'market_id' => $this->market->id,
            'currency_id' => $this->currency->id,
            'currency_code_snapshot' => 'LKR',
            'business_date' => $businessDate,
            'cod_amount_snapshot' => abs((float) $gross) + 50,
            'service_charge_snapshot' => '10.00',
            'courier_charge_snapshot' => '20.00',
            'company_commission_snapshot' => '20.00',
            'gross_reseller_profit' => $gross,
            'source_type' => ResellerEarningObligation::SOURCE_COURIER_RECEIPT_CONFIRMATION,
            'source_idempotency_key' => 'earning:order:'.$orderId,
            'recorded_by' => $this->actor->id,
        ]);
    }

    private function seedDebt(int $orderId, string $effectiveDate, string $amount): ResellerDebtObligation
    {
        if (! Order::query()->whereKey($orderId)->exists()) {
            Order::query()->create([
                'id' => $orderId,
                'uuid' => UuidService::generate(),
                'order_number' => 'RET-'.$orderId,
                'reseller_id' => $this->reseller->id,
                'market_id' => $this->market->id,
                'currency_id' => $this->currency->id,
                'status' => 'RETURNED',
            ]);
        }

        return ResellerDebtObligation::query()->create([
            'uuid' => UuidService::generate(),
            'obligation_number' => 'RDO-'.$orderId,
            'reseller_id' => $this->reseller->id,
            'reseller_company_id' => $this->reseller->company_id,
            'order_id' => $orderId,
            'market_id' => $this->market->id,
            'currency_id' => $this->currency->id,
            'currency_code_snapshot' => 'LKR',
            'obligation_type' => ResellerDebtObligationType::RETURN_FINE,
            'return_reason' => ResellerReturnReason::DUPLICATE,
            'original_amount' => $amount,
            'outstanding_amount' => $amount,
            'effective_date' => $effectiveDate,
            'source_type' => ResellerDebtObligation::SOURCE_SUPPLIER_RETURN_SCAN,
            'source_idempotency_key' => 'return_fine:order:'.$orderId,
            'recorded_by' => $this->actor->id,
        ]);
    }
}

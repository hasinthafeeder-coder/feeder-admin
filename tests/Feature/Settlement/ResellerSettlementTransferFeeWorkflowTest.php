<?php

namespace Tests\Feature\Settlement;

use Carbon\CarbonImmutable;
use Feeder\Core\Enums\ResellerDebtObligationType;
use Feeder\Core\Enums\ResellerReturnReason;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Enums\UserType;
use Feeder\Core\Models\Company;
use Feeder\Core\Models\Currency;
use Feeder\Core\Models\Market;
use Feeder\Core\Models\Order;
use Feeder\Core\Models\ResellerDebtObligation;
use Feeder\Core\Models\ResellerEarningObligation;
use Feeder\Core\Models\ResellerPayment;
use Feeder\Core\Models\ResellerSettlementBatch;
use Feeder\Core\Models\ResellerSettlementInvoice;
use Feeder\Core\Models\User;
use Feeder\Core\Services\Settlement\ResellerSettlementBatchService;
use Feeder\Core\Services\Settlement\ResellerSettlementGenerationService;
use Feeder\Core\Services\Settlement\ResellerSettlementLockService;
use Feeder\Core\Services\Settlement\ResellerSettlementPaymentService;
use Feeder\Core\Services\Settlement\ResellerSettlementTransferFeeSettingsService;
use Feeder\Core\Services\UuidService;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Support\UsesIsolatedSqliteResellerSettlementDatabase;
use Tests\TestCase;

/**
 * Reseller settlement transfer-fee behaviour on the isolated settlement database.
 */
class ResellerSettlementTransferFeeWorkflowTest extends TestCase
{
    use UsesIsolatedSqliteResellerSettlementDatabase;

    private User $actor;

    private User $reseller;

    private Market $market;

    private Currency $currency;

    private ResellerSettlementTransferFeeSettingsService $transferFees;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpIsolatedSqliteResellerSettlementDatabase();
        config([
            'cache.default' => 'array',
            'feeder.markets.timezones.lk' => 'Asia/Colombo',
            'feeder.markets.timezones.my' => 'Asia/Kuala_Lumpur',
        ]);

        $this->currency = Currency::query()->create([
            'code' => 'LKR',
        ]);

        $this->market = Market::query()->create([
            'uuid' => (string) Str::uuid(),
            'code' => 'lk',
            'name' => 'Sri Lanka',
            'currency_id' => $this->currency->id,
            'is_active' => true,
        ]);

        $company = Company::query()->create([
            'uuid' => UuidService::generate(),
            'name' => 'Transfer Fee Reseller Co',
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

        $this->transferFees = app(ResellerSettlementTransferFeeSettingsService::class);
        $this->transferFees->seedApprovedDefaults();
    }

    public function test_default_lkr_transfer_fee_of_30_is_applied_once_per_reseller_batch(): void
    {
        $this->seedEarning(4001, '2026-10-15', '200.00');
        $this->seedEarning(4002, '2026-10-15', '100.00');

        $batch = $this->createDailyBatch('2026-10-15');
        $result = app(ResellerSettlementGenerationService::class)->generate($batch);

        $this->assertSame(1, $result['invoice_count']);
        $this->assertSame(2, $result['earning_line_count']);
        $this->assertSame('300.00', $result['gross_earnings_total']);
        $this->assertSame('270.00', $result['net_payable_total']);

        $invoice = ResellerSettlementInvoice::query()->where('batch_id', $batch->id)->firstOrFail();
        $this->assertSame('30.00', number_format((float) $invoice->transfer_fee_amount, 2, '.', ''));
        $this->assertSame('LKR', $invoice->transfer_fee_currency_code_snapshot);
        $this->assertSame(ResellerSettlementInvoice::TRANSFER_FEE_STATUS_APPLIED, $invoice->transfer_fee_status);
        $this->assertSame('270.00', number_format((float) $invoice->net_payable, 2, '.', ''));
        $this->assertSame(ResellerSettlementInvoice::PAYMENT_STATUS_UNPAID, $invoice->payment_status);
        $this->assertSame(0, ResellerPayment::query()->where('invoice_id', $invoice->id)->count());
        $this->assertNull($invoice->effective_payment_id);
    }

    public function test_configured_fee_change_applies_to_new_invoices_only(): void
    {
        $this->seedEarning(4101, '2026-10-15', '100.00');
        $batch = $this->createDailyBatch('2026-10-15');
        app(ResellerSettlementGenerationService::class)->generate($batch);
        app(ResellerSettlementLockService::class)->lock($batch->fresh(), $this->actor);

        $lockedInvoice = ResellerSettlementInvoice::query()->where('batch_id', $batch->id)->firstOrFail();
        $this->assertSame('30.00', number_format((float) $lockedInvoice->transfer_fee_amount, 2, '.', ''));
        $this->assertSame('70.00', number_format((float) $lockedInvoice->net_payable, 2, '.', ''));

        $this->transferFees->setFee($this->market, '50.00');
        $lockedInvoice->refresh();
        $this->assertSame('30.00', number_format((float) $lockedInvoice->transfer_fee_amount, 2, '.', ''));
        $this->assertSame('70.00', number_format((float) $lockedInvoice->net_payable, 2, '.', ''));

        $this->seedEarning(4102, '2026-10-16', '100.00');
        $nextBatch = $this->createDailyBatch('2026-10-16');
        app(ResellerSettlementGenerationService::class)->generate($nextBatch);

        $newInvoice = ResellerSettlementInvoice::query()->where('batch_id', $nextBatch->id)->firstOrFail();
        $this->assertSame('50.00', number_format((float) $newInvoice->transfer_fee_amount, 2, '.', ''));
        $lockedInvoice->refresh();
        $this->assertSame('30.00', number_format((float) $lockedInvoice->transfer_fee_amount, 2, '.', ''));
        $this->assertSame('70.00', number_format((float) $lockedInvoice->net_payable, 2, '.', ''));
        $this->assertSame('50.00', number_format((float) $lockedInvoice->offset_applied_total, 2, '.', ''));
        $this->assertSame('20.00', number_format((float) $lockedInvoice->outstanding_balance, 2, '.', ''));
        $this->assertSame('0.00', number_format((float) $lockedInvoice->amount_paid, 2, '.', ''));
        $this->assertSame('50.00', number_format((float) $newInvoice->previous_invoice_offset_total, 2, '.', ''));
        $this->assertSame('0.00', number_format((float) $newInvoice->net_payable, 2, '.', ''));
        $this->assertSame(0, ResellerPayment::query()->count());
    }

    public function test_myr_fee_missing_does_not_silently_charge_lkr_or_convert(): void
    {
        $myr = Currency::query()->create(['code' => 'MYR']);
        $myMarket = Market::query()->create([
            'uuid' => (string) Str::uuid(),
            'code' => 'my',
            'name' => 'Malaysia',
            'currency_id' => $myr->id,
            'is_active' => true,
        ]);

        $this->assertFalse($this->transferFees->hasFee($myMarket));

        Order::query()->create([
            'id' => 4201,
            'uuid' => UuidService::generate(),
            'order_number' => 'ORD-4201',
            'reseller_id' => $this->reseller->id,
            'market_id' => $myMarket->id,
            'currency_id' => $myr->id,
            'status' => 'DELIVERED',
        ]);

        ResellerEarningObligation::query()->create([
            'uuid' => UuidService::generate(),
            'obligation_number' => 'REO-4201',
            'reseller_id' => $this->reseller->id,
            'reseller_company_id' => $this->reseller->company_id,
            'order_id' => 4201,
            'market_id' => $myMarket->id,
            'currency_id' => $myr->id,
            'currency_code_snapshot' => 'MYR',
            'business_date' => '2026-10-15',
            'cod_amount_snapshot' => '150.00',
            'service_charge_snapshot' => '10.00',
            'courier_charge_snapshot' => '20.00',
            'company_commission_snapshot' => '20.00',
            'gross_reseller_profit' => '100.00',
            'source_type' => ResellerEarningObligation::SOURCE_COURIER_RECEIPT_CONFIRMATION,
            'source_idempotency_key' => 'earning:order:4201',
            'recorded_by' => $this->actor->id,
        ]);

        $batch = app(ResellerSettlementBatchService::class)->createOrGetDailyBatch(
            $myMarket,
            $this->actor,
            CarbonImmutable::parse('2026-10-15 12:00:00', 'Asia/Kuala_Lumpur'),
        );
        app(ResellerSettlementGenerationService::class)->generate($batch);

        $invoice = ResellerSettlementInvoice::query()->where('batch_id', $batch->id)->firstOrFail();
        $this->assertSame('MYR', $invoice->currency_code_snapshot);
        $this->assertSame(
            ResellerSettlementInvoice::TRANSFER_FEE_STATUS_NOT_CONFIGURED,
            $invoice->transfer_fee_status
        );
        $this->assertSame('0.00', number_format((float) $invoice->transfer_fee_amount, 2, '.', ''));
        $this->assertNull($invoice->transfer_fee_currency_code_snapshot);
        $this->assertSame('100.00', number_format((float) $invoice->net_payable, 2, '.', ''));
        $this->assertNotSame('30.00', number_format((float) $invoice->transfer_fee_amount, 2, '.', ''));
    }

    public function test_rebuild_does_not_double_deduct_transfer_fee(): void
    {
        $this->seedEarning(4301, '2026-10-15', '200.00');
        $batch = $this->createDailyBatch('2026-10-15');
        $generation = app(ResellerSettlementGenerationService::class);

        $generation->generate($batch);
        $generation->generate($batch->fresh());

        $this->assertSame(1, ResellerSettlementInvoice::query()->where('batch_id', $batch->id)->count());
        $invoice = ResellerSettlementInvoice::query()->where('batch_id', $batch->id)->firstOrFail();
        $this->assertSame('30.00', number_format((float) $invoice->transfer_fee_amount, 2, '.', ''));
        $this->assertSame('170.00', number_format((float) $invoice->net_payable, 2, '.', ''));
    }

    public function test_zero_net_after_fee_stays_unpaid_without_payment_record(): void
    {
        $this->seedEarning(4401, '2026-10-15', '20.00');
        $this->seedDebt(4402, '2026-10-01', '5.00');

        $batch = $this->createDailyBatch('2026-10-15');
        app(ResellerSettlementGenerationService::class)->generate($batch);

        $invoice = ResellerSettlementInvoice::query()->where('batch_id', $batch->id)->firstOrFail();
        // gross 20 - debt 5 - fee 30 => net 0
        $this->assertSame('5.00', number_format((float) $invoice->debt_deduction_total, 2, '.', ''));
        $this->assertSame('30.00', number_format((float) $invoice->transfer_fee_amount, 2, '.', ''));
        $this->assertSame('0.00', number_format((float) $invoice->net_payable, 2, '.', ''));
        $this->assertSame('0.00', number_format((float) $invoice->outstanding_balance, 2, '.', ''));
        $this->assertSame('0.00', number_format((float) $invoice->amount_paid, 2, '.', ''));
        $this->assertSame(ResellerSettlementInvoice::PAYMENT_STATUS_UNPAID, $invoice->payment_status);
        $this->assertNull($invoice->effective_payment_id);
        $this->assertSame(0, ResellerPayment::query()->where('invoice_id', $invoice->id)->count());
    }

    public function test_payment_recording_uses_fee_adjusted_net_and_does_not_deduct_fee_again(): void
    {
        $this->seedEarning(4501, '2026-10-15', '130.00');
        $batch = $this->createDailyBatch('2026-10-15');
        app(ResellerSettlementGenerationService::class)->generate($batch);
        app(ResellerSettlementLockService::class)->lock($batch->fresh(), $this->actor);

        $invoice = ResellerSettlementInvoice::query()->where('batch_id', $batch->id)->firstOrFail();
        $this->assertSame('100.00', number_format((float) $invoice->net_payable, 2, '.', ''));
        $this->assertSame('30.00', number_format((float) $invoice->transfer_fee_amount, 2, '.', ''));

        $payment = app(ResellerSettlementPaymentService::class)->record(
            $invoice,
            $this->actor,
            '100.00',
            (int) $this->currency->id,
            'fee-pay-100',
            true,
            'REF-FEE-100',
        );

        $invoice->refresh();
        $this->assertSame(ResellerSettlementInvoice::PAYMENT_STATUS_PAID, $invoice->payment_status);
        $this->assertSame('100.00', number_format((float) $invoice->amount_paid, 2, '.', ''));
        $this->assertSame('0.00', number_format((float) $invoice->outstanding_balance, 2, '.', ''));
        $this->assertSame('30.00', number_format((float) $invoice->transfer_fee_amount, 2, '.', ''));
        $this->assertSame((int) $payment->id, (int) $invoice->effective_payment_id);
        $this->assertSame(1, ResellerPayment::query()->where('invoice_id', $invoice->id)->count());
    }

    public function test_debt_allocation_and_carry_forward_remain_correct_with_transfer_fee(): void
    {
        $this->seedEarning(4601, '2026-10-15', '80.00');
        $debt = $this->seedDebt(4602, '2026-10-01', '100.00');

        $batch = $this->createDailyBatch('2026-10-15');
        app(ResellerSettlementGenerationService::class)->generate($batch);

        $invoice = ResellerSettlementInvoice::query()->where('batch_id', $batch->id)->firstOrFail();
        // Debt still allocates against gross (80), leaving 20 outstanding on the debt.
        $this->assertSame('80.00', number_format((float) $invoice->debt_deduction_total, 2, '.', ''));
        $this->assertSame('30.00', number_format((float) $invoice->transfer_fee_amount, 2, '.', ''));
        $this->assertSame('0.00', number_format((float) $invoice->net_payable, 2, '.', ''));
        $this->assertSame('20.00', number_format((float) $debt->fresh()->outstanding_amount, 2, '.', ''));
        $this->assertSame(ResellerSettlementInvoice::PAYMENT_STATUS_UNPAID, $invoice->payment_status);
    }

    public function test_lkr_and_myr_remain_currency_separated_with_fee_snapshots(): void
    {
        $myr = Currency::query()->create(['code' => 'MYR']);

        $this->seedEarning(4701, '2026-10-15', '100.00');

        Order::query()->create([
            'id' => 4702,
            'uuid' => UuidService::generate(),
            'order_number' => 'ORD-4702',
            'reseller_id' => $this->reseller->id,
            'market_id' => $this->market->id,
            'currency_id' => $myr->id,
            'status' => 'DELIVERED',
        ]);

        ResellerEarningObligation::query()->create([
            'uuid' => UuidService::generate(),
            'obligation_number' => 'REO-4702',
            'reseller_id' => $this->reseller->id,
            'reseller_company_id' => $this->reseller->company_id,
            'order_id' => 4702,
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
            'source_idempotency_key' => 'earning:order:4702',
            'recorded_by' => $this->actor->id,
        ]);

        $batch = $this->createDailyBatch('2026-10-15');
        $result = app(ResellerSettlementGenerationService::class)->generate($batch);

        $this->assertSame(1, $result['invoice_count']);
        $this->assertSame(1, $result['skipped_currency_mismatch_count']);
        $this->assertSame(['LKR' => '70.00'], $result['payable_totals_by_currency']);

        $invoice = ResellerSettlementInvoice::query()->where('batch_id', $batch->id)->firstOrFail();
        $this->assertSame('LKR', $invoice->currency_code_snapshot);
        $this->assertSame('LKR', $invoice->transfer_fee_currency_code_snapshot);
        $this->assertSame('30.00', number_format((float) $invoice->transfer_fee_amount, 2, '.', ''));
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

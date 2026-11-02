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
use Feeder\Core\Models\ResellerSettlementDebtAllocation;
use Feeder\Core\Models\ResellerSettlementInvoice;
use Feeder\Core\Models\ResellerSettlementInvoiceLine;
use Feeder\Core\Models\User;
use Feeder\Core\Services\SettingsService;
use Feeder\Core\Services\Settlement\ResellerSettlementBatchService;
use Feeder\Core\Services\Settlement\ResellerSettlementGenerationService;
use Feeder\Core\Services\Settlement\ResellerSettlementLockService;
use Feeder\Core\Services\Settlement\ResellerSettlementPaymentService;
use Feeder\Core\Services\Settlement\ResellerSettlementTransferFeeSettingsService;
use Feeder\Core\Services\UuidService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Support\UsesIsolatedSqliteResellerSettlementDatabase;
use Tests\TestCase;

/**
 * Transaction, idempotency, and rollback coverage for reseller settlement.
 *
 * Uses the isolated in-memory settlement schema (production unique keys included).
 * Does not open a second MySQL database.
 */
class ResellerSettlementTransactionIntegrityTest extends TestCase
{
    use UsesIsolatedSqliteResellerSettlementDatabase;

    private User $actor;

    private User $reseller;

    private Market $market;

    private Currency $currency;

    private bool $failInvoiceLineCreate = false;

    private int $invoiceLineCreates = 0;

    private int $allowedInvoiceLines = PHP_INT_MAX;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpIsolatedSqliteResellerSettlementDatabase();
        config([
            'cache.default' => 'array',
            'feeder.markets.timezones.lk' => 'Asia/Colombo',
            'feeder.markets.timezones.my' => 'Asia/Kuala_Lumpur',
        ]);

        $this->currency = Currency::query()->create(['code' => 'LKR']);
        $this->market = Market::query()->create([
            'uuid' => (string) Str::uuid(),
            'code' => 'lk',
            'name' => 'Sri Lanka',
            'currency_id' => $this->currency->id,
            'is_active' => true,
        ]);

        $company = Company::query()->create([
            'uuid' => UuidService::generate(),
            'name' => 'Integrity Reseller Co',
        ]);

        $this->actor = User::query()->create([
            'uuid' => UuidService::generate(),
            'name' => 'Settlement Actor',
            'email' => 'actor-'.Str::lower(Str::random(6)).'@example.test',
            'password' => Hash::make('password'),
            'user_type' => UserType::SUPER_ADMIN->value,
            'status' => UserStatus::ACTIVE->value,
        ]);

        $this->reseller = $this->makeReseller($company, 'Reseller One');

        app(ResellerSettlementTransferFeeSettingsService::class)->seedApprovedDefaults();

        ResellerSettlementInvoiceLine::creating(function (): void {
            if ($this->failInvoiceLineCreate || $this->invoiceLineCreates >= $this->allowedInvoiceLines) {
                throw new RuntimeException('forced settlement line failure');
            }

            $this->invoiceLineCreates++;
        });
    }

    public function test_repeated_daily_batch_creation_returns_the_same_row(): void
    {
        $at = $this->at('2026-10-15');
        $batches = app(ResellerSettlementBatchService::class);
        $first = $batches->createOrGetDailyBatch($this->market, $this->actor, $at);
        $second = $batches->createOrGetDailyBatch($this->market, $this->actor, $at);

        $this->assertSame((int) $first->id, (int) $second->id);
        $this->assertSame(1, ResellerSettlementBatch::query()->count());
    }

    public function test_daily_batch_unique_collision_returns_the_winning_row(): void
    {
        $this->collideNextBatchInsert();

        $batch = app(ResellerSettlementBatchService::class)->createOrGetDailyBatch(
            $this->market,
            $this->actor,
            $this->at('2026-10-15'),
        );

        $this->assertSame(1, ResellerSettlementBatch::query()->count());
        $this->assertTrue(str_starts_with((string) $batch->batch_number, 'RSB-RACE-'));
        $this->assertSame(
            (int) $batch->id,
            (int) app(ResellerSettlementBatchService::class)->createOrGetDailyBatch(
                $this->market,
                $this->actor,
                $this->at('2026-10-15'),
            )->id
        );
    }

    public function test_catch_up_unique_collision_retries_the_next_sequence(): void
    {
        $this->collideNextBatchInsert();

        $batch = app(ResellerSettlementBatchService::class)->createCatchUpBatch(
            $this->market,
            $this->actor,
            $this->at('2026-10-15'),
        );

        $sequences = ResellerSettlementBatch::query()->orderBy('sequence')->pluck('sequence')->all();
        $this->assertCount(2, $sequences);
        $this->assertSame([1, 2], array_map('intval', $sequences));
        $this->assertSame(2, (int) $batch->sequence);
        $this->assertSame(
            2,
            ResellerSettlementBatch::query()->where('batch_number', 'like', 'RSB-%')->count()
        );
    }

    public function test_generation_failure_after_debt_allocation_rolls_back_every_write(): void
    {
        $second = $this->makeReseller(
            Company::query()->create([
                'uuid' => UuidService::generate(),
                'name' => 'Second Reseller Co',
            ]),
            'Reseller Two',
        );

        $this->seedEarning($this->reseller, 5101, '2026-10-15', '100.00');
        $this->seedEarning($second, 5102, '2026-10-15', '80.00');
        $debt = $this->seedDebt($this->reseller, 6101, '2026-10-01', '40.00', 'LKR', (int) $this->currency->id);

        $batch = $this->createDailyBatch('2026-10-15');
        $this->allowedInvoiceLines = 1;

        try {
            app(ResellerSettlementGenerationService::class)->generate($batch);
            $this->fail('Expected generation to fail after the first invoice line.');
        } catch (RuntimeException $exception) {
            $this->assertSame('forced settlement line failure', $exception->getMessage());
        }

        $this->assertSame(0, ResellerSettlementInvoice::query()->count());
        $this->assertSame(0, ResellerSettlementInvoiceLine::query()->count());
        $this->assertSame(0, ResellerSettlementDebtAllocation::query()->count());
        $this->assertSame('40.00', number_format((float) $debt->fresh()->outstanding_amount, 2, '.', ''));
        $this->assertSame(2, ResellerEarningObligation::query()->count());
    }

    public function test_failed_rebuild_restores_invoices_allocations_and_debt(): void
    {
        $this->seedEarning($this->reseller, 5201, '2026-10-15', '90.00');
        $debt = $this->seedDebt($this->reseller, 6201, '2026-10-01', '25.00', 'LKR', (int) $this->currency->id);
        $batch = $this->createDailyBatch('2026-10-15');
        $generation = app(ResellerSettlementGenerationService::class);
        $generation->generate($batch);

        $invoiceId = (int) ResellerSettlementInvoice::query()->value('id');
        $allocationId = (int) ResellerSettlementDebtAllocation::query()->value('id');
        $this->failInvoiceLineCreate = true;

        try {
            $generation->generate($batch->fresh());
            $this->fail('Expected rebuild to fail before replacing invoice lines.');
        } catch (RuntimeException $exception) {
            $this->assertSame('forced settlement line failure', $exception->getMessage());
        }

        $this->assertSame(1, ResellerSettlementInvoice::query()->count());
        $this->assertSame($invoiceId, (int) ResellerSettlementInvoice::query()->value('id'));
        $this->assertSame(1, ResellerSettlementInvoiceLine::query()->count());
        $this->assertSame(1, ResellerSettlementDebtAllocation::query()->count());
        $this->assertSame($allocationId, (int) ResellerSettlementDebtAllocation::query()->value('id'));
        $this->assertSame('0.00', number_format((float) $debt->fresh()->outstanding_amount, 2, '.', ''));

        $invoice = ResellerSettlementInvoice::query()->firstOrFail();
        $this->assertSame('35.00', number_format((float) $invoice->net_payable, 2, '.', ''));
        $this->assertSame('30.00', number_format((float) $invoice->transfer_fee_amount, 2, '.', ''));
    }

    public function test_debt_restore_above_original_rolls_back_instead_of_capping(): void
    {
        $this->seedEarning($this->reseller, 5301, '2026-10-15', '40.00');
        $debt = $this->seedDebt($this->reseller, 6301, '2026-10-01', '40.00', 'LKR', (int) $this->currency->id);
        $batch = $this->createDailyBatch('2026-10-15');
        app(ResellerSettlementGenerationService::class)->generate($batch);

        $debt->forceFill([
            'original_amount' => '10.00',
            'outstanding_amount' => '0.00',
        ])->save();

        try {
            app(ResellerSettlementGenerationService::class)->generate($batch->fresh());
            $this->fail('Expected inconsistent debt restore to abort the rebuild.');
        } catch (ResellerSettlementException $exception) {
            $this->assertSame('RESELLER_SETTLEMENT_DEBT_RESTORE_EXCEEDS_ORIGINAL', $exception->errorCode);
        }

        $this->assertSame(1, ResellerSettlementInvoice::query()->count());
        $this->assertSame(1, ResellerSettlementDebtAllocation::query()->count());
        $this->assertSame('0.00', number_format((float) $debt->fresh()->outstanding_amount, 2, '.', ''));
        $this->assertSame('10.00', number_format((float) $debt->fresh()->original_amount, 2, '.', ''));
    }

    public function test_payment_balance_conflict_rolls_back_the_payment_row(): void
    {
        $this->seedEarning($this->reseller, 5401, '2026-10-15', '80.00');
        $batch = $this->createDailyBatch('2026-10-15');
        app(ResellerSettlementGenerationService::class)->generate($batch);
        app(ResellerSettlementLockService::class)->lock($batch->fresh(), $this->actor);
        $invoice = ResellerSettlementInvoice::query()->firstOrFail();

        ResellerPayment::created(function () use ($invoice): void {
            ResellerSettlementInvoice::query()->whereKey($invoice->id)->update([
                'outstanding_balance' => '0.01',
            ]);
        });

        try {
            app(ResellerSettlementPaymentService::class)->record(
                $invoice,
                $this->actor,
                '50.00',
                (int) $this->currency->id,
                'integrity-conflict-pay',
                true,
                'REF-CONFLICT',
            );
            $this->fail('Expected the invoice balance update to lose and roll back.');
        } catch (ResellerSettlementException $exception) {
            $this->assertSame('RESELLER_SETTLEMENT_PAYMENT_UPDATE_FAILED', $exception->errorCode);
        }

        $invoice->refresh();
        $this->assertSame(0, ResellerPayment::query()->count());
        $this->assertSame('0.00', number_format((float) $invoice->amount_paid, 2, '.', ''));
        $this->assertSame('50.00', number_format((float) $invoice->outstanding_balance, 2, '.', ''));
        $this->assertSame(ResellerSettlementInvoice::PAYMENT_STATUS_UNPAID, $invoice->payment_status);
        $this->assertNull($invoice->effective_payment_id);
        $this->assertSame('30.00', number_format((float) $invoice->transfer_fee_amount, 2, '.', ''));
    }

    public function test_repeated_payment_does_not_duplicate_and_conflict_keeps_the_original(): void
    {
        $this->seedEarning($this->reseller, 5501, '2026-10-15', '130.00');
        $batch = $this->createDailyBatch('2026-10-15');
        app(ResellerSettlementGenerationService::class)->generate($batch);
        app(ResellerSettlementLockService::class)->lock($batch->fresh(), $this->actor);
        $invoice = ResellerSettlementInvoice::query()->firstOrFail();

        $this->assertSame('100.00', number_format((float) $invoice->net_payable, 2, '.', ''));
        $payments = app(ResellerSettlementPaymentService::class);

        try {
            $payments->record($invoice, $this->actor, '130.00', (int) $this->currency->id, 'pay-gross', true);
            $this->fail('Expected the pre-fee gross amount to be rejected.');
        } catch (ResellerSettlementException $exception) {
            $this->assertSame('RESELLER_SETTLEMENT_PAYMENT_OVERPAYMENT', $exception->errorCode);
        }

        $invoice->refresh();
        $this->assertSame('0.00', number_format((float) $invoice->amount_paid, 2, '.', ''));
        $this->assertSame(0, ResellerPayment::query()->count());

        $first = $payments->record(
            $invoice,
            $this->actor,
            '100.00',
            (int) $this->currency->id,
            'pay-net',
            true,
            'REF-NET',
        );
        $second = $payments->record(
            $invoice->fresh(),
            $this->actor,
            '100.00',
            (int) $this->currency->id,
            'pay-net',
            true,
            'REF-NET',
        );

        try {
            $payments->record(
                $invoice->fresh(),
                $this->actor,
                '40.00',
                (int) $this->currency->id,
                'pay-net',
                true,
                'REF-NET',
            );
            $this->fail('Expected idempotency conflict.');
        } catch (ResellerSettlementException $exception) {
            $this->assertSame('RESELLER_SETTLEMENT_PAYMENT_IDEMPOTENCY_CONFLICT', $exception->errorCode);
        }

        $invoice->refresh();
        $this->assertSame((int) $first->id, (int) $second->id);
        $this->assertSame(1, ResellerPayment::query()->count());
        $this->assertSame('100.00', number_format((float) $first->amount, 2, '.', ''));
        $this->assertSame('100.00', number_format((float) $invoice->amount_paid, 2, '.', ''));
        $this->assertSame('0.00', number_format((float) $invoice->outstanding_balance, 2, '.', ''));
        $this->assertSame('30.00', number_format((float) $invoice->transfer_fee_amount, 2, '.', ''));
        $this->assertSame(ResellerSettlementInvoice::PAYMENT_STATUS_PAID, $invoice->payment_status);
    }

    public function test_fully_offset_invoice_stays_unpaid_and_rejects_a_payment_row(): void
    {
        $this->seedEarning($this->reseller, 5601, '2026-10-15', '50.00');
        $debt = $this->seedDebt($this->reseller, 6601, '2026-10-01', '50.00', 'LKR', (int) $this->currency->id);
        $batch = $this->createDailyBatch('2026-10-15');
        app(ResellerSettlementGenerationService::class)->generate($batch);
        app(ResellerSettlementGenerationService::class)->generate($batch->fresh());

        $invoice = ResellerSettlementInvoice::query()->firstOrFail();
        $this->assertSame(1, ResellerSettlementInvoice::query()->count());
        $this->assertSame(1, ResellerSettlementDebtAllocation::query()->count());
        $this->assertSame('50.00', number_format((float) $invoice->debt_deduction_total, 2, '.', ''));
        $this->assertSame('30.00', number_format((float) $invoice->transfer_fee_amount, 2, '.', ''));
        $this->assertSame('0.00', number_format((float) $invoice->net_payable, 2, '.', ''));
        $this->assertSame('0.00', number_format((float) $invoice->amount_paid, 2, '.', ''));
        $this->assertSame('0.00', number_format((float) $invoice->outstanding_balance, 2, '.', ''));
        $this->assertSame(ResellerSettlementInvoice::PAYMENT_STATUS_UNPAID, $invoice->payment_status);
        $this->assertNull($invoice->effective_payment_id);
        $this->assertSame('0.00', number_format((float) $debt->fresh()->outstanding_amount, 2, '.', ''));

        app(ResellerSettlementLockService::class)->lock($batch->fresh(), $this->actor);

        try {
            app(ResellerSettlementPaymentService::class)->record(
                $invoice->fresh(),
                $this->actor,
                '1.00',
                (int) $this->currency->id,
                'offset-should-not-pay',
                true,
            );
            $this->fail('Expected a fully offset invoice to reject payment.');
        } catch (ResellerSettlementException $exception) {
            $this->assertSame('RESELLER_SETTLEMENT_INVOICE_ALREADY_PAID', $exception->errorCode);
        }

        $invoice->refresh();
        $this->assertSame(0, ResellerPayment::query()->count());
        $this->assertSame(ResellerSettlementInvoice::PAYMENT_STATUS_UNPAID, $invoice->payment_status);
        $this->assertNull($invoice->effective_payment_id);
        $this->assertSame('0.00', number_format((float) $invoice->amount_paid, 2, '.', ''));
    }

    public function test_lkr_and_myr_stay_isolated_when_myr_fee_and_global_fee_are_missing(): void
    {
        app(SettingsService::class)->set(
            ResellerSettlementTransferFeeSettingsService::KEY,
            '99.00',
        );

        $myr = Currency::query()->create(['code' => 'MYR']);
        $myMarket = Market::query()->create([
            'uuid' => (string) Str::uuid(),
            'code' => 'my',
            'name' => 'Malaysia',
            'currency_id' => $myr->id,
            'is_active' => true,
        ]);

        $this->seedEarning($this->reseller, 5701, '2026-10-15', '100.00');
        $this->seedDebt($this->reseller, 6701, '2026-10-01', '20.00', 'LKR', (int) $this->currency->id);
        $myrDebt = $this->seedDebt($this->reseller, 6702, '2026-10-01', '15.00', 'MYR', (int) $myr->id);
        $this->seedEarning($this->reseller, 5702, '2026-10-15', '80.00', $myMarket, $myr, 'MYR');

        $lkBatch = $this->createDailyBatch('2026-10-15');
        app(ResellerSettlementGenerationService::class)->generate($lkBatch);
        $lkInvoice = ResellerSettlementInvoice::query()->where('batch_id', $lkBatch->id)->firstOrFail();

        $this->assertSame('LKR', $lkInvoice->currency_code_snapshot);
        $this->assertSame('20.00', number_format((float) $lkInvoice->debt_deduction_total, 2, '.', ''));
        $this->assertSame('30.00', number_format((float) $lkInvoice->transfer_fee_amount, 2, '.', ''));
        $this->assertSame(ResellerSettlementInvoice::TRANSFER_FEE_STATUS_APPLIED, $lkInvoice->transfer_fee_status);
        $this->assertSame('50.00', number_format((float) $lkInvoice->net_payable, 2, '.', ''));
        $this->assertSame('15.00', number_format((float) $myrDebt->fresh()->outstanding_amount, 2, '.', ''));
        $this->assertSame(
            0,
            ResellerSettlementDebtAllocation::query()->where('debt_obligation_id', $myrDebt->id)->count()
        );

        $myBatch = app(ResellerSettlementBatchService::class)->createOrGetDailyBatch(
            $myMarket,
            $this->actor,
            CarbonImmutable::parse('2026-10-15 12:00:00', 'Asia/Kuala_Lumpur'),
        );
        app(ResellerSettlementGenerationService::class)->generate($myBatch);
        $myInvoice = ResellerSettlementInvoice::query()->where('batch_id', $myBatch->id)->firstOrFail();

        $this->assertSame('MYR', $myInvoice->currency_code_snapshot);
        $this->assertSame('0.00', number_format((float) $myInvoice->debt_deduction_total, 2, '.', ''));
        $this->assertSame('0.00', number_format((float) $myInvoice->transfer_fee_amount, 2, '.', ''));
        $this->assertSame(
            ResellerSettlementInvoice::TRANSFER_FEE_STATUS_NOT_CONFIGURED,
            $myInvoice->transfer_fee_status
        );
        $this->assertNull($myInvoice->transfer_fee_currency_code_snapshot);
        $this->assertSame('80.00', number_format((float) $myInvoice->net_payable, 2, '.', ''));
        $this->assertNotSame('30.00', number_format((float) $myInvoice->transfer_fee_amount, 2, '.', ''));
        $this->assertNotSame('99.00', number_format((float) $myInvoice->transfer_fee_amount, 2, '.', ''));
        $this->assertSame('15.00', number_format((float) $myrDebt->fresh()->outstanding_amount, 2, '.', ''));
    }

    public function test_repeated_catch_up_does_not_duplicate_allocated_earnings_or_debt(): void
    {
        $this->seedEarning($this->reseller, 5801, '2026-10-15', '70.00');
        $debt = $this->seedDebt($this->reseller, 6801, '2026-10-01', '10.00', 'LKR', (int) $this->currency->id);
        $daily = $this->createDailyBatch('2026-10-15');
        app(ResellerSettlementGenerationService::class)->generate($daily);

        $catchUp = app(ResellerSettlementBatchService::class)->createCatchUpBatch(
            $this->market,
            $this->actor,
            $this->at('2026-10-15'),
        );
        $result = app(ResellerSettlementGenerationService::class)->generate($catchUp);

        $this->assertSame(0, $result['invoice_count']);
        $this->assertSame(1, $result['skipped_already_allocated_count']);
        $this->assertSame(1, ResellerSettlementInvoice::query()->count());
        $this->assertSame(1, ResellerSettlementInvoiceLine::query()->count());
        $this->assertSame(1, ResellerSettlementDebtAllocation::query()->count());
        $this->assertSame('0.00', number_format((float) $debt->fresh()->outstanding_amount, 2, '.', ''));
    }

    public function test_print_view_does_not_record_a_payment_or_change_balances(): void
    {
        $this->seedEarning($this->reseller, 5901, '2026-10-15', '110.00');
        $batch = $this->createDailyBatch('2026-10-15');
        app(ResellerSettlementGenerationService::class)->generate($batch);
        $invoice = ResellerSettlementInvoice::query()->with(['earningLines', 'debtAllocations'])->firstOrFail();
        $netBefore = number_format((float) $invoice->net_payable, 2, '.', '');

        $html = view('pages.settlements.resellers.invoice-print', [
            'batch' => $batch->fresh(),
            'invoice' => $invoice,
        ])->render();

        $invoice->refresh();
        $this->assertStringContainsString($netBefore, $html);
        $this->assertSame($netBefore, number_format((float) $invoice->net_payable, 2, '.', ''));
        $this->assertSame(ResellerSettlementInvoice::PAYMENT_STATUS_UNPAID, $invoice->payment_status);
        $this->assertSame('0.00', number_format((float) $invoice->amount_paid, 2, '.', ''));
        $this->assertNull($invoice->effective_payment_id);
        $this->assertSame(0, ResellerPayment::query()->count());
    }

    private function collideNextBatchInsert(): void
    {
        $collided = false;

        ResellerSettlementBatch::creating(function (ResellerSettlementBatch $batch) use (&$collided): void {
            if ($collided) {
                return;
            }

            $collided = true;
            // Match the datetime string Eloquent persists for a date cast on SQLite.
            // MySQL DATE columns normalize both forms; SQLite unique compares text.
            $settlementDate = $batch->settlement_date instanceof \DateTimeInterface
                ? $batch->settlement_date->format('Y-m-d H:i:s')
                : (string) $batch->settlement_date;

            DB::table('reseller_settlement_batches')->insert([
                'uuid' => UuidService::generate(),
                'batch_number' => 'RSB-RACE-'.UuidService::generate(),
                'market_id' => $batch->market_id,
                'market_code_snapshot' => $batch->market_code_snapshot,
                'timezone_snapshot' => $batch->timezone_snapshot,
                'settlement_date' => $settlementDate,
                'kind' => $batch->kind,
                'report_type' => $batch->report_type ?: 'COMBINED',
                'sequence' => $batch->sequence,
                'status' => $batch->status,
                'generation_source' => $batch->generation_source,
                'generated_by' => $batch->generated_by,
                'generated_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });
    }

    private function createDailyBatch(string $settlementDate): ResellerSettlementBatch
    {
        return app(ResellerSettlementBatchService::class)->createOrGetDailyBatch(
            $this->market,
            $this->actor,
            $this->at($settlementDate),
        );
    }

    private function at(string $settlementDate): CarbonImmutable
    {
        return CarbonImmutable::parse($settlementDate.' 12:00:00', 'Asia/Colombo');
    }

    private function makeReseller(Company $company, string $name): User
    {
        return User::query()->create([
            'uuid' => UuidService::generate(),
            'name' => $name,
            'email' => Str::lower(Str::random(8)).'@example.test',
            'password' => Hash::make('password'),
            'user_type' => 'RESELLER',
            'status' => UserStatus::ACTIVE->value,
            'company_id' => $company->id,
        ]);
    }

    private function seedEarning(
        User $reseller,
        int $orderId,
        string $businessDate,
        string $gross,
        ?Market $market = null,
        ?Currency $currency = null,
        string $currencyCode = 'LKR',
    ): ResellerEarningObligation {
        $market ??= $this->market;
        $currency ??= $this->currency;

        Order::query()->create([
            'id' => $orderId,
            'uuid' => UuidService::generate(),
            'order_number' => 'ORD-'.$orderId,
            'reseller_id' => $reseller->id,
            'market_id' => $market->id,
            'currency_id' => $currency->id,
            'status' => 'DELIVERED',
        ]);

        return ResellerEarningObligation::query()->create([
            'uuid' => UuidService::generate(),
            'obligation_number' => 'REO-'.$orderId,
            'reseller_id' => $reseller->id,
            'reseller_company_id' => $reseller->company_id,
            'order_id' => $orderId,
            'market_id' => $market->id,
            'currency_id' => $currency->id,
            'currency_code_snapshot' => $currencyCode,
            'business_date' => $businessDate,
            'cod_amount_snapshot' => '200.00',
            'service_charge_snapshot' => '10.00',
            'courier_charge_snapshot' => '20.00',
            'company_commission_snapshot' => '20.00',
            'gross_reseller_profit' => $gross,
            'source_type' => ResellerEarningObligation::SOURCE_COURIER_RECEIPT_CONFIRMATION,
            'source_idempotency_key' => 'earning:order:'.$orderId,
            'recorded_by' => $this->actor->id,
        ]);
    }

    private function seedDebt(
        User $reseller,
        int $orderId,
        string $effectiveDate,
        string $amount,
        string $currencyCode,
        int $currencyId,
    ): ResellerDebtObligation {
        if (! Order::query()->whereKey($orderId)->exists()) {
            Order::query()->create([
                'id' => $orderId,
                'uuid' => UuidService::generate(),
                'order_number' => 'RET-'.$orderId,
                'reseller_id' => $reseller->id,
                'market_id' => $this->market->id,
                'currency_id' => $currencyId,
                'status' => 'RETURNED',
            ]);
        }

        return ResellerDebtObligation::query()->create([
            'uuid' => UuidService::generate(),
            'obligation_number' => 'RDO-'.$orderId,
            'reseller_id' => $reseller->id,
            'reseller_company_id' => $reseller->company_id,
            'order_id' => $orderId,
            'market_id' => $this->market->id,
            'currency_id' => $currencyId,
            'currency_code_snapshot' => $currencyCode,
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

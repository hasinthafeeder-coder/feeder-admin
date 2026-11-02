<?php

namespace Tests\Feature\Settlement;

use App\Services\Settlement\AdminResellerSettlementAuthorizationService;
use App\Services\Settlement\AdminResellerSettlementReadService;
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
use Feeder\Core\Models\ResellerSettlementInvoiceOffset;
use Feeder\Core\Models\ResellerSettlementReviewItem;
use Feeder\Core\Models\User;
use Feeder\Core\Services\Settlement\ResellerOutstandingDebtQueryService;
use Feeder\Core\Services\Settlement\ResellerPlusReportQueryService;
use Feeder\Core\Services\Settlement\ResellerSettlementBatchService;
use Feeder\Core\Services\Settlement\ResellerSettlementCarryForwardReportQueryService;
use Feeder\Core\Services\Settlement\ResellerSettlementDebtOffsetCalculator;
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
 * Audit scenarios for reseller settlement carry-forward.
 *
 * Exercises the existing generation, debt, and payment services on the
 * isolated settlement schema. Does not change production behavior.
 */
class ResellerSettlementLedgerAuditScenarioTest extends TestCase
{
    use UsesIsolatedSqliteResellerSettlementDatabase;

    private User $actor;

    private Company $company;

    private Currency $lkr;

    private Currency $myr;

    private Market $sriLanka;

    private Market $malaysia;

    private User $resellerA;

    private User $resellerB;

    private static ?\Closure $onOffsetCreated = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpIsolatedSqliteResellerSettlementDatabase();
        config([
            'cache.default' => 'array',
            'feeder.markets.timezones.lk' => 'Asia/Colombo',
            'feeder.markets.timezones.my' => 'Asia/Kuala_Lumpur',
        ]);

        $this->lkr = Currency::query()->create(['code' => 'LKR']);
        $this->myr = Currency::query()->create(['code' => 'MYR']);
        $this->sriLanka = Market::query()->create([
            'uuid' => (string) Str::uuid(),
            'code' => 'lk',
            'name' => 'Sri Lanka',
            'currency_id' => $this->lkr->id,
            'is_active' => true,
        ]);
        $this->malaysia = Market::query()->create([
            'uuid' => (string) Str::uuid(),
            'code' => 'my',
            'name' => 'Malaysia',
            'currency_id' => $this->myr->id,
            'is_active' => true,
        ]);

        $this->company = Company::query()->create([
            'uuid' => UuidService::generate(),
            'name' => 'Audit Reseller Co',
        ]);

        $this->actor = User::query()->create([
            'uuid' => UuidService::generate(),
            'name' => 'Settlement Actor',
            'email' => 'actor-'.Str::lower(Str::random(6)).'@example.test',
            'password' => Hash::make('password'),
            'user_type' => UserType::SUPER_ADMIN->value,
            'status' => UserStatus::ACTIVE->value,
        ]);

        $this->resellerA = $this->makeReseller('Reseller A');
        $this->resellerB = $this->makeReseller('Reseller B');

        app(ResellerSettlementTransferFeeSettingsService::class)->seedApprovedDefaults();

        ResellerSettlementInvoiceOffset::created(function ($offset): void {
            if (self::$onOffsetCreated !== null) {
                (self::$onOffsetCreated)($offset);
            }
        });
    }

    protected function tearDown(): void
    {
        self::$onOffsetCreated = null;

        parent::tearDown();
    }

    public function test_partial_cash_remainder_is_offset_by_the_next_settlement(): void
    {
        $this->seedEarning($this->resellerA, $this->sriLanka, $this->lkr, 101, '2026-10-01', '500.00', '1000.00', '400.00', '20.00', '50.00', '30.00');
        $this->seedDebt($this->resellerA, $this->sriLanka, $this->lkr, 901, '2026-10-01', '100.00');

        $periodOne = $this->settle('lk', '2026-10-01');
        $invoiceOne = $periodOne['invoice'];

        $this->assertSame('500.00', $this->money($invoiceOne->gross_earnings_total));
        $this->assertSame('100.00', $this->money($invoiceOne->debt_deduction_total));
        $this->assertSame('30.00', $this->money($invoiceOne->transfer_fee_amount));
        $this->assertSame('applied', $this->feeStatus($invoiceOne));
        $this->assertSame('370.00', $this->money($invoiceOne->net_payable));
        $this->assertSame('0.00', $this->money($invoiceOne->amount_paid));
        $this->assertSame('370.00', $this->money($invoiceOne->outstanding_balance));
        $this->assertSame(ResellerSettlementInvoice::PAYMENT_STATUS_UNPAID, $invoiceOne->payment_status);
        $this->assertSame('0.00', $this->money($this->debtOutstanding($this->resellerA, 'LKR')));
        $this->assertSame(0, ResellerPayment::query()->count());

        $payment = app(ResellerSettlementPaymentService::class)->record(
            $invoiceOne,
            $this->actor,
            '200.00',
            (int) $this->lkr->id,
            'audit-p1-partial',
            true,
            'BANK-200',
        );
        $again = app(ResellerSettlementPaymentService::class)->record(
            $invoiceOne->fresh(),
            $this->actor,
            '200.00',
            (int) $this->lkr->id,
            'audit-p1-partial',
            true,
            'BANK-200',
        );

        $invoiceOne = $invoiceOne->fresh();
        $this->assertSame((int) $payment->id, (int) $again->id);
        $this->assertSame(1, ResellerPayment::query()->count());
        $this->assertSame('200.00', $this->money($invoiceOne->amount_paid));
        $this->assertSame('170.00', $this->money($invoiceOne->outstanding_balance));
        $this->assertSame(ResellerSettlementInvoice::PAYMENT_STATUS_PARTIALLY_PAID, $invoiceOne->payment_status);
        $this->assertSame(
            [ResellerSettlementInvoiceLine::LINE_PAYMENT_STATUS_UNPAID],
            $invoiceOne->earningLines()->pluck('line_payment_status')->all(),
        );

        $this->seedEarning($this->resellerA, $this->sriLanka, $this->lkr, 102, '2026-10-02', '200.00');
        $periodTwo = $this->settle('lk', '2026-10-02');
        $invoiceTwo = $periodTwo['invoice'];

        $invoiceOne = $invoiceOne->fresh();
        $this->assertSame('0.00', $this->money($invoiceOne->outstanding_balance));
        $this->assertSame('200.00', $this->money($invoiceOne->amount_paid));
        $this->assertSame('170.00', $this->money($invoiceOne->offset_applied_total));
        $this->assertSame('370.00', $this->money($invoiceOne->net_payable));
        $this->assertSame(ResellerSettlementInvoice::PAYMENT_STATUS_OFFSET_AND_PAID, $invoiceOne->payment_status);
        $this->assertSame(1, $invoiceOne->earningLines()->count());
        $this->assertSame('200.00', $this->money($invoiceTwo->gross_earnings_total));
        $this->assertSame('0.00', $this->money($invoiceTwo->debt_deduction_total));
        $this->assertSame('30.00', $this->money($invoiceTwo->transfer_fee_amount));
        $this->assertSame('170.00', $this->money($invoiceTwo->previous_invoice_offset_total));
        $this->assertSame('0.00', $this->money($invoiceTwo->net_payable));
        $this->assertSame('0.00', $this->money($invoiceTwo->amount_paid));
        $this->assertSame('0.00', $this->money($invoiceTwo->outstanding_balance));
        $this->assertSame(ResellerSettlementInvoice::PAYMENT_STATUS_UNPAID, $invoiceTwo->payment_status);
        $this->assertNotSame((int) $invoiceOne->id, (int) $invoiceTwo->id);
        $this->assertSame(2, ResellerSettlementInvoiceLine::query()->count());
        $this->assertSame(1, ResellerPayment::query()->count());
        $this->assertSame(1, ResellerSettlementInvoiceOffset::query()->count());

        $report = app(ResellerPlusReportQueryService::class)->buildReport([
            'reseller_id' => $this->resellerA->id,
            'market_id' => $this->sriLanka->id,
            'currency_code' => 'LKR',
        ]);
        $this->assertSame('0.00', $report['offset_summaries'][0]['eligible_earnings']);
        $this->assertSame('0.00', $report['offset_summaries'][0]['payable_earnings']);
        $this->assertSame('700.00', $report['offset_summaries'][0]['settled_earnings_excluded']);
        $this->assertSame('170.00', $report['balance_buckets'][0]['internal_invoice_offset_total']);
        $this->assertSame('200.00', $report['balance_buckets'][0]['cash_payment_total']);
        $this->assertSame('0.00', $report['balance_buckets'][0]['outstanding_invoice_balance']);
        $this->assertSame('0.00', $report['balance_buckets'][0]['debt_awaiting_allocation']);

        $labels = [];
        foreach ($report['earnings'] as $row) {
            $labels[(int) $row['order_id']] = (string) ($row['settlement_label'] ?? '');
        }
        $this->assertStringContainsString('cash payment and an internal invoice offset', $labels[101]);
        $this->assertStringContainsString('internal offset, not a cash payment', $labels[102]);
        $this->assertStringNotContainsString('Settled by a cash payment.', $labels[102]);
    }

    public function test_fully_paid_previous_invoice_stays_out_of_the_next_invoice(): void
    {
        $this->seedEarning($this->resellerA, $this->sriLanka, $this->lkr, 201, '2026-10-01', '500.00');
        $periodOne = $this->settle('lk', '2026-10-01');
        $invoiceOne = $periodOne['invoice'];

        $this->assertSame('470.00', $this->money($invoiceOne->net_payable));

        app(ResellerSettlementPaymentService::class)->record(
            $invoiceOne,
            $this->actor,
            '470.00',
            (int) $this->lkr->id,
            'audit-p1-full',
            true,
            'BANK-470',
        );

        $invoiceOne = $invoiceOne->fresh();
        $this->assertSame(ResellerSettlementInvoice::PAYMENT_STATUS_PAID, $invoiceOne->payment_status);
        $this->assertSame('0.00', $this->money($invoiceOne->outstanding_balance));
        $this->assertSame('470.00', $this->money($invoiceOne->amount_paid));
        $this->assertSame(
            [ResellerSettlementInvoiceLine::LINE_PAYMENT_STATUS_PAID],
            $invoiceOne->earningLines()->pluck('line_payment_status')->all(),
        );

        $this->seedEarning($this->resellerA, $this->sriLanka, $this->lkr, 202, '2026-10-02', '200.00');
        $invoiceTwo = $this->settle('lk', '2026-10-02')['invoice'];

        $this->assertSame('170.00', $this->money($invoiceTwo->net_payable));
        $this->assertSame('170.00', $this->money($invoiceTwo->outstanding_balance));
        $this->assertSame('0.00', $this->money($invoiceTwo->previous_invoice_offset_total));
        $this->assertSame(1, $invoiceTwo->earningLines()->count());
        $invoiceOne = $invoiceOne->fresh();
        $this->assertSame('0.00', $this->money($invoiceOne->outstanding_balance));
        $this->assertSame('470.00', $this->money($invoiceOne->amount_paid));
        $this->assertSame('0.00', $this->money($invoiceOne->offset_applied_total));
        $this->assertSame(ResellerSettlementInvoice::PAYMENT_STATUS_PAID, $invoiceOne->payment_status);
        $this->assertSame(
            [ResellerSettlementInvoiceLine::LINE_PAYMENT_STATUS_PAID],
            $invoiceOne->earningLines()->pluck('line_payment_status')->all(),
        );
        $this->assertSame(1, ResellerPayment::query()->count());
        $this->assertSame(0, ResellerSettlementInvoiceOffset::query()->count());
    }

    public function test_previous_debt_offsets_new_earnings_once(): void
    {
        $this->seedEarning($this->resellerA, $this->sriLanka, $this->lkr, 301, '2026-10-01', '500.00');
        $invoiceOne = $this->settle('lk', '2026-10-01')['invoice'];
        app(ResellerSettlementPaymentService::class)->record(
            $invoiceOne,
            $this->actor,
            '470.00',
            (int) $this->lkr->id,
            'audit-offset-p1',
            true,
            null,
        );

        $this->seedEarning($this->resellerA, $this->sriLanka, $this->lkr, 302, '2026-10-02', '200.00');
        $debt = $this->seedDebt($this->resellerA, $this->sriLanka, $this->lkr, 902, '2026-10-02', '80.00');
        $invoiceTwo = $this->settle('lk', '2026-10-02')['invoice'];

        $this->assertSame('200.00', $this->money($invoiceTwo->gross_earnings_total));
        $this->assertSame('80.00', $this->money($invoiceTwo->debt_deduction_total));
        $this->assertSame('30.00', $this->money($invoiceTwo->transfer_fee_amount));
        $this->assertSame('90.00', $this->money($invoiceTwo->net_payable));
        $this->assertSame('90.00', $this->money($invoiceTwo->outstanding_balance));
        $this->assertSame('0.00', $this->money($debt->fresh()->outstanding_amount));
        $this->assertSame(1, $invoiceTwo->debtAllocations()->count());
        $this->assertSame('80.00', $this->money($invoiceTwo->debtAllocations()->sum('allocated_amount')));
        $this->assertSame('0.00', $this->money($invoiceOne->fresh()->outstanding_balance));

        $repeat = $this->openRegenerate('lk', '2026-10-02');
        $this->assertSame('90.00', $repeat['net_payable']);
        $this->assertSame(1, ResellerSettlementInvoice::query()->where('batch_id', $repeat['batch_id'])->count());
        $this->assertSame('0.00', $this->money($debt->fresh()->outstanding_amount));
        $this->assertSame(1, $invoiceOne->fresh()->earningLines()->count());
    }

    public function test_deductions_above_earnings_floor_the_invoice_and_keep_remaining_debt(): void
    {
        $this->seedEarning($this->resellerA, $this->sriLanka, $this->lkr, 401, '2026-10-03', '40.00');
        $debt = $this->seedDebt($this->resellerA, $this->sriLanka, $this->lkr, 903, '2026-10-03', '100.00');
        $invoice = $this->settle('lk', '2026-10-03')['invoice'];

        $this->assertSame('40.00', $this->money($invoice->gross_earnings_total));
        $this->assertSame('40.00', $this->money($invoice->debt_deduction_total));
        $this->assertSame('30.00', $this->money($invoice->transfer_fee_amount));
        $this->assertSame('applied', $this->feeStatus($invoice));
        $this->assertSame('0.00', $this->money($invoice->net_payable));
        $this->assertSame('0.00', $this->money($invoice->amount_paid));
        $this->assertSame('0.00', $this->money($invoice->outstanding_balance));
        $this->assertSame(ResellerSettlementInvoice::PAYMENT_STATUS_UNPAID, $invoice->payment_status);
        $this->assertNull($invoice->effective_payment_id);
        $this->assertSame(0, ResellerPayment::query()->count());
        $this->assertSame('60.00', $this->money($debt->fresh()->outstanding_amount));

        $this->expectException(ResellerSettlementException::class);
        app(ResellerSettlementPaymentService::class)->record(
            $invoice,
            $this->actor,
            '0.01',
            (int) $this->lkr->id,
            'audit-zero-net-pay',
            true,
            null,
        );
    }

    public function test_fully_debt_offset_myr_invoice_stays_unpaid_without_a_payment_row(): void
    {
        $this->seedDebt($this->resellerA, $this->sriLanka, $this->lkr, 905, '2026-10-04', '100.00');
        $this->seedEarning($this->resellerA, $this->malaysia, $this->myr, 501, '2026-10-04', '100.00', '250.00', '80.00', '20.00', '30.00', '20.00');
        $debt = $this->seedDebt($this->resellerA, $this->malaysia, $this->myr, 904, '2026-10-04', '100.00');
        $invoice = $this->settle('my', '2026-10-04')['invoice'];

        $this->assertSame('MYR', $invoice->currency_code_snapshot);
        $this->assertSame('100.00', $this->money($invoice->gross_earnings_total));
        $this->assertSame('100.00', $this->money($invoice->debt_deduction_total));
        $this->assertSame('0.00', $this->money($invoice->transfer_fee_amount));
        $this->assertSame('not_configured', $this->feeStatus($invoice));
        $this->assertSame('0.00', $this->money($invoice->net_payable));
        $this->assertSame('0.00', $this->money($invoice->amount_paid));
        $this->assertSame('0.00', $this->money($invoice->outstanding_balance));
        $this->assertSame(ResellerSettlementInvoice::PAYMENT_STATUS_UNPAID, $invoice->payment_status);
        $this->assertSame(0, ResellerPayment::query()->count());
        $this->assertSame('0.00', $this->money($debt->fresh()->outstanding_amount));
        $this->assertSame('100.00', $this->money($this->debtOutstanding($this->resellerA, 'LKR')));
    }

    public function test_lkr_and_myr_and_two_resellers_stay_separate(): void
    {
        $this->seedDebt($this->resellerA, $this->sriLanka, $this->lkr, 910, '2026-10-05', '100.00');
        $this->seedEarning($this->resellerA, $this->sriLanka, $this->lkr, 601, '2026-10-05', '100.00');
        $this->seedEarning($this->resellerB, $this->sriLanka, $this->lkr, 602, '2026-10-05', '80.00');
        $this->seedEarning($this->resellerA, $this->malaysia, $this->myr, 603, '2026-10-05', '50.00');

        $lk = $this->settle('lk', '2026-10-05');
        $my = $this->settle('my', '2026-10-05');

        $this->assertSame(2, ResellerSettlementInvoice::query()->where('batch_id', $lk['batch']->id)->count());
        $this->assertSame(1, ResellerSettlementInvoice::query()->where('batch_id', $my['batch']->id)->count());

        $invoiceA = $this->invoiceFor($lk['batch'], $this->resellerA, 'LKR');
        $invoiceB = $this->invoiceFor($lk['batch'], $this->resellerB, 'LKR');
        $invoiceMyr = $this->invoiceFor($my['batch'], $this->resellerA, 'MYR');

        $this->assertSame('0.00', $this->money($invoiceA->net_payable));
        $this->assertSame('100.00', $this->money($invoiceA->debt_deduction_total));
        $this->assertSame('30.00', $this->money($invoiceA->transfer_fee_amount));
        $this->assertSame('0.00', $this->money($invoiceA->outstanding_balance));
        $this->assertSame('0.00', $this->money($this->debtOutstanding($this->resellerA, 'LKR')));
        $this->assertSame('50.00', $this->money($invoiceB->net_payable));
        $this->assertSame('0.00', $this->money($invoiceB->debt_deduction_total));
        $this->assertSame('50.00', $this->money($invoiceMyr->net_payable));
        $this->assertSame('0.00', $this->money($invoiceMyr->transfer_fee_amount));
        $this->assertSame('0.00', $this->money($this->debtOutstanding($this->resellerA, 'MYR')));
        $this->assertSame('0.00', $this->money($this->debtOutstanding($this->resellerB, 'LKR')));
    }

    public function test_repeated_daily_generation_preserves_amounts_and_catch_up_does_not_duplicate_lines(): void
    {
        $this->seedEarning($this->resellerA, $this->sriLanka, $this->lkr, 701, '2026-10-06', '150.00');
        $debt = $this->seedDebt($this->resellerA, $this->sriLanka, $this->lkr, 911, '2026-10-06', '40.00');

        $first = $this->generateOnly('lk', '2026-10-06');
        $firstInvoiceId = (int) $first['invoice']->id;
        $firstNumber = (string) $first['invoice']->invoice_number;
        $firstUuid = (string) $first['invoice']->uuid;

        $second = $this->generateOnly('lk', '2026-10-06');

        $this->assertSame((int) $first['batch']->id, (int) $second['batch']->id);
        $this->assertNotSame($firstInvoiceId, (int) $second['invoice']->id);
        $this->assertNotSame($firstUuid, (string) $second['invoice']->uuid);
        $this->assertSame($firstNumber, (string) $second['invoice']->invoice_number);
        $this->assertSame('80.00', $this->money($second['invoice']->net_payable));
        $this->assertSame('40.00', $this->money($second['invoice']->debt_deduction_total));
        $this->assertSame(1, ResellerSettlementInvoiceLine::query()->count());
        $this->assertSame(1, $second['invoice']->debtAllocations()->count());
        $this->assertSame('0.00', $this->money($debt->fresh()->outstanding_amount));
        $this->assertSame(1, ResellerSettlementBatch::query()->count());

        $catchUp = app(ResellerSettlementBatchService::class)->createCatchUpBatch(
            $this->sriLanka,
            $this->actor,
            $this->at('2026-10-06'),
        );
        $catchUpResult = app(ResellerSettlementGenerationService::class)->generate($catchUp);

        $this->assertSame(0, $catchUpResult['invoice_count']);
        $this->assertSame(1, $catchUpResult['skipped_already_allocated_count']);
        $this->assertSame(1, ResellerSettlementInvoiceLine::query()->count());
        $this->assertSame('0.00', $this->money($debt->fresh()->outstanding_amount));
        $this->assertSame(2, ResellerSettlementBatch::query()->count());
    }

    public function test_negative_gross_is_excluded_from_the_payable_invoice(): void
    {
        $this->seedEarning($this->resellerA, $this->sriLanka, $this->lkr, 801, '2026-10-07', '100.00');
        $this->seedEarning($this->resellerA, $this->sriLanka, $this->lkr, 802, '2026-10-07', '-25.00');

        $generated = $this->generateOnly('lk', '2026-10-07');

        $this->assertSame('100.00', $this->money($generated['invoice']->gross_earnings_total));
        $this->assertSame('70.00', $this->money($generated['invoice']->net_payable));
        $this->assertSame(1, $generated['invoice']->earningLines()->count());
        $this->assertSame(1, ResellerSettlementReviewItem::query()->count());
        $this->assertSame('-25.00', $this->money(ResellerSettlementReviewItem::query()->value('gross_reseller_profit')));
    }

    public function test_next_settlement_fully_offsets_one_previous_invoice_without_a_payment(): void
    {
        $this->seedEarning($this->resellerA, $this->sriLanka, $this->lkr, 1101, '2026-10-01', '130.00');
        $previous = $this->settle('lk', '2026-10-01');
        $lineId = (int) $previous['invoice']->earningLines()->value('id');
        $lineGross = $this->money($previous['invoice']->earningLines()->value('gross_reseller_profit'));

        $this->seedEarning($this->resellerA, $this->sriLanka, $this->lkr, 1102, '2026-10-02', '200.00');
        $next = $this->settle('lk', '2026-10-02');

        $previousInvoice = $previous['invoice']->fresh();
        $this->assertSame('100.00', $this->money($previousInvoice->net_payable));
        $this->assertSame('100.00', $this->money($previousInvoice->offset_applied_total));
        $this->assertSame('0.00', $this->money($previousInvoice->outstanding_balance));
        $this->assertSame('0.00', $this->money($previousInvoice->amount_paid));
        $this->assertSame(ResellerSettlementInvoice::PAYMENT_STATUS_OFFSET_SETTLED, $previousInvoice->payment_status);
        $this->assertSame($lineId, (int) $previousInvoice->earningLines()->value('id'));
        $this->assertSame($lineGross, $this->money($previousInvoice->earningLines()->value('gross_reseller_profit')));
        $this->assertSame('70.00', $this->money($next['invoice']->net_payable));
        $this->assertSame('100.00', $this->money($next['invoice']->previous_invoice_offset_total));
        $this->assertSame(0, ResellerPayment::query()->count());
        $this->assertSame(1, ResellerSettlementInvoiceOffset::query()->count());
    }

    public function test_previous_invoice_is_partially_offset_when_new_earnings_are_smaller(): void
    {
        $this->seedEarning($this->resellerA, $this->sriLanka, $this->lkr, 1201, '2026-10-01', '130.00');
        $previous = $this->settle('lk', '2026-10-01')['invoice'];

        $this->seedEarning($this->resellerA, $this->sriLanka, $this->lkr, 1202, '2026-10-02', '80.00');
        $next = $this->settle('lk', '2026-10-02')['invoice'];

        $previous = $previous->fresh();
        $this->assertSame('50.00', $this->money($previous->offset_applied_total));
        $this->assertSame('50.00', $this->money($previous->outstanding_balance));
        $this->assertSame('100.00', $this->money($previous->net_payable));
        $this->assertSame(ResellerSettlementInvoice::PAYMENT_STATUS_PARTIALLY_OFFSET, $previous->payment_status);
        $this->assertSame('0.00', $this->money($next->net_payable));
        $this->assertSame('50.00', $this->money($next->previous_invoice_offset_total));
        $this->assertSame(0, ResellerPayment::query()->count());
    }

    public function test_multiple_previous_invoices_are_offset_oldest_first(): void
    {
        $this->seedEarning($this->resellerA, $this->sriLanka, $this->lkr, 1302, '2026-10-02', '110.00');
        $newer = $this->settle('lk', '2026-10-02')['invoice'];
        $this->seedEarning($this->resellerA, $this->sriLanka, $this->lkr, 1301, '2026-10-01', '130.00');
        $oldest = $this->settle('lk', '2026-10-01')['invoice'];

        $this->assertSame('100.00', $this->money($oldest->fresh()->outstanding_balance));
        $this->assertSame('80.00', $this->money($newer->fresh()->outstanding_balance));
        $this->assertSame(0, ResellerSettlementInvoiceOffset::query()->count());

        $this->seedEarning($this->resellerA, $this->sriLanka, $this->lkr, 1303, '2026-10-03', '180.00');
        $current = $this->settle('lk', '2026-10-03')['invoice'];

        $oldest = $oldest->fresh();
        $newer = $newer->fresh();
        $this->assertSame('0.00', $this->money($oldest->outstanding_balance));
        $this->assertSame('100.00', $this->money($oldest->offset_applied_total));
        $this->assertSame(ResellerSettlementInvoice::PAYMENT_STATUS_OFFSET_SETTLED, $oldest->payment_status);
        $this->assertSame('30.00', $this->money($newer->outstanding_balance));
        $this->assertSame('50.00', $this->money($newer->offset_applied_total));
        $this->assertSame(ResellerSettlementInvoice::PAYMENT_STATUS_PARTIALLY_OFFSET, $newer->payment_status);
        $this->assertSame('0.00', $this->money($current->net_payable));
        $this->assertSame('150.00', $this->money($current->previous_invoice_offset_total));

        $amounts = ResellerSettlementInvoiceOffset::query()
            ->orderBy('allocation_sequence')
            ->pluck('allocated_amount')
            ->map(fn ($amount) => $this->money($amount))
            ->all();
        $this->assertSame(['100.00', '50.00'], $amounts);
        $this->assertSame(0, ResellerPayment::query()->count());
    }

    public function test_insufficient_earnings_leave_later_previous_dues_untouched(): void
    {
        $this->seedEarning($this->resellerA, $this->sriLanka, $this->lkr, 1402, '2026-10-02', '110.00');
        $newer = $this->settle('lk', '2026-10-02')['invoice'];
        $this->seedEarning($this->resellerA, $this->sriLanka, $this->lkr, 1401, '2026-10-01', '130.00');
        $oldest = $this->settle('lk', '2026-10-01')['invoice'];

        $this->seedEarning($this->resellerA, $this->sriLanka, $this->lkr, 1403, '2026-10-03', '80.00');
        $current = $this->settle('lk', '2026-10-03')['invoice'];

        $this->assertSame('50.00', $this->money($oldest->fresh()->outstanding_balance));
        $this->assertSame('80.00', $this->money($newer->fresh()->outstanding_balance));
        $this->assertSame('0.00', $this->money($newer->fresh()->offset_applied_total));
        $this->assertSame(ResellerSettlementInvoice::PAYMENT_STATUS_UNPAID, $newer->fresh()->payment_status);
        $this->assertSame('0.00', $this->money($current->net_payable));
        $this->assertSame('50.00', $this->money($current->previous_invoice_offset_total));
        $this->assertSame(1, ResellerSettlementInvoiceOffset::query()->count());
    }

    public function test_earnings_above_previous_dues_remain_payable(): void
    {
        $this->seedEarning($this->resellerA, $this->sriLanka, $this->lkr, 1501, '2026-10-01', '130.00');
        $previous = $this->settle('lk', '2026-10-01')['invoice'];

        $this->seedEarning($this->resellerA, $this->sriLanka, $this->lkr, 1502, '2026-10-02', '250.00');
        $current = $this->settle('lk', '2026-10-02')['invoice'];

        $this->assertSame(ResellerSettlementInvoice::PAYMENT_STATUS_OFFSET_SETTLED, $previous->fresh()->payment_status);
        $this->assertSame('0.00', $this->money($previous->fresh()->amount_paid));
        $this->assertSame('120.00', $this->money($current->net_payable));
        $this->assertSame('120.00', $this->money($current->outstanding_balance));
        $this->assertSame('100.00', $this->money($current->previous_invoice_offset_total));
        $this->assertSame('30.00', $this->money($current->transfer_fee_amount));
        $this->assertSame(0, ResellerPayment::query()->count());
    }

    public function test_debt_fee_and_previous_invoice_offset_are_separate_deductions(): void
    {
        $this->seedEarning($this->resellerA, $this->sriLanka, $this->lkr, 1601, '2026-10-01', '130.00');
        $previous = $this->settle('lk', '2026-10-01')['invoice'];

        $this->seedEarning($this->resellerA, $this->sriLanka, $this->lkr, 1602, '2026-10-02', '200.00');
        $debt = $this->seedDebt($this->resellerA, $this->sriLanka, $this->lkr, 1603, '2026-10-02', '50.00');
        $current = $this->settle('lk', '2026-10-02')['invoice'];

        $this->assertSame('200.00', $this->money($current->gross_earnings_total));
        $this->assertSame('50.00', $this->money($current->debt_deduction_total));
        $this->assertSame('30.00', $this->money($current->transfer_fee_amount));
        $this->assertSame('100.00', $this->money($current->previous_invoice_offset_total));
        $this->assertSame('20.00', $this->money($current->net_payable));
        $this->assertSame('0.00', $this->money($debt->fresh()->outstanding_amount));
        $this->assertSame('0.00', $this->money($previous->fresh()->outstanding_balance));
        $this->assertSame(1, $current->debtAllocations()->count());
        $this->assertSame(1, $current->offsetsIssued()->count());
        $this->assertSame(0, ResellerPayment::query()->count());

        $buckets = app(ResellerSettlementCarryForwardReportQueryService::class)
            ->balanceBuckets([
                'reseller_id' => $this->resellerA->id,
                'market_id' => $this->sriLanka->id,
                'currency_code' => 'LKR',
            ]);
        $this->assertSame('20.00', $buckets[0]['outstanding_invoice_balance']);
        $this->assertSame('0.00', $buckets[0]['debt_awaiting_allocation']);
        $this->assertSame('100.00', $buckets[0]['internal_invoice_offset_total']);
        $this->assertSame('0.00', $buckets[0]['cash_payment_total']);
    }

    public function test_fully_debt_offset_earnings_do_not_reduce_previous_invoice_dues(): void
    {
        $this->seedEarning($this->resellerA, $this->sriLanka, $this->lkr, 1701, '2026-10-01', '130.00');
        $previous = $this->settle('lk', '2026-10-01')['invoice'];

        $this->seedEarning($this->resellerA, $this->sriLanka, $this->lkr, 1702, '2026-10-02', '40.00');
        $debt = $this->seedDebt($this->resellerA, $this->sriLanka, $this->lkr, 1703, '2026-10-02', '100.00');
        $current = $this->settle('lk', '2026-10-02')['invoice'];

        $this->assertSame('40.00', $this->money($current->debt_deduction_total));
        $this->assertSame('0.00', $this->money($current->previous_invoice_offset_total));
        $this->assertSame('0.00', $this->money($current->net_payable));
        $this->assertSame(ResellerSettlementInvoice::PAYMENT_STATUS_UNPAID, $current->payment_status);
        $this->assertSame('100.00', $this->money($previous->fresh()->outstanding_balance));
        $this->assertSame('0.00', $this->money($previous->fresh()->offset_applied_total));
        $this->assertSame('60.00', $this->money($debt->fresh()->outstanding_amount));
        $this->assertSame(0, ResellerSettlementInvoiceOffset::query()->count());
        $this->assertSame(0, ResellerPayment::query()->count());
    }

    public function test_repeated_generation_recreates_only_its_own_invoice_offsets(): void
    {
        $this->seedEarning($this->resellerA, $this->sriLanka, $this->lkr, 1801, '2026-10-01', '130.00');
        $previous = $this->settle('lk', '2026-10-01');
        $previousInvoiceId = (int) $previous['invoice']->id;

        $this->seedEarning($this->resellerA, $this->sriLanka, $this->lkr, 1802, '2026-10-02', '200.00');
        $first = $this->generateOnly('lk', '2026-10-02');
        $second = $this->generateOnly('lk', '2026-10-02');

        $previousInvoice = $previous['invoice']->fresh();
        $this->assertSame($previousInvoiceId, (int) $previousInvoice->id);
        $this->assertSame('0.00', $this->money($previousInvoice->outstanding_balance));
        $this->assertSame('100.00', $this->money($previousInvoice->offset_applied_total));
        $this->assertSame('100.00', $this->money($previousInvoice->net_payable));
        $this->assertSame(1, $previousInvoice->earningLines()->count());
        $this->assertSame('70.00', $this->money($second['invoice']->net_payable));
        $this->assertSame(1, ResellerSettlementInvoiceOffset::query()->count());
        $this->assertSame((int) $second['invoice']->id, (int) ResellerSettlementInvoiceOffset::query()->value('source_invoice_id'));
        $this->assertNotSame((int) $first['invoice']->id, (int) $second['invoice']->id);
        $this->assertSame(0, ResellerPayment::query()->count());

        $previous['batch']->forceFill([
            'status' => ResellerSettlementBatch::STATUS_OPEN,
            'locked_by' => null,
            'locked_at' => null,
        ])->save();

        try {
            app(ResellerSettlementGenerationService::class)->generate($previous['batch']->fresh());
            $this->fail('Rebuilding an invoice that a later batch offset must abort.');
        } catch (ResellerSettlementException $exception) {
            $this->assertSame('RESELLER_SETTLEMENT_BATCH_TARGETED_BY_OTHER_OFFSET', $exception->errorCode);
        }

        $this->assertSame('0.00', $this->money($previous['invoice']->fresh()->outstanding_balance));
        $this->assertSame(1, ResellerSettlementInvoiceOffset::query()->count());
        $this->assertSame(1, $previous['invoice']->fresh()->earningLines()->count());
    }

    public function test_offset_failure_rolls_back_previous_invoice_balances(): void
    {
        $this->seedEarning($this->resellerA, $this->sriLanka, $this->lkr, 1901, '2026-10-01', '130.00');
        $previous = $this->settle('lk', '2026-10-01')['invoice'];

        $this->seedEarning($this->resellerA, $this->sriLanka, $this->lkr, 1902, '2026-10-02', '200.00');
        $batch = app(ResellerSettlementBatchService::class)->createOrGetDailyBatch(
            $this->sriLanka,
            $this->actor,
            $this->at('2026-10-02'),
        );

        self::$onOffsetCreated = function (): void {
            throw new \RuntimeException('forced invoice offset failure');
        };

        try {
            app(ResellerSettlementGenerationService::class)->generate($batch);
            $this->fail('Expected the offset write to abort generation.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('forced invoice offset failure', $exception->getMessage());
        } finally {
            self::$onOffsetCreated = null;
        }

        $previous = $previous->fresh();
        $this->assertSame('100.00', $this->money($previous->outstanding_balance));
        $this->assertSame('0.00', $this->money($previous->offset_applied_total));
        $this->assertSame(ResellerSettlementInvoice::PAYMENT_STATUS_UNPAID, $previous->payment_status);
        $this->assertSame(0, ResellerSettlementInvoiceOffset::query()->count());
        $this->assertSame(1, ResellerSettlementInvoice::query()->count());
        $this->assertSame(0, ResellerPayment::query()->count());
    }

    public function test_simulated_balance_collision_does_not_keep_a_duplicate_offset(): void
    {
        $this->seedEarning($this->resellerA, $this->sriLanka, $this->lkr, 2001, '2026-10-01', '130.00');
        $previous = $this->settle('lk', '2026-10-01')['invoice'];

        $this->seedEarning($this->resellerA, $this->sriLanka, $this->lkr, 2002, '2026-10-02', '200.00');
        $batch = app(ResellerSettlementBatchService::class)->createOrGetDailyBatch(
            $this->sriLanka,
            $this->actor,
            $this->at('2026-10-02'),
        );

        self::$onOffsetCreated = function (ResellerSettlementInvoiceOffset $offset): void {
            ResellerSettlementInvoice::query()->whereKey($offset->target_invoice_id)->update([
                'outstanding_balance' => '0.01',
            ]);
        };

        try {
            app(ResellerSettlementGenerationService::class)->generate($batch);
            $this->fail('Expected the compare-and-swap to reject the collided balance.');
        } catch (ResellerSettlementException $exception) {
            $this->assertSame('RESELLER_SETTLEMENT_INVOICE_OFFSET_CONFLICT', $exception->errorCode);
        } finally {
            self::$onOffsetCreated = null;
        }

        $previous = $previous->fresh();
        $this->assertSame('100.00', $this->money($previous->outstanding_balance));
        $this->assertSame('0.00', $this->money($previous->offset_applied_total));
        $this->assertSame(0, ResellerSettlementInvoiceOffset::query()->count());
        $this->assertSame(1, ResellerSettlementInvoice::query()->count());
        $this->assertSame(0, ResellerPayment::query()->count());
    }

    public function test_offsets_do_not_cross_resellers_or_currencies(): void
    {
        $this->seedEarning($this->resellerA, $this->sriLanka, $this->lkr, 2101, '2026-10-01', '130.00');
        $this->seedEarning($this->resellerB, $this->sriLanka, $this->lkr, 2102, '2026-10-01', '110.00');
        $this->seedEarning($this->resellerA, $this->malaysia, $this->myr, 2103, '2026-10-01', '40.00');
        $lk = $this->settle('lk', '2026-10-01');
        $my = $this->settle('my', '2026-10-01');

        $invoiceA = $this->invoiceFor($lk['batch'], $this->resellerA, 'LKR');
        $invoiceB = $this->invoiceFor($lk['batch'], $this->resellerB, 'LKR');
        $invoiceMyr = $this->invoiceFor($my['batch'], $this->resellerA, 'MYR');
        $this->assertSame('100.00', $this->money($invoiceA->outstanding_balance));
        $this->assertSame('80.00', $this->money($invoiceB->outstanding_balance));
        $this->assertSame('40.00', $this->money($invoiceMyr->outstanding_balance));

        $this->seedEarning($this->resellerA, $this->sriLanka, $this->lkr, 2104, '2026-10-02', '200.00');
        $next = $this->settle('lk', '2026-10-02');
        $nextInvoice = $this->invoiceFor($next['batch'], $this->resellerA, 'LKR');

        $this->assertSame('70.00', $this->money($nextInvoice->net_payable));
        $this->assertSame('100.00', $this->money($nextInvoice->previous_invoice_offset_total));
        $this->assertSame('0.00', $this->money($invoiceA->fresh()->outstanding_balance));
        $this->assertSame('80.00', $this->money($invoiceB->fresh()->outstanding_balance));
        $this->assertSame('0.00', $this->money($invoiceB->fresh()->offset_applied_total));
        $this->assertSame('40.00', $this->money($invoiceMyr->fresh()->outstanding_balance));
        $this->assertSame('0.00', $this->money($invoiceMyr->fresh()->offset_applied_total));
        $this->assertSame(1, ResellerSettlementInvoiceOffset::query()->count());
        $this->assertSame((int) $invoiceA->id, (int) ResellerSettlementInvoiceOffset::query()->value('target_invoice_id'));
        $this->assertSame(0, ResellerPayment::query()->count());
    }

    public function test_cash_after_partial_offset_pays_only_the_remaining_balance(): void
    {
        $this->seedEarning($this->resellerA, $this->sriLanka, $this->lkr, 2201, '2026-10-01', '130.00');
        $previous = $this->settle('lk', '2026-10-01')['invoice'];
        $this->seedEarning($this->resellerA, $this->sriLanka, $this->lkr, 2202, '2026-10-02', '80.00');
        $this->settle('lk', '2026-10-02');

        $previous = $previous->fresh();
        $this->assertSame('50.00', $this->money($previous->outstanding_balance));
        $this->assertSame(ResellerSettlementInvoice::PAYMENT_STATUS_PARTIALLY_OFFSET, $previous->payment_status);
        $this->assertTrue(app(AdminResellerSettlementAuthorizationService::class)->invoiceEligibleForPaymentAction(
            ResellerSettlementBatch::query()->findOrFail($previous->batch_id),
            $previous,
        ));

        app(ResellerSettlementPaymentService::class)->record(
            $previous,
            $this->actor,
            '50.00',
            (int) $this->lkr->id,
            'audit-offset-then-cash',
            true,
            'BANK-50',
        );

        $previous = $previous->fresh();
        $this->assertSame('50.00', $this->money($previous->amount_paid));
        $this->assertSame('50.00', $this->money($previous->offset_applied_total));
        $this->assertSame('0.00', $this->money($previous->outstanding_balance));
        $this->assertSame(ResellerSettlementInvoice::PAYMENT_STATUS_OFFSET_AND_PAID, $previous->payment_status);
        $this->assertSame(1, ResellerPayment::query()->count());
        $this->assertSame(
            [ResellerSettlementInvoiceLine::LINE_PAYMENT_STATUS_UNPAID],
            $previous->earningLines()->pluck('line_payment_status')->all(),
        );
    }

    public function test_open_invoice_with_cash_and_offset_keeps_both_visible_and_accepts_the_remaining_cash(): void
    {
        $this->seedEarning($this->resellerA, $this->sriLanka, $this->lkr, 2301, '2026-10-01', '130.00');
        $settled = $this->settle('lk', '2026-10-01');
        $previous = $settled['invoice'];
        $this->assertSame('100.00', $this->money($previous->net_payable));

        app(ResellerSettlementPaymentService::class)->record(
            $previous,
            $this->actor,
            '40.00',
            (int) $this->lkr->id,
            'audit-mixed-open-cash',
            true,
            'BANK-40',
        );

        $this->seedEarning($this->resellerA, $this->sriLanka, $this->lkr, 2302, '2026-10-02', '50.00');
        $next = $this->settle('lk', '2026-10-02');

        $previous = $previous->fresh();
        $this->assertSame('40.00', $this->money($previous->amount_paid));
        $this->assertSame('20.00', $this->money($previous->offset_applied_total));
        $this->assertSame('40.00', $this->money($previous->outstanding_balance));
        $this->assertSame('40.00', $this->money(
            (float) $previous->net_payable - (float) $previous->amount_paid - (float) $previous->offset_applied_total
        ));
        $this->assertSame(ResellerSettlementInvoice::PAYMENT_STATUS_PARTIAL_AND_OFFSET, $previous->payment_status);
        $this->assertSame('20.00', $this->money($next['invoice']->previous_invoice_offset_total));
        $this->assertSame(1, ResellerPayment::query()->count());
        $this->assertSame(
            [ResellerSettlementInvoiceLine::LINE_PAYMENT_STATUS_UNPAID],
            $previous->earningLines()->pluck('line_payment_status')->all(),
        );
        $this->assertTrue(app(AdminResellerSettlementAuthorizationService::class)->invoiceEligibleForPaymentAction(
            $settled['batch']->fresh(),
            $previous,
        ));

        $column = app(AdminResellerSettlementReadService::class)->settledColumnState($settled['batch']->fresh());
        $this->assertSame('partial', $column['mode']);
        $this->assertStringContainsString('open with both cash and an internal offset', $column['title']);

        $report = app(ResellerPlusReportQueryService::class)->buildReport([
            'reseller_id' => $this->resellerA->id,
            'currency_code' => 'LKR',
        ]);
        $labels = [];
        foreach ($report['earnings'] as $row) {
            $labels[(int) $row['order_id']] = (string) ($row['settlement_label'] ?? '');
        }
        $this->assertStringContainsString('Balance remains', $labels[2301]);
        $this->assertStringContainsString('internal offset, not a cash payment', $labels[2302]);

        app(ResellerSettlementPaymentService::class)->record(
            $previous,
            $this->actor,
            '40.00',
            (int) $this->lkr->id,
            'audit-mixed-open-remainder',
            true,
            'BANK-40B',
        );

        $previous = $previous->fresh();
        $this->assertSame('80.00', $this->money($previous->amount_paid));
        $this->assertSame('20.00', $this->money($previous->offset_applied_total));
        $this->assertSame('0.00', $this->money($previous->outstanding_balance));
        $this->assertSame(ResellerSettlementInvoice::PAYMENT_STATUS_OFFSET_AND_PAID, $previous->payment_status);
        $this->assertSame(2, ResellerPayment::query()->count());
        $this->assertSame(
            [ResellerSettlementInvoiceLine::LINE_PAYMENT_STATUS_UNPAID],
            $previous->earningLines()->pluck('line_payment_status')->all(),
        );
    }

    public function test_rebuild_after_payment_rolls_back_and_preserves_the_partial_balance(): void
    {
        $this->seedEarning($this->resellerA, $this->sriLanka, $this->lkr, 851, '2026-10-08', '500.00');
        $settled = $this->settle('lk', '2026-10-08');
        app(ResellerSettlementPaymentService::class)->record(
            $settled['invoice'],
            $this->actor,
            '100.00',
            (int) $this->lkr->id,
            'audit-locked-rebuild',
            true,
            null,
        );

        $batch = $settled['batch']->fresh();
        $batch->forceFill(['status' => ResellerSettlementBatch::STATUS_OPEN])->save();

        try {
            app(ResellerSettlementGenerationService::class)->generate($batch);
            $this->fail('Rebuild of a paid OPEN batch must abort.');
        } catch (ResellerSettlementException $exception) {
            $this->assertSame('RESELLER_SETTLEMENT_BATCH_HAS_PAYMENTS', $exception->errorCode);
        }

        $invoice = $settled['invoice']->fresh();
        $this->assertSame('100.00', $this->money($invoice->amount_paid));
        $this->assertSame('370.00', $this->money($invoice->outstanding_balance));
        $this->assertSame(1, ResellerPayment::query()->count());
        $this->assertSame(1, ResellerSettlementInvoiceLine::query()->count());
    }

    public function test_minus_report_date_filter_hides_carried_debt_and_does_not_list_allocations(): void
    {
        $old = $this->seedDebt($this->resellerA, $this->sriLanka, $this->lkr, 921, '2026-10-01', '100.00');
        $this->seedEarning($this->resellerA, $this->sriLanka, $this->lkr, 861, '2026-10-01', '40.00');
        $this->settle('lk', '2026-10-01');
        $this->assertSame('60.00', $this->money($old->fresh()->outstanding_amount));

        $fresh = $this->seedDebt($this->resellerA, $this->sriLanka, $this->lkr, 922, '2026-10-02', '25.00');
        $query = app(ResellerOutstandingDebtQueryService::class);

        $periodTwo = $query->totalsByCurrency([
            'reseller_id' => $this->resellerA->id,
            'currency_code' => 'LKR',
            'date_from' => '2026-10-02',
            'date_to' => '2026-10-02',
        ]);
        $this->assertSame('25.00', $periodTwo[0]['original_total']);
        $this->assertSame('25.00', $periodTwo[0]['outstanding_total']);
        $this->assertSame(1, $periodTwo[0]['obligation_count']);

        $all = $query->totalsByCurrency([
            'reseller_id' => $this->resellerA->id,
            'currency_code' => 'LKR',
        ]);
        $this->assertSame('125.00', $all[0]['original_total']);
        $this->assertSame('85.00', $all[0]['outstanding_total']);

        $this->assertSame('60.00', $this->money($old->fresh()->outstanding_amount));
        $this->assertSame('25.00', $this->money($fresh->outstanding_amount));
        $this->assertSame(
            1,
            ResellerSettlementDebtAllocation::query()
                ->where('debt_obligation_id', $old->id)
                ->count(),
        );
    }

    /**
     * @return array{batch: ResellerSettlementBatch, invoice: ResellerSettlementInvoice}
     */
    private function settle(string $marketCode, string $date): array
    {
        $generated = $this->generateOnly($marketCode, $date);
        $locked = app(ResellerSettlementLockService::class)->lock($generated['batch'], $this->actor);

        return [
            'batch' => $locked,
            'invoice' => $generated['invoice']->fresh(),
        ];
    }

    /**
     * @return array{batch: ResellerSettlementBatch, invoice: ResellerSettlementInvoice}
     */
    private function generateOnly(string $marketCode, string $date): array
    {
        $market = $marketCode === 'my' ? $this->malaysia : $this->sriLanka;
        $batch = app(ResellerSettlementBatchService::class)->createOrGetDailyBatch(
            $market,
            $this->actor,
            $this->at($date),
        );
        app(ResellerSettlementGenerationService::class)->generate($batch);
        $batch = $batch->fresh();
        $invoice = ResellerSettlementInvoice::query()->where('batch_id', $batch->id)->orderBy('id')->first();
        $this->assertNotNull($invoice);

        return [
            'batch' => $batch,
            'invoice' => $invoice,
        ];
    }

    /**
     * @return array{batch_id: int, net_payable: string}
     */
    private function openRegenerate(string $marketCode, string $date): array
    {
        $market = $marketCode === 'my' ? $this->malaysia : $this->sriLanka;
        $batch = ResellerSettlementBatch::query()
            ->where('market_id', $market->id)
            ->whereDate('settlement_date', $date)
            ->where('kind', ResellerSettlementBatch::KIND_DAILY)
            ->firstOrFail();
        $batch->forceFill([
            'status' => ResellerSettlementBatch::STATUS_OPEN,
            'locked_by' => null,
            'locked_at' => null,
        ])->save();

        app(ResellerSettlementGenerationService::class)->generate($batch->fresh());
        $invoice = ResellerSettlementInvoice::query()->where('batch_id', $batch->id)->firstOrFail();

        return [
            'batch_id' => (int) $batch->id,
            'net_payable' => $this->money($invoice->net_payable),
        ];
    }

    /**
     * @return array{eligible_earnings: string, outstanding_debt: string, payable_earnings: string, remaining_debt: string}
     */
    private function plusProjection(User $reseller, Market $market, string $currencyCode): array
    {
        $rows = app(ResellerPlusReportQueryService::class)->obligationsQuery([
            'reseller_id' => $reseller->id,
            'market_id' => $market->id,
            'currency_code' => $currencyCode,
        ])->get();

        $eligible = '0.00';
        foreach ($rows as $row) {
            $eligible = number_format((float) $eligible + (float) $row->gross_reseller_profit, 2, '.', '');
        }

        $outstanding = '0.00';
        foreach (app(ResellerOutstandingDebtQueryService::class)->outstandingByResellerAndCurrency($reseller->id, $market->id) as $debtRow) {
            if ((string) $debtRow['currency'] === $currencyCode) {
                $outstanding = (string) $debtRow['outstanding_total'];
            }
        }

        return app(ResellerSettlementDebtOffsetCalculator::class)->calculate($eligible, $outstanding);
    }

    private function invoiceFor(ResellerSettlementBatch $batch, User $reseller, string $currency): ResellerSettlementInvoice
    {
        return ResellerSettlementInvoice::query()
            ->where('batch_id', $batch->id)
            ->where('reseller_id', $reseller->id)
            ->where('currency_code_snapshot', $currency)
            ->firstOrFail();
    }

    private function debtOutstanding(User $reseller, string $currency): string
    {
        return number_format((float) ResellerDebtObligation::query()
            ->where('reseller_id', $reseller->id)
            ->where('currency_code_snapshot', $currency)
            ->sum('outstanding_amount'), 2, '.', '');
    }

    private function makeReseller(string $name): User
    {
        return User::query()->create([
            'uuid' => UuidService::generate(),
            'name' => $name,
            'email' => Str::lower(Str::random(8)).'@example.test',
            'password' => Hash::make('password'),
            'user_type' => 'RESELLER',
            'status' => UserStatus::ACTIVE->value,
            'company_id' => $this->company->id,
        ]);
    }

    private function seedEarning(
        User $reseller,
        Market $market,
        Currency $currency,
        int $orderId,
        string $businessDate,
        string $gross,
        string $cod = '200.00',
        string $supplierCost = '0.00',
        string $service = '10.00',
        string $courier = '20.00',
        string $commission = '20.00',
    ): ResellerEarningObligation {
        Order::query()->create([
            'id' => $orderId,
            'uuid' => UuidService::generate(),
            'order_number' => 'ORD-'.$orderId,
            'reseller_id' => $reseller->id,
            'market_id' => $market->id,
            'currency_id' => $currency->id,
            'status' => 'DELIVERED',
        ]);

        $currencyCode = strtoupper((string) $currency->code);

        return ResellerEarningObligation::query()->create([
            'obligation_number' => 'REO-'.$orderId,
            'reseller_id' => $reseller->id,
            'reseller_company_id' => $reseller->company_id,
            'order_id' => $orderId,
            'market_id' => $market->id,
            'currency_id' => $currency->id,
            'currency_code_snapshot' => $currencyCode,
            'business_date' => $businessDate,
            'cod_amount_snapshot' => $cod,
            'supplier_cost_snapshot' => $supplierCost,
            'service_charge_snapshot' => $service,
            'courier_charge_snapshot' => $courier,
            'company_commission_snapshot' => $commission,
            'gross_reseller_profit' => $gross,
            'source_type' => ResellerEarningObligation::SOURCE_COURIER_RECEIPT_CONFIRMATION,
            'source_idempotency_key' => 'earning:order:'.$orderId,
            'recorded_by' => $this->actor->id,
        ]);
    }

    private function seedDebt(
        User $reseller,
        Market $market,
        Currency $currency,
        int $orderId,
        string $effectiveDate,
        string $amount,
    ): ResellerDebtObligation {
        if (! Order::query()->whereKey($orderId)->exists()) {
            Order::query()->create([
                'id' => $orderId,
                'uuid' => UuidService::generate(),
                'order_number' => 'RET-'.$orderId,
                'reseller_id' => $reseller->id,
                'market_id' => $market->id,
                'currency_id' => $currency->id,
                'status' => 'RETURNED',
            ]);
        }

        $currencyCode = strtoupper((string) $currency->code);

        return ResellerDebtObligation::query()->create([
            'obligation_number' => 'RDO-'.$orderId,
            'reseller_id' => $reseller->id,
            'reseller_company_id' => $reseller->company_id,
            'order_id' => $orderId,
            'market_id' => $market->id,
            'currency_id' => $currency->id,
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

    private function at(string $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date.' 12:00:00', 'Asia/Colombo');
    }

    private function money(mixed $value): string
    {
        return number_format((float) $value, 2, '.', '');
    }

    private function feeStatus(ResellerSettlementInvoice $invoice): string
    {
        $status = (string) $invoice->transfer_fee_status;

        return match ($status) {
            ResellerSettlementInvoice::TRANSFER_FEE_STATUS_APPLIED => 'applied',
            ResellerSettlementInvoice::TRANSFER_FEE_STATUS_NOT_CONFIGURED => 'not_configured',
            default => $status,
        };
    }
}

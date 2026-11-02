<?php

namespace Tests\Feature\Settlement;

use App\Models\User;
use App\Services\Settlement\AdminResellerDailySettlementGenerationService;
use App\Services\Settlement\AdminResellerPaymentBatchOutstandingSummaryService;
use App\Services\Settlement\AdminSettlementGenerationGate;
use Carbon\CarbonImmutable;
use Feeder\Core\Authorization\Services\PermissionService;
use Feeder\Core\Contracts\PermissionServiceInterface;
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
use Feeder\Core\Models\ResellerSettlementBatch;
use Feeder\Core\Models\ResellerSettlementDeductionLine;
use Feeder\Core\Models\ResellerSettlementInvoice;
use Feeder\Core\Models\ResellerSettlementInvoiceLine;
use Feeder\Core\Services\Settlement\ResellerSettlementBatchService;
use Feeder\Core\Services\Settlement\ResellerSettlementDailyBatchProcessor;
use Feeder\Core\Services\Settlement\ResellerSettlementGenerationService;
use Feeder\Core\Services\Settlement\ResellerSettlementTransferFeeSettingsService;
use Feeder\Core\Services\UuidService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Mockery;
use Tests\Support\UsesIsolatedSqliteResellerSettlementDatabase;
use Tests\TestCase;

/**
 * Plus and Minus reseller payment-batch generation on an isolated database.
 */
class AdminResellerPaymentBatchReportGenerationTest extends TestCase
{
    use UsesIsolatedSqliteResellerSettlementDatabase;

    /** @var list<string> */
    private array $allowedPermissions = [];

    private User $actor;

    private User $reseller;

    private Market $sriLanka;

    private Market $malaysia;

    private Currency $lkr;

    private Currency $myr;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpIsolatedSqliteResellerSettlementDatabase();
        config(['cache.default' => 'array']);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-25 08:00:00', 'UTC'));

        $this->lkr = Currency::query()->create(['code' => 'LKR']);
        $this->myr = Currency::query()->create(['code' => 'MYR']);
        $this->sriLanka = Market::query()->create([
            'code' => 'lk',
            'name' => 'Sri Lanka',
            'currency_id' => $this->lkr->id,
            'is_active' => true,
        ]);
        $this->malaysia = Market::query()->create([
            'code' => 'my',
            'name' => 'Malaysia',
            'currency_id' => $this->myr->id,
            'is_active' => true,
        ]);

        $company = Company::query()->create([
            'uuid' => UuidService::generate(),
            'name' => 'Report Reseller Co',
        ]);

        $this->actor = User::query()->create([
            'uuid' => UuidService::generate(),
            'name' => 'Settlement Actor',
            'email' => 'actor-'.Str::lower(Str::random(6)).'@example.test',
            'password' => Hash::make('password'),
            'user_type' => UserType::SUPER_ADMIN->value,
            'status' => UserStatus::ACTIVE->value,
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

        config(['feeder.settlement.scheduled_actor_user_id' => $this->actor->id]);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_plus_and_minus_eligibility_and_generation_stay_separate(): void
    {
        $lkrEarning = $this->seedEarning($this->sriLanka, $this->lkr, 3101, '2026-10-20', '100.00', '999.00');
        $myrEarning = $this->seedEarning($this->malaysia, $this->myr, 3102, '2026-10-21', '40.00', '15.00');
        $debt = $this->seedDebt($this->sriLanka, $this->lkr, 4101, '2026-10-18', '75.00');
        $futureDebt = $this->seedDebt($this->sriLanka, $this->lkr, 4102, '2026-10-26', '75.00');

        $summary = app(AdminResellerPaymentBatchOutstandingSummaryService::class)->summarize();

        $this->assertSame(2, $summary['plus']['eligible_record_count']);
        $this->assertSame(2, $summary['plus']['eligible_order_count']);
        $this->assertSame('100.00', $this->amountFor($summary['plus']['totals_by_currency'], 'LKR'));
        $this->assertSame(1, $summary['minus']['eligible_record_count']);
        $this->assertSame(1, $summary['minus']['eligible_order_count']);
        $this->assertSame('75.00', $this->amountFor($summary['minus']['totals_by_currency'], 'LKR'));
        $this->assertSame('0.00', $this->amountFor($summary['minus']['totals_by_currency'], 'MYR'));
        $this->assertNotContains('2026-10-26', $summary['minus']['business_dates']);

        $malaysiaPlus = collect($summary['plus']['totals_by_currency'])->firstWhere('currency', 'MYR');
        $this->assertSame('40.00', $malaysiaPlus['amount'] ?? null);

        $plus = app(ResellerSettlementDailyBatchProcessor::class)->process(
            $this->actor,
            null,
            null,
            ResellerSettlementBatch::GENERATION_SOURCE_MANUAL,
            ResellerSettlementBatch::REPORT_TYPE_PLUS,
        );

        $this->assertSame(0, $plus['failed_market_count']);
        $this->assertSame(0, ResellerSettlementDeductionLine::query()->count());
        $this->assertSame('75.00', number_format((float) $debt->fresh()->outstanding_amount, 2, '.', ''));
        $this->assertSame(2, ResellerDebtObligation::query()->count());

        $lkrInvoice = ResellerSettlementInvoice::query()
            ->where('currency_code_snapshot', 'LKR')
            ->firstOrFail();
        $this->assertSame('100.00', number_format((float) $lkrInvoice->gross_earnings_total, 2, '.', ''));
        $this->assertSame('0.00', number_format((float) $lkrInvoice->debt_deduction_total, 2, '.', ''));
        $this->assertSame('100.00', number_format((float) $lkrInvoice->net_payable, 2, '.', ''));
        $this->assertSame(ResellerSettlementInvoice::PAYMENT_STATUS_UNPAID, $lkrInvoice->payment_status);

        $line = ResellerSettlementInvoiceLine::query()
            ->where('earning_obligation_id', $lkrEarning->id)
            ->firstOrFail();
        $this->assertSame('999.00', number_format((float) $line->courier_charge_snapshot, 2, '.', ''));
        $this->assertSame('100.00', number_format((float) $line->gross_reseller_profit, 2, '.', ''));
        $this->assertSame(
            ResellerSettlementBatch::REPORT_TYPE_PLUS,
            ResellerSettlementBatch::query()->findOrFail($lkrInvoice->batch_id)->report_type,
        );

        $myrInvoice = ResellerSettlementInvoice::query()
            ->where('currency_code_snapshot', 'MYR')
            ->firstOrFail();
        $this->assertSame('40.00', number_format((float) $myrInvoice->gross_earnings_total, 2, '.', ''));
        $this->assertSame((int) $myrEarning->id, (int) $myrInvoice->earningLines()->value('earning_obligation_id'));

        $afterPlus = app(AdminResellerPaymentBatchOutstandingSummaryService::class)->summarize();
        $this->assertSame(0, $afterPlus['plus']['eligible_record_count']);
        $this->assertSame(1, $afterPlus['minus']['eligible_record_count']);

        $minus = app(ResellerSettlementDailyBatchProcessor::class)->process(
            $this->actor,
            null,
            null,
            ResellerSettlementBatch::GENERATION_SOURCE_MANUAL,
            ResellerSettlementBatch::REPORT_TYPE_MINUS,
        );

        $this->assertSame(0, $minus['failed_market_count']);
        $this->assertSame(1, ResellerSettlementDeductionLine::query()->count());
        $this->assertSame(2, ResellerSettlementInvoice::query()->count());
        $this->assertSame('75.00', number_format((float) $debt->fresh()->outstanding_amount, 2, '.', ''));
        $this->assertSame('75.00', number_format((float) $futureDebt->fresh()->outstanding_amount, 2, '.', ''));
        $this->assertSame(2, ResellerDebtObligation::query()->count());

        $deduction = ResellerSettlementDeductionLine::query()->firstOrFail();
        $this->assertSame((int) $debt->id, (int) $deduction->debt_obligation_id);
        $minusBatch = ResellerSettlementBatch::query()->findOrFail($deduction->batch_id);
        $this->assertSame(ResellerSettlementBatch::REPORT_TYPE_MINUS, $minusBatch->report_type);
        $this->assertSame(0, $minusBatch->invoices()->count());
        $this->assertSame(0, ResellerSettlementDeductionLine::query()->where('batch_id', $lkrInvoice->batch_id)->count());

        $repeat = app(ResellerSettlementDailyBatchProcessor::class)->process(
            $this->actor,
            null,
            null,
            ResellerSettlementBatch::GENERATION_SOURCE_MANUAL,
            null,
        );

        $this->assertSame(0, $repeat['failed_market_count']);
        $this->assertSame(2, ResellerSettlementInvoiceLine::query()->count());
        $this->assertSame(1, ResellerSettlementDeductionLine::query()->count());
        $this->assertSame(
            2,
            ResellerSettlementBatch::query()->where('report_type', ResellerSettlementBatch::REPORT_TYPE_PLUS)->count(),
        );
        $this->assertSame(
            1,
            ResellerSettlementBatch::query()->where('report_type', ResellerSettlementBatch::REPORT_TYPE_MINUS)->count(),
        );
    }

    public function test_plus_generation_still_applies_the_transfer_fee_without_netting_debt(): void
    {
        app(ResellerSettlementTransferFeeSettingsService::class)->seedApprovedDefaults();
        $this->seedEarning($this->sriLanka, $this->lkr, 3201, '2026-10-20', '100.00', '20.00');
        $debt = $this->seedDebt($this->sriLanka, $this->lkr, 4201, '2026-10-18', '75.00');

        app(ResellerSettlementDailyBatchProcessor::class)->process(
            $this->actor,
            null,
            [(int) $this->sriLanka->id],
            ResellerSettlementBatch::GENERATION_SOURCE_MANUAL,
            ResellerSettlementBatch::REPORT_TYPE_PLUS,
        );

        $invoice = ResellerSettlementInvoice::query()->firstOrFail();
        $this->assertSame('100.00', number_format((float) $invoice->gross_earnings_total, 2, '.', ''));
        $this->assertSame('30.00', number_format((float) $invoice->transfer_fee_amount, 2, '.', ''));
        $this->assertSame('0.00', number_format((float) $invoice->debt_deduction_total, 2, '.', ''));
        $this->assertSame('70.00', number_format((float) $invoice->net_payable, 2, '.', ''));
        $this->assertSame('75.00', number_format((float) $debt->fresh()->outstanding_amount, 2, '.', ''));
        $this->assertSame(0, $invoice->debtAllocations()->count());
    }

    public function test_combined_batch_generation_still_allocates_debt(): void
    {
        $this->seedEarning($this->sriLanka, $this->lkr, 3301, '2026-10-20', '100.00', '20.00');
        $debt = $this->seedDebt($this->sriLanka, $this->lkr, 4301, '2026-10-01', '75.00');

        $batch = app(ResellerSettlementBatchService::class)->createOrGetDailyBatch(
            $this->sriLanka,
            $this->actor,
            CarbonImmutable::parse('2026-10-20 12:00:00', 'Asia/Colombo'),
        );
        $result = app(ResellerSettlementGenerationService::class)->generate($batch);

        $this->assertSame(ResellerSettlementBatch::REPORT_TYPE_COMBINED, $batch->fresh()->report_type);
        $this->assertSame('75.00', $result['debt_deduction_total']);
        $this->assertSame('0.00', number_format((float) $debt->fresh()->outstanding_amount, 2, '.', ''));
    }

    public function test_manual_generation_does_not_require_a_date_and_refreshes_history(): void
    {
        $this->allowPermissions([
            'settlements.resellers.view',
            'settlements.resellers.generate',
            'dashboard.view',
        ]);
        $earning = $this->seedEarning($this->sriLanka, $this->lkr, 3401, '2026-10-20', '80.00', '20.00');
        $this->seedDebt($this->sriLanka, $this->lkr, 4401, '2026-10-18', '75.00');

        $this->actingAs($this->actor)
            ->get(route('settlements.resellers.batches'))
            ->assertOk()
            ->assertSee('id="resellerPlusReportSummary"', false)
            ->assertSee('id="resellerMinusReportSummary"', false)
            ->assertSee('Generate Plus Report')
            ->assertSee('Generate Minus Report')
            ->assertSee('LKR 80.00')
            ->assertSee('LKR 75.00')
            ->assertDontSee('Settlement business date')
            ->assertDontSee('id="settlementGenerationDate"', false);

        $this->actingAs($this->actor)
            ->post(route('settlements.resellers.batches.generate-plus'), [
                'confirm_generate' => '1',
            ])
            ->assertRedirect(route('settlements.resellers.batches'))
            ->assertSessionHas('success');

        $plusBatch = ResellerSettlementBatch::query()
            ->where('report_type', ResellerSettlementBatch::REPORT_TYPE_PLUS)
            ->firstOrFail();
        $this->assertSame(0, ResellerSettlementDeductionLine::query()->count());
        $this->assertSame(1, ResellerSettlementInvoiceLine::query()->where('earning_obligation_id', $earning->id)->count());

        $this->actingAs($this->actor)
            ->post(route('settlements.resellers.batches.generate-minus'), [
                'confirm_generate' => '1',
            ])
            ->assertRedirect(route('settlements.resellers.batches'))
            ->assertSessionHas('success');

        $minusBatch = ResellerSettlementBatch::query()
            ->where('report_type', ResellerSettlementBatch::REPORT_TYPE_MINUS)
            ->firstOrFail();

        $this->actingAs($this->actor)
            ->get(route('settlements.resellers.batches'))
            ->assertOk()
            ->assertSee('Plus Report')
            ->assertSee('Minus Report')
            ->assertSee($plusBatch->batch_number)
            ->assertSee($minusBatch->batch_number)
            ->assertSee('No eligible reseller earnings are waiting')
            ->assertSee('No eligible reseller deductions are waiting');

        $this->actingAs($this->actor)
            ->get(route('settlements.resellers.batches.show', $plusBatch))
            ->assertOk()
            ->assertSee('Plus Report')
            ->assertSee('RSI-', false)
            ->assertDontSee('RDO-4401');

        $this->actingAs($this->actor)
            ->get(route('settlements.resellers.batches.show', $minusBatch))
            ->assertOk()
            ->assertSee('Minus Report')
            ->assertSee('RDO-4401')
            ->assertSee('not a payment')
            ->assertDontSee($plusBatch->invoices()->value('invoice_number'));
    }

    public function test_generate_permission_is_required_and_repeated_requests_do_not_duplicate(): void
    {
        $this->allowPermissions(['settlements.resellers.view', 'dashboard.view']);
        $this->seedEarning($this->sriLanka, $this->lkr, 3501, '2026-10-20', '80.00', '20.00');

        $this->actingAs($this->actor)
            ->post(route('settlements.resellers.batches.generate-plus'), [
                'confirm_generate' => '1',
            ])
            ->assertForbidden();
        $this->actingAs($this->actor)
            ->post(route('settlements.resellers.batches.generate-minus'), [
                'confirm_generate' => '1',
            ])
            ->assertForbidden();
        $this->assertSame(0, ResellerSettlementBatch::query()->count());

        $this->allowPermissions([
            'settlements.resellers.view',
            'settlements.resellers.generate',
            'dashboard.view',
        ]);

        $this->actingAs($this->actor)
            ->post(route('settlements.resellers.batches.generate-plus'), [
                'confirm_generate' => '1',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->actingAs($this->actor)
            ->post(route('settlements.resellers.batches.generate-plus'), [
                'confirm_generate' => '1',
            ])
            ->assertRedirect()
            ->assertSessionHas('warning');

        $this->assertSame(1, ResellerSettlementInvoiceLine::query()->count());
        $this->assertSame(1, ResellerSettlementBatch::query()->where('report_type', ResellerSettlementBatch::REPORT_TYPE_PLUS)->count());
    }

    public function test_scheduled_command_generates_both_reports_and_is_registered_once(): void
    {
        $events = collect(app(Schedule::class)->events())->filter(
            static fn ($event): bool => str_contains(
                (string) ($event->command ?? ''),
                'settlement:process-daily-reseller-batches',
            ),
        );

        $this->assertCount(1, $events);
        $this->assertSame('Asia/Colombo', (string) $events->first()->timezone);

        $this->seedEarning($this->sriLanka, $this->lkr, 3601, '2026-10-20', '55.00', '20.00');
        $this->seedDebt($this->sriLanka, $this->lkr, 4601, '2026-10-18', '75.00');

        $exit = Artisan::call('settlement:process-daily-reseller-batches');

        $this->assertSame(0, $exit);
        $this->assertSame(
            1,
            ResellerSettlementBatch::query()
                ->where('report_type', ResellerSettlementBatch::REPORT_TYPE_PLUS)
                ->where('generation_source', ResellerSettlementBatch::GENERATION_SOURCE_SCHEDULED)
                ->count(),
        );
        $this->assertSame(
            1,
            ResellerSettlementBatch::query()
                ->where('report_type', ResellerSettlementBatch::REPORT_TYPE_MINUS)
                ->where('generation_source', ResellerSettlementBatch::GENERATION_SOURCE_SCHEDULED)
                ->count(),
        );

        $second = Artisan::call('settlement:process-daily-reseller-batches');
        $this->assertSame(0, $second);
        $this->assertSame(1, ResellerSettlementInvoiceLine::query()->count());
        $this->assertSame(1, ResellerSettlementDeductionLine::query()->count());
    }

    public function test_plus_failure_does_not_mark_minus_generation_successful(): void
    {
        $first = $this->seedEarning($this->sriLanka, $this->lkr, 3701, '2026-10-20', '40.00', '20.00');
        app(ResellerSettlementDailyBatchProcessor::class)->process(
            $this->actor,
            null,
            [(int) $this->sriLanka->id],
            ResellerSettlementBatch::GENERATION_SOURCE_MANUAL,
            ResellerSettlementBatch::REPORT_TYPE_PLUS,
        );
        $invoice = ResellerSettlementInvoice::query()->firstOrFail();
        $invoice->forceFill(['amount_paid' => '10.00'])->save();
        $second = $this->seedEarning($this->sriLanka, $this->lkr, 3702, '2026-10-20', '15.00', '20.00');
        $debt = $this->seedDebt($this->sriLanka, $this->lkr, 4701, '2026-10-18', '75.00');

        $summary = app(ResellerSettlementDailyBatchProcessor::class)->process($this->actor);

        $plusResults = collect($summary['markets'])->where('report_type', ResellerSettlementBatch::REPORT_TYPE_PLUS);
        $minusResults = collect($summary['markets'])->where('report_type', ResellerSettlementBatch::REPORT_TYPE_MINUS);

        $this->assertTrue($plusResults->contains(fn (array $row): bool => ($row['status'] ?? '') === 'failed'));
        $this->assertTrue($minusResults->contains(
            fn (array $row): bool => ($row['status'] ?? '') === 'success' && (int) ($row['deduction_line_count'] ?? 0) === 1,
        ));
        $this->assertGreaterThan(0, $summary['failed_market_count']);
        $this->assertNull(ResellerSettlementInvoiceLine::query()->where('earning_obligation_id', $second->id)->first());
        $this->assertNotNull(ResellerSettlementInvoiceLine::query()->where('earning_obligation_id', $first->id)->first());
        $this->assertSame('75.00', number_format((float) $debt->fresh()->outstanding_amount, 2, '.', ''));
        $this->assertSame(1, ResellerSettlementDeductionLine::query()->count());
    }

    public function test_manual_generation_does_not_start_when_the_schedule_lock_is_held(): void
    {
        $service = app(AdminResellerDailySettlementGenerationService::class);
        $lock = Cache::lock($service->lockName(), 60);
        $this->assertTrue($lock->get());
        Cache::put($service->lockName().':owner-meta', [
            'owner' => $lock->owner(),
            'pid' => getmypid(),
            'started_at' => gmdate('c'),
        ], 60);

        try {
            $result = $service->generateReport($this->actor, ResellerSettlementBatch::REPORT_TYPE_PLUS);
        } finally {
            $lock->release();
            Cache::forget($service->lockName().':owner-meta');
        }

        $this->assertSame('busy', $result['outcome']);
        $this->assertStringContainsString('already running', $result['message']);
        $this->assertSame(0, ResellerSettlementBatch::query()->count());
    }

    /**
     * @param  list<array{currency: string, amount: string}>  $totals
     */
    private function amountFor(array $totals, string $currency): string
    {
        foreach ($totals as $total) {
            if ($total['currency'] === $currency) {
                return $total['amount'];
            }
        }

        return 'missing';
    }

    private function seedEarning(
        Market $market,
        Currency $currency,
        int $orderId,
        string $businessDate,
        string $gross,
        string $courierCharge,
    ): ResellerEarningObligation {
        Order::query()->create([
            'id' => $orderId,
            'uuid' => UuidService::generate(),
            'order_number' => 'ORD-'.$orderId,
            'reseller_id' => $this->reseller->id,
            'market_id' => $market->id,
            'currency_id' => $currency->id,
            'status' => 'DELIVERED',
        ]);

        return ResellerEarningObligation::query()->create([
            'uuid' => UuidService::generate(),
            'obligation_number' => 'REO-'.$orderId,
            'reseller_id' => $this->reseller->id,
            'reseller_company_id' => $this->reseller->company_id,
            'order_id' => $orderId,
            'market_id' => $market->id,
            'currency_id' => $currency->id,
            'currency_code_snapshot' => strtoupper((string) $currency->code),
            'business_date' => $businessDate,
            'cod_amount_snapshot' => '500.00',
            'supplier_cost_snapshot' => '200.00',
            'service_charge_snapshot' => '10.00',
            'courier_charge_snapshot' => $courierCharge,
            'company_commission_snapshot' => '20.00',
            'gross_reseller_profit' => $gross,
            'source_type' => ResellerEarningObligation::SOURCE_COURIER_RECEIPT_CONFIRMATION,
            'source_idempotency_key' => 'earning:order:'.$orderId,
            'recorded_by' => $this->actor->id,
        ]);
    }

    private function seedDebt(
        Market $market,
        Currency $currency,
        int $orderId,
        string $effectiveDate,
        string $amount,
    ): ResellerDebtObligation {
        Order::query()->create([
            'id' => $orderId,
            'uuid' => UuidService::generate(),
            'order_number' => 'RET-'.$orderId,
            'reseller_id' => $this->reseller->id,
            'market_id' => $market->id,
            'currency_id' => $currency->id,
            'status' => 'RETURNED',
        ]);

        return ResellerDebtObligation::query()->create([
            'uuid' => UuidService::generate(),
            'obligation_number' => 'RDO-'.$orderId,
            'reseller_id' => $this->reseller->id,
            'reseller_company_id' => $this->reseller->company_id,
            'order_id' => $orderId,
            'market_id' => $market->id,
            'currency_id' => $currency->id,
            'currency_code_snapshot' => strtoupper((string) $currency->code),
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

    /**
     * @param  list<string>  $permissions
     */
    private function allowPermissions(array $permissions): void
    {
        $this->allowedPermissions = $permissions;

        $mock = Mockery::mock(PermissionService::class);
        $mock->shouldReceive('hasPermission')
            ->andReturnUsing(fn ($user, string $permission): bool => in_array($permission, $this->allowedPermissions, true));
        $this->app->instance(PermissionService::class, $mock);
        $this->app->instance(PermissionServiceInterface::class, $mock);
    }
}

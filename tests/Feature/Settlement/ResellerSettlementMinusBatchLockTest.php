<?php

namespace Tests\Feature\Settlement;

use App\Services\Settlement\AdminResellerSettlementMutationService;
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
use Feeder\Core\Models\ResellerSettlementBatch;
use Feeder\Core\Models\ResellerSettlementDeductionLine;
use Feeder\Core\Models\ResellerSettlementReviewItem;
use Feeder\Core\Models\User;
use Feeder\Core\Services\Settlement\ResellerSettlementBatchService;
use Feeder\Core\Services\Settlement\ResellerSettlementDeductionReportGenerationService;
use Feeder\Core\Services\Settlement\ResellerSettlementGenerationService;
use Feeder\Core\Services\Settlement\ResellerSettlementLockService;
use Feeder\Core\Services\UuidService;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Support\UsesIsolatedSqliteResellerSettlementDatabase;
use Tests\TestCase;

/**
 * Minus Report batches lock via deduction-line membership, not invoices.
 */
class ResellerSettlementMinusBatchLockTest extends TestCase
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
            'name' => 'Minus Lock Reseller Co',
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

    public function test_populated_minus_batch_locks_via_deduction_line_membership(): void
    {
        $debt = $this->seedDebt(9101, '2026-10-20', '75.00');
        $batch = $this->createMinusBatch('2026-10-20');
        $generated = app(ResellerSettlementDeductionReportGenerationService::class)->generate($batch);

        $this->assertSame(1, $generated['deduction_line_count']);
        $this->assertSame(0, $generated['invoice_count']);
        $this->assertSame(0, $generated['review_item_count']);
        $this->assertSame(1, ResellerSettlementDeductionLine::query()->where('batch_id', $batch->id)->count());
        $this->assertSame(0, $batch->fresh()->invoices()->count());
        $this->assertSame(0, $batch->fresh()->reviewItems()->count());
        $this->assertSame('75.00', number_format((float) $debt->fresh()->outstanding_amount, 2, '.', ''));

        $locked = app(ResellerSettlementLockService::class)->lock($batch->fresh(), $this->actor);

        $this->assertSame(ResellerSettlementBatch::STATUS_LOCKED, $locked->status);
        $this->assertSame((int) $this->actor->id, (int) $locked->locked_by);
        $this->assertNotNull($locked->locked_at);
        $this->assertSame(1, $locked->deductionLines->count());
        $this->assertSame((int) $debt->id, (int) $locked->deductionLines->first()->debt_obligation_id);
        $this->assertSame('75.00', number_format((float) $debt->fresh()->outstanding_amount, 2, '.', ''));
        $this->assertSame(0, $locked->invoices->count());
        $this->assertSame(0, ResellerSettlementReviewItem::query()->where('batch_id', $batch->id)->count());
    }

    public function test_review_item_only_plus_batch_remains_lockable(): void
    {
        $this->seedEarning(9201, '2026-10-20', '-15.00');
        $batch = $this->createCombinedBatch('2026-10-20');
        $generated = app(ResellerSettlementGenerationService::class)->generate($batch);

        $this->assertSame(0, $generated['invoice_count']);
        $this->assertSame(1, $generated['review_item_count']);
        $this->assertSame(1, ResellerSettlementReviewItem::query()->where('batch_id', $batch->id)->count());
        $this->assertSame(0, $batch->fresh()->invoices()->count());

        $locked = app(ResellerSettlementLockService::class)->lock($batch->fresh(), $this->actor);

        $this->assertSame(ResellerSettlementBatch::STATUS_LOCKED, $locked->status);
        $this->assertSame(1, $locked->reviewItems->count());
        $this->assertSame(0, $locked->invoices->count());
    }

    public function test_empty_open_batch_lock_is_rejected_with_admin_facing_message(): void
    {
        $batch = $this->createMinusBatch('2026-10-21');

        $this->assertSame(0, $batch->invoices()->count());
        $this->assertSame(0, $batch->reviewItems()->count());
        $this->assertSame(0, $batch->deductionLines()->count());

        try {
            app(ResellerSettlementLockService::class)->lock($batch->fresh(), $this->actor);
            $this->fail('Empty reseller settlement batches must not lock.');
        } catch (ResellerSettlementException $exception) {
            $this->assertSame('RESELLER_SETTLEMENT_BATCH_EMPTY', $exception->errorCode);
            $this->assertStringContainsString('Minus Report deduction lines', $exception->getMessage());
            $this->assertSame(0, (int) ($exception->details['deduction_line_count'] ?? -1));
        }

        $result = app(AdminResellerSettlementMutationService::class)->lockBatch($batch->fresh(), $this->actor);

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('Empty batches stay OPEN', $result['message']);
        $this->assertSame(ResellerSettlementBatch::STATUS_OPEN, $result['batch']->fresh()->status);
        $this->assertNull($result['batch']->fresh()->locked_at);
    }

    public function test_minus_lock_does_not_reduce_debt_or_create_invoices(): void
    {
        $debt = $this->seedDebt(9301, '2026-10-22', '40.00');
        $batch = $this->createMinusBatch('2026-10-22');
        app(ResellerSettlementDeductionReportGenerationService::class)->generate($batch);

        app(ResellerSettlementLockService::class)->lock($batch->fresh(), $this->actor);

        $this->assertSame('40.00', number_format((float) $debt->fresh()->outstanding_amount, 2, '.', ''));
        $this->assertSame(0, $batch->fresh()->invoices()->count());
        $this->assertSame(1, ResellerSettlementDeductionLine::query()->where('batch_id', $batch->id)->count());
        $this->assertSame(ResellerSettlementBatch::STATUS_LOCKED, $batch->fresh()->status);
    }

    public function test_minus_deduction_line_links_reseller_order_and_rejects_duplicate_debt_membership(): void
    {
        $debt = $this->seedDebt(9401, '2026-10-23', '15.00');
        $batch = $this->createMinusBatch('2026-10-23');
        app(ResellerSettlementDeductionReportGenerationService::class)->generate($batch);

        $line = ResellerSettlementDeductionLine::query()->where('batch_id', $batch->id)->firstOrFail();
        $this->assertSame((int) $this->reseller->id, (int) $line->reseller_id);
        $this->assertSame((int) $debt->id, (int) $line->debt_obligation_id);
        $this->assertSame((int) $debt->order_id, (int) $line->order_id);
        $this->assertSame(9401, (int) $line->order_id);
        $this->assertSame((int) $debt->reseller_id, (int) $line->reseller_id);
        $this->assertSame('LKR', (string) $line->currency_code_snapshot);

        $second = $this->createMinusBatch('2026-10-24');
        $repeat = app(ResellerSettlementDeductionReportGenerationService::class)->generate($second);

        $this->assertSame(0, $repeat['deduction_line_count']);
        $this->assertSame(1, ResellerSettlementDeductionLine::query()->where('debt_obligation_id', $debt->id)->count());
        $this->assertSame(0, $second->fresh()->deductionLines()->count());
        $this->assertSame(0, $batch->fresh()->invoices()->count());
        $this->assertSame('15.00', number_format((float) $debt->fresh()->outstanding_amount, 2, '.', ''));
    }

    private function createMinusBatch(string $date): ResellerSettlementBatch
    {
        return app(ResellerSettlementBatchService::class)->createOrGetDailyBatch(
            $this->market,
            $this->actor,
            CarbonImmutable::parse($date.' 12:00:00', 'Asia/Colombo'),
            ResellerSettlementBatch::GENERATION_SOURCE_MANUAL,
            ResellerSettlementBatch::REPORT_TYPE_MINUS,
        );
    }

    private function createCombinedBatch(string $date): ResellerSettlementBatch
    {
        return app(ResellerSettlementBatchService::class)->createOrGetDailyBatch(
            $this->market,
            $this->actor,
            CarbonImmutable::parse($date.' 12:00:00', 'Asia/Colombo'),
            ResellerSettlementBatch::GENERATION_SOURCE_MANUAL,
            ResellerSettlementBatch::REPORT_TYPE_COMBINED,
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
            'cod_amount_snapshot' => '100.00',
            'supplier_cost_snapshot' => '40.00',
            'service_charge_snapshot' => '5.00',
            'courier_charge_snapshot' => '10.00',
            'company_commission_snapshot' => '5.00',
            'gross_reseller_profit' => $gross,
            'source_type' => ResellerEarningObligation::SOURCE_COURIER_RECEIPT_CONFIRMATION,
            'source_idempotency_key' => 'earning:order:'.$orderId,
            'recorded_by' => $this->actor->id,
        ]);
    }

    private function seedDebt(int $orderId, string $effectiveDate, string $amount): ResellerDebtObligation
    {
        Order::query()->create([
            'id' => $orderId,
            'uuid' => UuidService::generate(),
            'order_number' => 'RET-'.$orderId,
            'reseller_id' => $this->reseller->id,
            'market_id' => $this->market->id,
            'currency_id' => $this->currency->id,
            'status' => 'RETURNED',
        ]);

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

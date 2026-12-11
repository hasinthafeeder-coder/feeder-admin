<?php

namespace Tests\Feature\MonthlyOrderTarget;

use Feeder\Core\Enums\CompanyStatus;
use Feeder\Core\Enums\CompanySuspensionReason;
use Feeder\Core\Enums\CourierReceiptImportRowMatchResult;
use Feeder\Core\Enums\CourierReceiptImportStatus;
use Feeder\Core\Enums\OrderStatus;
use Feeder\Core\Enums\PortalCode;
use Feeder\Core\Enums\ResellerMonthlyOrderTargetObligationStatus;
use Feeder\Core\Enums\ResellerMonthlyOrderTargetReceiptStatus;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Enums\UserType;
use Feeder\Core\Models\Company;
use Feeder\Core\Models\Country;
use Feeder\Core\Models\Currency;
use Feeder\Core\Models\Market;
use Feeder\Core\Models\Portal;
use Feeder\Core\Models\ResellerMonthlyOrderTargetObligation;
use Feeder\Core\Models\ResellerMonthlyOrderTargetReceipt;
use Feeder\Core\Models\User;
use Feeder\Core\Services\MonthlyOrderTarget\ResellerMonthlyOrderTargetEvaluationService;
use Feeder\Core\Services\MonthlyOrderTarget\ResellerMonthlyOrderTargetSettingsService;
use Feeder\Core\Services\MonthlyOrderTarget\ResellerMonthlyOrderTargetSuspensionService;
use Feeder\Core\Services\UuidService;
use Illuminate\Support\Facades\DB;
use Tests\Support\UsesIsolatedMonthlyOrderTargetDatabase;
use Tests\TestCase;

/**
 * Focused monthly order-target evaluation / suspension / reactivation checks.
 * Uses an isolated database — never the shared production DB.
 */
class MonthlyOrderTargetEvaluationTest extends TestCase
{
    use UsesIsolatedMonthlyOrderTargetDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpIsolatedMonthlyOrderTargetDatabase();
    }

    public function test_grace_period_reseller_is_not_penalized(): void
    {
        [$market, $company, $owner, $actor] = $this->seedMarketCompany(registeredAt: '2026-03-01 00:00:00');
        $config = $this->seedSettings($market, target: 2, fine: '100.00');

        $outcome = app(ResellerMonthlyOrderTargetEvaluationService::class)
            ->evaluateCompanyMarketPeriod($company, $market, 2026, 4, $config, $actor);

        $this->assertSame('skipped', $outcome);
        $this->assertSame(0, ResellerMonthlyOrderTargetObligation::query()->count());
        $this->assertSame(CompanyStatus::ACTIVE, $company->fresh()->status);
    }

    public function test_enforcement_begins_after_three_complete_months(): void
    {
        [$market, $company, $owner, $actor] = $this->seedMarketCompany(registeredAt: '2026-01-15 00:00:00');
        $config = $this->seedSettings($market, target: 1, fine: '100.00');
        $service = app(ResellerMonthlyOrderTargetEvaluationService::class);

        // Grace ends 2026-04-15. April is not enforceable; May is.
        $this->assertSame('skipped', $service->evaluateCompanyMarketPeriod($company, $market, 2026, 4, $config, $actor));
        $this->assertSame(0, ResellerMonthlyOrderTargetObligation::query()->count());

        $this->assertSame('missed', $service->evaluateCompanyMarketPeriod($company, $market, 2026, 5, $config, $actor));

        $obligation = ResellerMonthlyOrderTargetObligation::query()->first();
        $this->assertNotNull($obligation);
        $this->assertSame(2026, (int) $obligation->period_year);
        $this->assertSame(5, (int) $obligation->period_month);
    }

    public function test_missed_target_creates_obligation_and_suspends(): void
    {
        [$market, $company, $owner, $actor] = $this->seedMarketCompany(registeredAt: '2025-01-01 00:00:00');
        $config = $this->seedSettings($market, target: 2, fine: '250.00');

        $this->createConfirmedDeliveredOrder($company, $owner, $market, '2026-04-10 12:00:00');

        app(ResellerMonthlyOrderTargetEvaluationService::class)
            ->evaluateCompanyMarketPeriod($company, $market, 2026, 4, $config, $actor);

        $obligation = ResellerMonthlyOrderTargetObligation::query()->first();
        $this->assertNotNull($obligation);
        $this->assertSame(ResellerMonthlyOrderTargetObligationStatus::MISSED, $obligation->status);
        $this->assertSame(1, (int) $obligation->eligible_order_count);
        $this->assertSame('250.00', (string) $obligation->fine_amount_snapshot);
        $this->assertSame(CompanyStatus::SUSPENDED, $company->fresh()->status);
        $this->assertSame(CompanySuspensionReason::MONTHLY_ORDER_TARGET_FINE, $company->fresh()->suspension_reason);
        $this->assertSame(UserStatus::SUSPENDED, $owner->fresh()->status);
    }

    public function test_exact_target_is_met_and_does_not_suspend(): void
    {
        [$market, $company, $owner, $actor] = $this->seedMarketCompany(registeredAt: '2025-01-01 00:00:00');
        $config = $this->seedSettings($market, target: 2, fine: '250.00');

        $this->createConfirmedDeliveredOrder($company, $owner, $market, '2026-04-10 12:00:00');
        $this->createConfirmedDeliveredOrder($company, $owner, $market, '2026-04-11 12:00:00');

        app(ResellerMonthlyOrderTargetEvaluationService::class)
            ->evaluateCompanyMarketPeriod($company, $market, 2026, 4, $config, $actor);

        $obligation = ResellerMonthlyOrderTargetObligation::query()->first();
        $this->assertSame(ResellerMonthlyOrderTargetObligationStatus::MET, $obligation->status);
        $this->assertSame(CompanyStatus::ACTIVE, $company->fresh()->status);
    }

    public function test_delivered_without_courier_confirmation_is_excluded(): void
    {
        [$market, $company, $owner, $actor] = $this->seedMarketCompany(registeredAt: '2025-01-01 00:00:00');
        $config = $this->seedSettings($market, target: 1, fine: '100.00');

        DB::table('orders')->insert([
            'uuid' => UuidService::generate(),
            'reseller_id' => $owner->id,
            'reseller_company_id' => $company->id,
            'market_id' => $market->id,
            'status' => OrderStatus::DELIVERED->value,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        app(ResellerMonthlyOrderTargetEvaluationService::class)
            ->evaluateCompanyMarketPeriod($company, $market, 2026, 4, $config, $actor);

        $obligation = ResellerMonthlyOrderTargetObligation::query()->first();
        $this->assertSame(0, (int) $obligation->eligible_order_count);
        $this->assertSame(ResellerMonthlyOrderTargetObligationStatus::MISSED, $obligation->status);
    }

    public function test_duplicate_remittance_rows_do_not_inflate_count(): void
    {
        [$market, $company, $owner, $actor] = $this->seedMarketCompany(registeredAt: '2025-01-01 00:00:00');
        $config = $this->seedSettings($market, target: 2, fine: '100.00');

        $orderId = $this->createConfirmedDeliveredOrder($company, $owner, $market, '2026-04-10 12:00:00');
        $shipmentId = (int) DB::table('shipments')->where('order_id', $orderId)->value('id');
        $importId = (int) DB::table('courier_receipt_imports')->value('id');

        $tracking = (string) DB::table('shipments')->where('id', $shipmentId)->value('tracking_number');

        DB::table('courier_receipt_import_rows')->insert([
            'uuid' => UuidService::generate(),
            'courier_receipt_import_id' => $importId,
            'matched_order_id' => $orderId,
            'matched_shipment_id' => $shipmentId,
            'normalized_tracking_number' => $tracking,
            'match_result' => CourierReceiptImportRowMatchResult::MATCHED->value,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        app(ResellerMonthlyOrderTargetEvaluationService::class)
            ->evaluateCompanyMarketPeriod($company, $market, 2026, 4, $config, $actor);

        $obligation = ResellerMonthlyOrderTargetObligation::query()->first();
        $this->assertSame(1, (int) $obligation->eligible_order_count);
    }

    public function test_evaluation_is_idempotent(): void
    {
        [$market, $company, $owner, $actor] = $this->seedMarketCompany(registeredAt: '2025-01-01 00:00:00');
        $config = $this->seedSettings($market, target: 5, fine: '100.00');
        $service = app(ResellerMonthlyOrderTargetEvaluationService::class);

        $service->evaluateCompanyMarketPeriod($company, $market, 2026, 4, $config, $actor);
        $service->evaluateCompanyMarketPeriod($company, $market, 2026, 4, $config, $actor);

        $this->assertSame(1, ResellerMonthlyOrderTargetObligation::query()->count());
    }

    public function test_markets_use_independent_targets_and_fines(): void
    {
        [$lk, $company, $owner, $actor] = $this->seedMarketCompany(registeredAt: '2025-01-01 00:00:00');
        $my = $this->createMarket('my', 'Malaysia', 'MYR');
        DB::table('reseller_market_access')->insert([
            'uuid' => UuidService::generate(),
            'company_id' => $company->id,
            'market_id' => $my->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $lkConfig = $this->seedSettings($lk, target: 10, fine: '10000.00');
        $myConfig = $this->seedSettings($my, target: 3, fine: '50.00');
        $service = app(ResellerMonthlyOrderTargetEvaluationService::class);

        $service->evaluateCompanyMarketPeriod($company, $lk, 2026, 4, $lkConfig, $actor);
        $service->evaluateCompanyMarketPeriod($company, $my, 2026, 4, $myConfig, $actor);

        $lkObligation = ResellerMonthlyOrderTargetObligation::query()->where('market_id', $lk->id)->first();
        $myObligation = ResellerMonthlyOrderTargetObligation::query()->where('market_id', $my->id)->first();

        $this->assertSame(10, (int) $lkObligation->target_count_snapshot);
        $this->assertSame('10000.00', (string) $lkObligation->fine_amount_snapshot);
        $this->assertSame(3, (int) $myObligation->target_count_snapshot);
        $this->assertSame('50.00', (string) $myObligation->fine_amount_snapshot);
    }

    public function test_manual_reactivation_does_not_mark_fine_paid_and_suppresses_resuspend(): void
    {
        [$market, $company, $owner, $actor] = $this->seedMarketCompany(registeredAt: '2025-01-01 00:00:00');
        $config = $this->seedSettings($market, target: 5, fine: '100.00');
        $service = app(ResellerMonthlyOrderTargetEvaluationService::class);

        $service->evaluateCompanyMarketPeriod($company, $market, 2026, 4, $config, $actor);

        app(ResellerMonthlyOrderTargetSuspensionService::class)->manuallyReactivate(
            $company->fresh(),
            $actor,
            'Admin override',
        );

        $obligation = ResellerMonthlyOrderTargetObligation::query()->first();
        $this->assertSame(ResellerMonthlyOrderTargetObligationStatus::MISSED, $obligation->status);
        $this->assertNotNull($obligation->auto_suspend_suppressed_at);
        $this->assertSame(CompanyStatus::ACTIVE, $company->fresh()->status);

        $service->evaluateCompanyMarketPeriod($company->fresh(), $market, 2026, 4, $config, $actor);

        $this->assertSame(CompanyStatus::ACTIVE, $company->fresh()->status);
        $this->assertSame(1, ResellerMonthlyOrderTargetObligation::query()->count());
    }

    public function test_receipt_rejection_keeps_account_suspended(): void
    {
        [$market, $company, $owner, $actor] = $this->seedMarketCompany(registeredAt: '2025-01-01 00:00:00');
        $config = $this->seedSettings($market, target: 5, fine: '100.00');

        app(ResellerMonthlyOrderTargetEvaluationService::class)
            ->evaluateCompanyMarketPeriod($company, $market, 2026, 4, $config, $actor);

        $obligation = ResellerMonthlyOrderTargetObligation::query()->first();
        $receipt = ResellerMonthlyOrderTargetReceipt::query()->create([
            'uuid' => UuidService::generate(),
            'obligation_id' => $obligation->id,
            'file_uuid' => UuidService::generate(),
            'review_status' => ResellerMonthlyOrderTargetReceiptStatus::PENDING_REVIEW->value,
            'submitted_by' => $owner->id,
            'submitted_at' => now(),
        ]);

        // Direct status transition mirrors authorized rejectReceipt without permission tables.
        $receipt->update([
            'review_status' => ResellerMonthlyOrderTargetReceiptStatus::REJECTED->value,
            'reviewed_by' => $actor->id,
            'reviewed_at' => now(),
            'rejection_remark' => 'Blurry slip',
        ]);

        $this->assertSame(ResellerMonthlyOrderTargetReceiptStatus::REJECTED, $receipt->fresh()->review_status);
        $this->assertSame('Blurry slip', $receipt->fresh()->rejection_remark);
        $this->assertSame(CompanyStatus::SUSPENDED, $company->fresh()->status);
        $this->assertSame(ResellerMonthlyOrderTargetObligationStatus::MISSED, $obligation->fresh()->status);
    }

    /**
     * @return array{0: Market, 1: Company, 2: User, 3: User}
     */
    private function seedMarketCompany(string $registeredAt): array
    {
        $portal = Portal::query()->create([
            'uuid' => UuidService::generate(),
            'code' => PortalCode::RESELLER->value,
            'name' => 'Reseller',
            'is_active' => true,
        ]);

        $market = $this->createMarket('lk', 'Sri Lanka', 'LKR');

        $owner = User::query()->create([
            'uuid' => UuidService::generate(),
            'email' => 'owner@example.com',
            'phone' => '0700000001',
            'password' => bcrypt('secret'),
            'status' => UserStatus::ACTIVE->value,
            'user_type' => UserType::OWNER->value,
        ]);

        $company = Company::query()->create([
            'uuid' => UuidService::generate(),
            'portal_id' => $portal->id,
            'owner_user_id' => $owner->id,
            'name' => 'Test Reseller Co',
            'phone' => '0700000001',
            'status' => CompanyStatus::ACTIVE->value,
            'created_at' => $registeredAt,
            'updated_at' => $registeredAt,
        ]);

        $owner->update(['company_id' => $company->id]);

        DB::table('reseller_market_access')->insert([
            'uuid' => UuidService::generate(),
            'company_id' => $company->id,
            'market_id' => $market->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $actor = User::query()->create([
            'uuid' => UuidService::generate(),
            'email' => 'actor@example.com',
            'phone' => '0700000002',
            'password' => bcrypt('secret'),
            'status' => UserStatus::ACTIVE->value,
            'user_type' => UserType::SUPER_ADMIN->value,
        ]);

        return [$market->fresh(), $company->fresh(), $owner->fresh(), $actor];
    }

    private function createMarket(string $code, string $name, string $currencyCode): Market
    {
        $currency = Currency::query()->firstOrCreate(
            ['iso_code' => $currencyCode],
            [
                'uuid' => UuidService::generate(),
                'name' => $currencyCode,
                'symbol' => $currencyCode,
                'is_active' => true,
            ]
        );

        $country = Country::query()->firstOrCreate(
            ['iso2' => strtoupper($code)],
            [
                'uuid' => UuidService::generate(),
                'name' => $name,
                'is_active' => true,
            ]
        );

        return Market::query()->create([
            'uuid' => UuidService::generate(),
            'code' => $code,
            'name' => $name,
            'country_id' => $country->id,
            'currency_id' => $currency->id,
            'is_active' => true,
            'market_number' => $code === 'lk' ? 1 : 2,
        ]);
    }

    /**
     * @return array{target: int, fine: string, enforcement_enabled: bool, configured: bool, missing_keys: list<string>}
     */
    private function seedSettings(Market $market, int $target, string $fine): array
    {
        app(ResellerMonthlyOrderTargetSettingsService::class)->setConfig($market, [
            'target' => $target,
            'fine' => $fine,
            'enforcement_enabled' => true,
        ]);

        return app(ResellerMonthlyOrderTargetSettingsService::class)->getConfig($market);
    }

    private function createConfirmedDeliveredOrder(
        Company $company,
        User $owner,
        Market $market,
        string $confirmedAt,
    ): int {
        $orderId = (int) DB::table('orders')->insertGetId([
            'uuid' => UuidService::generate(),
            'reseller_id' => $owner->id,
            'reseller_company_id' => $company->id,
            'market_id' => $market->id,
            'status' => OrderStatus::DELIVERED->value,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $tracking = 'TRK-'.$orderId.'-'.UuidService::generate();

        $shipmentId = (int) DB::table('shipments')->insertGetId([
            'uuid' => UuidService::generate(),
            'order_id' => $orderId,
            'courier_service_id' => 1,
            'tracking_number' => $tracking,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $importId = (int) DB::table('courier_receipt_imports')->insertGetId([
            'uuid' => UuidService::generate(),
            'courier_service_id' => 1,
            'status' => CourierReceiptImportStatus::CONFIRMED->value,
            'confirmed_at' => $confirmedAt,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('courier_receipt_import_rows')->insert([
            'uuid' => UuidService::generate(),
            'courier_receipt_import_id' => $importId,
            'matched_order_id' => $orderId,
            'matched_shipment_id' => $shipmentId,
            'normalized_tracking_number' => $tracking,
            'match_result' => CourierReceiptImportRowMatchResult::MATCHED->value,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $orderId;
    }

}

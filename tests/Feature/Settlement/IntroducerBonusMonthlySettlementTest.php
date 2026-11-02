<?php

namespace Tests\Feature\Settlement;

use App\Models\User;
use App\Services\Settlement\AdminIntroducerBonusMonthlyGenerationService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Enums\UserType;
use Feeder\Core\Models\Company;
use Feeder\Core\Models\Currency;
use Feeder\Core\Models\IntroducerBonusEvent;
use Feeder\Core\Models\IntroducerBonusLine;
use Feeder\Core\Models\IntroducerBonusMonthlyBatch;
use Feeder\Core\Models\IntroducerBonusPayment;
use Feeder\Core\Models\Market;
use Feeder\Core\Models\Portal;
use Feeder\Core\Models\ReferralCode;
use Feeder\Core\Models\ReferralRelationship;
use Feeder\Core\Models\Setting;
use Feeder\Core\Models\UserProfile;
use Feeder\Core\Services\IntroducerBonus\IntroducerBonusMonthlySettlementService;
use Feeder\Core\Services\IntroducerBonusService;
use Feeder\Core\Services\MasterResellerService;
use Feeder\Core\Services\Referral\ReferralService;
use Feeder\Core\Services\UuidService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\UsesIsolatedSqliteIntroducerBonusDatabase;
use Tests\TestCase;

class IntroducerBonusMonthlySettlementTest extends TestCase
{
    use UsesIsolatedSqliteIntroducerBonusDatabase;

    private Portal $resellerPortal;

    private Portal $supplierPortal;

    private Company $resellerCompany;

    private Company $supplierCompany;

    private User $admin;

    private Currency $lkr;

    private Market $lk;

    private int $courierServiceId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpIsolatedSqliteIntroducerBonusDatabase();

        $this->resellerPortal = Portal::query()->create(['code' => 'RESELLER', 'name' => 'Reseller']);
        $this->supplierPortal = Portal::query()->create(['code' => 'SUPPLIER', 'name' => 'Supplier']);
        $this->resellerCompany = Company::query()->create([
            'uuid' => UuidService::generate(),
            'name' => 'Reseller Co',
            'portal_id' => $this->resellerPortal->id,
            'status' => 'ACTIVE',
        ]);
        $this->supplierCompany = Company::query()->create([
            'uuid' => UuidService::generate(),
            'name' => 'Supplier Co',
            'portal_id' => $this->supplierPortal->id,
            'status' => 'ACTIVE',
        ]);
        $this->admin = $this->makeUser('Admin', UserType::SUPER_ADMIN->value, UserStatus::ACTIVE->value);
        $this->lkr = $this->makeCurrency('LKR');
        $this->lk = $this->makeMarket('lk', 'Sri Lanka', $this->lkr);
        $this->courierServiceId = (int) DB::table('courier_services')->insertGetId([]);

        app(IntroducerBonusService::class)->setIntroducerBonus($this->lk, '50.00');
    }

    public function test_nine_hundred_ninety_nine_own_orders_are_ineligible_without_exception(): void
    {
        $introducer = $this->makeReseller('Short');
        $child = $this->makeReseller('Child');
        $this->refer($introducer, $child);
        $this->seedQualifyingOrders($introducer, $this->lk, $this->lkr, 999, '2026-03-15 10:00:00');
        $teamOrderId = $this->seedOrder($child, $this->lk, $this->lkr);

        $preview = $this->settlements()->preview($this->lk, 2026, 3);

        $this->assertSame([], $preview['eligible_introducers']);
        $this->assertSame(999, $preview['ineligible_introducers'][0]['own_qualifying_order_count']);
        $this->assertSame(0, $preview['line_count']);
        $this->assertValidation(fn () => $this->settlements()->generate($this->lk, 2026, 3, $this->admin), 'period');
        $this->assertSame(0, IntroducerBonusMonthlyBatch::query()->count());
        $this->assertSame(0, IntroducerBonusLine::query()->where('order_id', $teamOrderId)->count());
    }

    public function test_one_thousand_own_orders_qualify_and_markets_stay_separate(): void
    {
        $introducer = $this->makeReseller('Qualified');
        $child = $this->makeReseller('Direct');
        $this->refer($introducer, $child);
        $ownIds = $this->seedQualifyingOrders($introducer, $this->lk, $this->lkr, 1000, '2026-03-15 10:00:00');
        $teamOrderId = $this->seedOrder($child, $this->lk, $this->lkr);

        $myr = $this->makeCurrency('MYR');
        $my = $this->makeMarket('my', 'Malaysia', $myr);
        app(IntroducerBonusService::class)->setIntroducerBonus($my, '5.00');
        $myTeamOrderId = $this->seedOrder($child, $my, $myr);

        $preview = $this->settlements()->preview($this->lk, 2026, 3);
        $batch = $this->settlements()->generate($this->lk, 2026, 3, $this->admin);

        $this->assertSame(1000, $preview['eligible_introducers'][0]['own_qualifying_order_count']);
        $this->assertFalse($preview['eligible_introducers'][0]['target_exception_applied']);
        $this->assertSame('50.00', $preview['bonus_rate']);
        $this->assertSame('LKR', $preview['currency_code']);
        $this->assertSame('50.00', $batch->payable_total);
        $this->assertSame('LKR', $batch->currency_code_snapshot);
        $this->assertSame(IntroducerBonusMonthlyBatch::GENERATION_SOURCE_MANUAL, $batch->generation_source);
        $this->assertSame([$teamOrderId], IntroducerBonusLine::query()->pluck('order_id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame([], array_values(array_intersect($ownIds, IntroducerBonusLine::query()->pluck('order_id')->map(fn ($id) => (int) $id)->all())));

        $myPreview = $this->settlements()->preview($my, 2026, 3);
        $this->assertSame([], $myPreview['eligible_introducers']);
        $this->assertValidation(fn () => $this->settlements()->generate($my, 2026, 3, $this->admin), 'period');
        $this->assertSame(0, IntroducerBonusLine::query()->where('order_id', $myTeamOrderId)->count());
        $this->assertSame(0, IntroducerBonusMonthlyBatch::query()->where('market_id', $my->id)->count());
        $this->assertSame(0, DB::table('supplier_settlement_batches')->count());
        $this->assertSame(0, DB::table('reseller_settlement_batches')->count());
        $this->assertSame(0, DB::table('reseller_earning_obligations')->count());
    }

    public function test_configured_target_of_ten_is_used_while_production_default_stays_one_thousand(): void
    {
        $this->assertSame(1000, IntroducerBonusMonthlySettlementService::TARGET_OWN_ORDERS);
        $this->assertSame(1000, $this->settlements()->ownOrderTarget());

        config(['feeder.introducer_bonus.monthly_own_order_target' => 10]);
        $this->assertSame(10, $this->settlements()->ownOrderTarget());

        $short = $this->makeReseller('Nine');
        $shortChild = $this->makeReseller('Nine Child');
        $this->refer($short, $shortChild);
        $this->seedQualifyingOrders($short, $this->lk, $this->lkr, 9, '2026-03-15 10:00:00');
        $this->seedOrder($shortChild, $this->lk, $this->lkr, ['confirmed_at' => '2026-03-15 10:00:00']);

        $shortPreview = $this->settlements()->preview($this->lk, 2026, 3);
        $this->assertSame([], $shortPreview['eligible_introducers']);
        $this->assertSame(9, $shortPreview['ineligible_introducers'][0]['own_qualifying_order_count']);
        $this->assertSame(10, $shortPreview['ineligible_introducers'][0]['monthly_own_order_target']);

        $introducer = $this->makeReseller('Ten');
        $child = $this->makeReseller('Ten Child');
        $this->refer($introducer, $child);
        $this->seedQualifyingOrders($introducer, $this->lk, $this->lkr, 10, '2026-04-15 10:00:00');
        $this->seedOrder($child, $this->lk, $this->lkr, ['confirmed_at' => '2026-04-15 10:00:00']);

        $preview = $this->settlements()->preview($this->lk, 2026, 4);
        $manual = $this->settlements()->generate($this->lk, 2026, 4, $this->admin);

        $this->assertSame(10, $preview['eligible_introducers'][0]['own_qualifying_order_count']);
        $this->assertSame(10, $preview['eligible_introducers'][0]['monthly_own_order_target']);
        $this->assertFalse($preview['eligible_introducers'][0]['target_exception_applied']);
        $this->assertSame('50.00', $manual->payable_total);
        $this->assertSame(IntroducerBonusMonthlyBatch::GENERATION_SOURCE_MANUAL, $manual->generation_source);

        $scheduledIntroducer = $this->makeReseller('Ten Scheduled');
        $scheduledChild = $this->makeReseller('Ten Scheduled Child');
        $this->refer($scheduledIntroducer, $scheduledChild);
        $this->seedQualifyingOrders($scheduledIntroducer, $this->lk, $this->lkr, 10, '2026-05-15 10:00:00');
        $this->seedOrder($scheduledChild, $this->lk, $this->lkr, ['confirmed_at' => '2026-05-15 10:00:00']);

        $scheduled = $this->settlements()->generate(
            $this->lk,
            2026,
            5,
            $this->admin,
            IntroducerBonusMonthlyBatch::GENERATION_SOURCE_SCHEDULED,
        );

        $this->assertSame('50.00', $scheduled->payable_total);
        $this->assertSame(IntroducerBonusMonthlyBatch::GENERATION_SOURCE_SCHEDULED, $scheduled->generation_source);
        $this->assertSame(10, $scheduled->events()->first()->payload['introducers'][0]['monthly_own_order_target']);
        $this->assertSame(1000, IntroducerBonusMonthlySettlementService::TARGET_OWN_ORDERS);
    }

    public function test_exception_bypasses_only_the_own_order_target(): void
    {
        $introducer = $this->makeReseller('Excepted', true);
        $child = $this->makeReseller('Team');
        $otherChild = $this->makeReseller('Team Two');
        $this->refer($introducer, $child);
        $this->refer($introducer, $otherChild);
        $ownId = $this->seedOrder($introducer, $this->lk, $this->lkr);
        $this->seedQualifyingOrders($introducer, $this->lk, $this->lkr, 998, '2026-03-15 10:00:00');
        $teamIds = [
            $this->seedOrder($child, $this->lk, $this->lkr),
            $this->seedOrder($otherChild, $this->lk, $this->lkr),
        ];

        $preview = $this->settlements()->preview($this->lk, 2026, 3);
        $batch = $this->settlements()->generate($this->lk, 2026, 3, $this->admin);

        $this->assertSame(999, $preview['eligible_introducers'][0]['own_qualifying_order_count']);
        $this->assertTrue($preview['eligible_introducers'][0]['target_exception_applied']);
        $this->assertSame('100.00', $preview['payable_total']);
        $this->assertSame('100.00', $batch->payable_total);
        $this->assertEqualsCanonicalizing($teamIds, IntroducerBonusLine::query()->pluck('order_id')->map(fn ($id) => (int) $id)->all());
        $this->assertFalse(IntroducerBonusLine::query()->where('order_id', $ownId)->exists());
        $this->assertSame('50.00', IntroducerBonusLine::query()->first()->bonus_rate_snapshot);
    }

    public function test_grandchildren_count_only_for_their_direct_parent(): void
    {
        $introducer = $this->makeReseller('Parent', true);
        $child = $this->makeReseller('Child', true);
        $grandchild = $this->makeReseller('Grandchild');
        $this->refer($introducer, $child);
        $this->refer($child, $grandchild);
        $childOrderId = $this->seedOrder($child, $this->lk, $this->lkr);
        $grandchildOrderId = $this->seedOrder($grandchild, $this->lk, $this->lkr);

        $batch = $this->settlements()->generate($this->lk, 2026, 3, $this->admin);

        $this->assertSame('100.00', $batch->payable_total);
        $this->assertSame(
            $introducer->id,
            (int) IntroducerBonusLine::query()->where('order_id', $childOrderId)->value('introducer_user_id')
        );
        $this->assertSame(
            $child->id,
            (int) IntroducerBonusLine::query()->where('order_id', $grandchildOrderId)->value('introducer_user_id')
        );
        $this->assertSame(0, IntroducerBonusLine::query()->where('introducer_user_id', $introducer->id)->where('order_id', $grandchildOrderId)->count());
    }

    public function test_only_courier_confirmed_matched_deliveries_count_and_month_uses_confirmed_at(): void
    {
        $introducer = $this->makeReseller('Boundary', true);
        $child = $this->makeReseller('Dated');
        $this->refer($introducer, $child);

        $marchId = $this->seedOrder($child, $this->lk, $this->lkr, [
            'confirmed_at' => '2026-03-31 18:29:00',
            'order_confirmed_at' => '2026-01-15 00:00:00',
            'delivered_at' => '2026-04-02 00:00:00',
        ]);
        $aprilId = $this->seedOrder($child, $this->lk, $this->lkr, [
            'confirmed_at' => '2026-03-31 18:30:00',
        ]);
        $dispatchedId = $this->seedOrder($child, $this->lk, $this->lkr, ['status' => 'DISPATCHED']);
        $returnedId = $this->seedOrder($child, $this->lk, $this->lkr, ['status' => 'RETURNED']);
        $unmatchedId = $this->seedOrder($child, $this->lk, $this->lkr, ['match_result' => 'UNMATCHED']);
        $unconfirmedId = $this->seedOrder($child, $this->lk, $this->lkr, ['import_status' => 'PREVIEWED']);

        $march = $this->settlements()->generate($this->lk, 2026, 3, $this->admin);
        $april = $this->settlements()->generate($this->lk, 2026, 4, $this->admin);

        $this->assertSame([$marchId], $this->lineOrderIds($march->id));
        $this->assertSame([$aprilId], $this->lineOrderIds($april->id));
        $this->assertSame([], array_values(array_intersect(
            [$dispatchedId, $returnedId, $unmatchedId, $unconfirmedId],
            IntroducerBonusLine::query()->pluck('order_id')->map(fn ($id) => (int) $id)->all()
        )));
        $this->assertSame(
            '2026-03-31',
            IntroducerBonusLine::query()->where('order_id', $marchId)->first()->business_date->format('Y-m-d')
        );
    }

    public function test_separate_market_rates_are_snapshotted_on_separate_batches(): void
    {
        $introducer = $this->makeReseller('Both', true);
        $child = $this->makeReseller('Cross');
        $this->refer($introducer, $child);
        $myr = $this->makeCurrency('MYR');
        $my = $this->makeMarket('my', 'Malaysia', $myr);
        app(IntroducerBonusService::class)->setIntroducerBonus($my, '5.00');
        $lkOrderId = $this->seedOrder($child, $this->lk, $this->lkr);
        $myOrderId = $this->seedOrder($child, $my, $myr);

        $lkBatch = $this->settlements()->generate($this->lk, 2026, 3, $this->admin);
        $myBatch = $this->settlements()->generate($my, 2026, 3, $this->admin);

        $this->assertSame('50.00', $lkBatch->bonus_rate_snapshot);
        $this->assertSame('50.00', $lkBatch->payable_total);
        $this->assertSame('LKR', $lkBatch->currency_code_snapshot);
        $this->assertSame('5.00', $myBatch->bonus_rate_snapshot);
        $this->assertSame('5.00', $myBatch->payable_total);
        $this->assertSame('MYR', $myBatch->currency_code_snapshot);
        $this->assertSame([$lkOrderId], $this->lineOrderIds($lkBatch->id));
        $this->assertSame([$myOrderId], $this->lineOrderIds($myBatch->id));
        $this->assertSame(2, IntroducerBonusMonthlyBatch::query()->count());
    }

    public function test_missing_market_rate_fails_closed_without_global_fallback(): void
    {
        Setting::query()->where('market_id', $this->lk->id)->delete();
        Setting::query()->create([
            'uuid' => (string) Str::uuid(),
            'key' => IntroducerBonusService::DEFAULT_KEY,
            'market_id' => null,
            'group' => 'financial',
            'value' => '999.00',
        ]);
        $introducer = $this->makeReseller('No Rate', true);
        $child = $this->makeReseller('No Rate Child');
        $this->refer($introducer, $child);
        $this->seedOrder($child, $this->lk, $this->lkr);

        $this->assertValidation(fn () => $this->settlements()->preview($this->lk, 2026, 3), 'default_introducer_bonus');
        $this->assertSame(0, IntroducerBonusMonthlyBatch::query()->count());
    }

    public function test_currency_mismatch_and_inconsistent_referral_fail_closed(): void
    {
        $introducer = $this->makeReseller('Strict', true);
        $child = $this->makeReseller('Mismatch');
        $this->refer($introducer, $child);
        $this->seedOrder($child, $this->lk, $this->lkr, ['currency_code' => 'MYR']);

        $this->assertValidation(fn () => $this->settlements()->generate($this->lk, 2026, 3, $this->admin), 'order');
        $this->assertSame(0, IntroducerBonusMonthlyBatch::query()->count());

        DB::table('orders')->update(['currency_code_snapshot' => 'LKR']);
        DB::table('referral_relationships')->update(['parent_user_id' => 999999]);

        $this->assertValidation(fn () => $this->settlements()->generate($this->lk, 2026, 3, $this->admin), 'referral');
        $this->assertSame(0, IntroducerBonusMonthlyBatch::query()->count());
    }

    public function test_inconsistent_delivery_evidence_fails_closed(): void
    {
        $introducer = $this->makeReseller('Evidence', true);
        $child = $this->makeReseller('Broken');
        $this->refer($introducer, $child);
        $this->seedOrder($child, $this->lk, $this->lkr, ['consistent' => false]);

        $this->assertValidation(fn () => $this->settlements()->generate($this->lk, 2026, 3, $this->admin), 'order');
        $this->assertSame(0, IntroducerBonusLine::query()->count());
    }

    public function test_repeat_generation_does_not_create_duplicate_batches_or_lines(): void
    {
        $batch = $this->generateSimpleBatch();
        $lineCount = IntroducerBonusLine::query()->count();

        $this->assertValidation(
            fn () => $this->settlements()->generate($this->lk, 2026, 3, $this->admin),
            'batch'
        );
        $this->assertSame(1, IntroducerBonusMonthlyBatch::query()->count());
        $this->assertSame($lineCount, IntroducerBonusLine::query()->count());

        $duplicateBlocked = false;
        try {
            IntroducerBonusMonthlyBatch::query()->create([
                'uuid' => UuidService::generate(),
                'batch_number' => 'IBM-LK-DUP',
                'market_id' => $batch->market_id,
                'market_code_snapshot' => 'LK',
                'timezone_snapshot' => 'Asia/Colombo',
                'period_year' => 2026,
                'period_month' => 3,
                'currency_id' => $batch->currency_id,
                'currency_code_snapshot' => 'LKR',
                'bonus_rate_snapshot' => '50.00',
                'payable_total' => '50.00',
                'line_count' => 1,
                'status' => IntroducerBonusMonthlyBatch::STATUS_GENERATED,
                'generation_source' => IntroducerBonusMonthlyBatch::GENERATION_SOURCE_MANUAL,
                'generated_by' => $this->admin->id,
                'generated_at' => now(),
            ]);
        } catch (QueryException) {
            $duplicateBlocked = true;
        }

        $this->assertTrue($duplicateBlocked);
        $this->assertSame(1, IntroducerBonusMonthlyBatch::query()->count());
    }

    public function test_unpaid_rebuild_replaces_lines_without_duplicates(): void
    {
        [$introducer, $child] = $this->simplePair();
        $firstId = $this->seedOrder($child, $this->lk, $this->lkr);
        $batch = $this->settlements()->generate($this->lk, 2026, 3, $this->admin);
        $secondId = $this->seedOrder($child, $this->lk, $this->lkr, ['order_number' => 'TEAM-2']);

        $rebuilt = $this->settlements()->rebuild($batch, $this->admin);

        $this->assertSame($batch->id, $rebuilt->id);
        $this->assertSame(1, $rebuilt->rebuild_count);
        $this->assertEqualsCanonicalizing([$firstId, $secondId], $this->lineOrderIds($rebuilt->id));
        $this->assertSame(2, IntroducerBonusLine::query()->count());
        $this->assertSame(1, IntroducerBonusMonthlyBatch::query()->count());
        $this->assertSame(
            1,
            IntroducerBonusEvent::query()->where('event_type', IntroducerBonusEvent::TYPE_REBUILT)->count()
        );

        DB::table('orders')->where('id', $firstId)->update(['status' => 'DISPATCHED']);
        $again = $this->settlements()->rebuild($rebuilt, $this->admin);

        $this->assertSame([$secondId], $this->lineOrderIds($again->id));
        $this->assertSame(1, IntroducerBonusLine::query()->count());
        $this->assertSame(0, IntroducerBonusPayment::query()->count());
    }

    public function test_full_payment_succeeds_once_and_paid_batch_is_immutable(): void
    {
        $batch = $this->generateSimpleBatch();
        $lineIds = IntroducerBonusLine::query()->orderBy('id')->pluck('id')->all();

        $this->assertValidation(
            fn () => $this->settlements()->recordFullPayment($batch, $this->admin, '10.00', 'LKR', '2026-04-01', 'PARTIAL'),
            'amount'
        );
        $this->assertValidation(
            fn () => $this->settlements()->recordFullPayment($batch, $this->admin, '50.01', 'LKR', '2026-04-01', 'OVER'),
            'amount'
        );
        $this->assertValidation(
            fn () => $this->settlements()->recordFullPayment($batch, $this->admin, '50.00', 'MYR', '2026-04-01', 'WRONG-CCY'),
            'currency'
        );
        $this->assertSame(0, IntroducerBonusPayment::query()->count());

        $payment = $this->settlements()->recordFullPayment($batch, $this->admin, '50.00', 'LKR', '2026-04-01', 'BANK-100');

        $this->assertSame('50.00', $payment->amount);
        $this->assertSame('LKR', $payment->currency_code_snapshot);
        $this->assertSame('BANK-100', $payment->reference);
        $this->assertSame($this->admin->id, (int) $payment->recorded_by);
        $this->assertSame(IntroducerBonusMonthlyBatch::STATUS_PAID, $batch->fresh()->status);
        $this->assertSame(1, IntroducerBonusPayment::query()->count());

        $this->assertValidation(
            fn () => $this->settlements()->recordFullPayment($batch->fresh(), $this->admin, '50.00', 'LKR', '2026-04-02', 'BANK-100-AGAIN'),
            'payment'
        );
        $this->assertValidation(fn () => $this->settlements()->rebuild($batch->fresh(), $this->admin), 'batch');
        $this->assertSame(1, IntroducerBonusPayment::query()->count());
        $this->assertSame($lineIds, IntroducerBonusLine::query()->orderBy('id')->pluck('id')->all());
    }

    public function test_eligible_resellers_receive_referral_links_without_changing_attribution(): void
    {
        $parent = $this->makeReseller('Link Parent');
        $child = $this->makeReseller('Link Child');
        $relationship = $this->refer($parent, $child);
        $before = $relationship->only(['id', 'parent_user_id', 'child_user_id']);

        $parentCode = app(ReferralService::class)->ensureEligibleResellerHasReferralCode($parent);
        $childCode = app(ReferralService::class)->ensureEligibleResellerHasReferralCode($child);

        $this->assertNotNull($parentCode);
        $this->assertNotNull($childCode);
        $this->assertNotSame($parentCode->id, $childCode->id);
        $this->assertFalse($parent->fresh()->is_master_reseller);
        $this->assertSame($before, $relationship->fresh()->only(['id', 'parent_user_id', 'child_user_id']));
        $this->assertSame(
            $parentCode->id,
            app(ReferralService::class)->ensureEligibleResellerHasReferralCode($parent->fresh())->id
        );

        $pending = $this->makeUser('Pending', UserType::OWNER->value, UserStatus::PENDING->value, $this->resellerCompany->id);
        $supplier = $this->makeUser('Supplier', UserType::OWNER->value, UserStatus::ACTIVE->value, $this->supplierCompany->id);
        $this->assertNull(app(ReferralService::class)->ensureEligibleResellerHasReferralCode($pending));
        $this->assertNull(app(ReferralService::class)->ensureEligibleResellerHasReferralCode($supplier));
        $this->assertSame(0, ReferralCode::query()->whereIn('user_id', [$pending->id, $supplier->id])->count());

        app(ReferralService::class)->toggleActivation($parent, false, $this->admin);
        $secondChild = $this->makeReseller('Second Child');

        $this->assertValidation(
            fn () => app(ReferralService::class)->createRelationship($secondChild, $parentCode->fresh()->code, $this->admin),
            'ref'
        );
        $this->assertFalse($parentCode->fresh()->is_active);
        $this->assertSame(1, ReferralRelationship::query()->count());
        $this->assertSame($before, $relationship->fresh()->only(['id', 'parent_user_id', 'child_user_id']));
        $this->assertFalse(app(ReferralService::class)->ensureEligibleResellerHasReferralCode($parent->fresh())->is_active);

        $master = $this->makeReseller('Master');
        app(MasterResellerService::class)->setMaster($master);
        $this->assertNotNull($master->fresh()->referralCode);
        $this->assertSame(1, ReferralRelationship::query()->count());
    }

    public function test_soft_deleted_referral_codes_are_restored_by_both_issuance_paths(): void
    {
        $eligible = $this->makeReseller('Deleted Active');
        $activeCode = $this->makeReferralCode($eligible, 'ACTIVE01', true);
        $child = $this->makeReseller('Attributed Child');
        $relationship = ReferralRelationship::query()->create([
            'uuid' => (string) Str::uuid(),
            'parent_user_id' => $eligible->id,
            'child_user_id' => $child->id,
            'source_referral_code_id' => $activeCode->id,
        ]);
        $activeCode->delete();

        $restored = app(ReferralService::class)->ensureEligibleResellerHasReferralCode($eligible->fresh());

        $this->assertNotNull($restored);
        $this->assertSame($activeCode->id, $restored->id);
        $this->assertSame('ACTIVE01', $restored->code);
        $this->assertSame($eligible->id, (int) $restored->user_id);
        $this->assertTrue($restored->is_active);
        $this->assertNull($restored->deleted_at);
        $this->assertSame(1, ReferralCode::withTrashed()->where('user_id', $eligible->id)->count());
        $this->assertSame($activeCode->id, (int) $relationship->fresh()->source_referral_code_id);
        $this->assertSame($eligible->id, (int) $relationship->fresh()->parent_user_id);
        $this->assertSame($child->id, (int) $relationship->fresh()->child_user_id);
        $this->assertNull($relationship->fresh()->deleted_at);
        $this->assertSame(
            $activeCode->id,
            app(ReferralService::class)->ensureUserHasReferralCode($eligible->fresh())->id
        );

        $inactiveOwner = $this->makeReseller('Deleted Inactive');
        $inactiveCode = $this->makeReferralCode($inactiveOwner, 'INACTV02', false, [
            'activated_by_user_id' => $this->admin->id,
            'activated_at' => '2026-01-02 03:04:05',
            'deactivated_at' => '2026-02-03 04:05:06',
            'last_changed_by_user_id' => $this->admin->id,
        ]);
        $inactiveCode->delete();

        $restoredInactive = app(ReferralService::class)->ensureUserHasReferralCode($inactiveOwner->fresh());

        $this->assertSame($inactiveCode->id, $restoredInactive->id);
        $this->assertSame('INACTV02', $restoredInactive->code);
        $this->assertSame($inactiveOwner->id, (int) $restoredInactive->user_id);
        $this->assertFalse($restoredInactive->is_active);
        $this->assertNull($restoredInactive->deleted_at);
        $this->assertSame($this->admin->id, (int) $restoredInactive->activated_by_user_id);
        $this->assertSame($this->admin->id, (int) $restoredInactive->last_changed_by_user_id);
        $this->assertSame('2026-01-02 03:04:05', $restoredInactive->activated_at?->format('Y-m-d H:i:s'));
        $this->assertSame('2026-02-03 04:05:06', $restoredInactive->deactivated_at?->format('Y-m-d H:i:s'));
        $this->assertSame(1, ReferralCode::withTrashed()->where('user_id', $inactiveOwner->id)->count());
        $this->assertSame(
            $inactiveCode->id,
            app(ReferralService::class)->ensureEligibleResellerHasReferralCode($inactiveOwner->fresh())->id
        );
        $this->assertFalse($restoredInactive->fresh()->is_active);

        $missing = $this->makeReseller('No Code');
        $issued = app(ReferralService::class)->ensureUserHasReferralCode($missing);
        $this->assertTrue($issued->is_active);
        $this->assertSame($missing->id, (int) $issued->user_id);
        $this->assertNull($issued->deleted_at);
        $this->assertSame(1, ReferralCode::withTrashed()->where('user_id', $missing->id)->count());
        $this->assertSame(
            $issued->id,
            app(ReferralService::class)->ensureEligibleResellerHasReferralCode($missing->fresh())->id
        );

        $pending = $this->makeUser('Pending Deleted', UserType::OWNER->value, UserStatus::PENDING->value, $this->resellerCompany->id);
        $pendingCode = $this->makeReferralCode($pending, 'PENDNG03', true);
        $pendingCode->delete();

        $this->assertNull(app(ReferralService::class)->ensureEligibleResellerHasReferralCode($pending->fresh()));
        $this->assertNotNull(ReferralCode::withTrashed()->find($pendingCode->id)?->deleted_at);
        $this->assertSame(1, ReferralCode::withTrashed()->where('user_id', $pending->id)->count());
    }

    public function test_generate_and_rebuild_lock_market_before_batch(): void
    {
        [, $child] = $this->simplePair();
        $this->seedOrder($child, $this->lk, $this->lkr);

        $generateOrder = $this->captureForUpdateTableOrder(function (): void {
            $this->settlements()->generate($this->lk, 2026, 3, $this->admin);
        });
        $this->assertMarketLockedBeforeBatch($generateOrder, 'generate');

        $batch = IntroducerBonusMonthlyBatch::query()->firstOrFail();
        $rebuildOrder = $this->captureForUpdateTableOrder(function () use ($batch): void {
            $this->settlements()->rebuild($batch, $this->admin);
        });
        $this->assertMarketLockedBeforeBatch($rebuildOrder, 'rebuild');

        $this->assertSame($batch->id, $batch->fresh()->id);
        $this->assertSame(IntroducerBonusMonthlyBatch::STATUS_GENERATED, $batch->fresh()->status);
        $this->assertSame(0, IntroducerBonusPayment::query()->count());
        $this->assertSame(1, IntroducerBonusMonthlyBatch::query()->count());
    }

    public function test_generated_introducer_is_hidden_for_that_month_and_evaluated_again_later(): void
    {
        [$introducer, $child] = $this->simplePair();
        $this->seedOrder($child, $this->lk, $this->lkr, ['confirmed_at' => '2026-03-15 10:00:00']);
        $this->seedOrder($child, $this->lk, $this->lkr, [
            'confirmed_at' => '2026-04-15 10:00:00',
            'order_number' => 'APRIL-TEAM',
        ]);

        $march = $this->settlements()->preview($this->lk, 2026, 3);
        $this->assertSame([$introducer->id], $this->eligibleIds($march));
        $this->assertTrue($march['eligible_introducers'][0]['target_exception_applied']);
        $this->assertSame(0, $march['eligible_introducers'][0]['own_qualifying_order_count']);
        $this->assertSame('50.00', $march['bonus_rate']);
        $this->assertSame('50.00', $march['payable_total']);

        $this->settlements()->generate($this->lk, 2026, 3, $this->admin);

        $marchAfter = $this->settlements()->preview($this->lk, 2026, 3);
        $this->assertSame([], $marchAfter['eligible_introducers']);
        $this->assertSame([$introducer->id], $marchAfter['already_generated_introducer_ids']);
        $this->assertSame(1, $marchAfter['line_count']);
        $this->assertSame('50.00', $marchAfter['payable_total']);

        $april = $this->settlements()->preview($this->lk, 2026, 4);
        $this->assertSame([$introducer->id], $this->eligibleIds($april));
        $this->assertSame([], $april['already_generated_introducer_ids']);
        $this->assertSame('50.00', $april['payable_total']);

        $aprilBatch = $this->settlements()->generate($this->lk, 2026, 4, $this->admin);
        $this->assertSame(4, (int) $aprilBatch->period_month);
        $this->assertSame(2, IntroducerBonusMonthlyBatch::query()->count());
        $this->assertSame(2, IntroducerBonusLine::query()->count());
    }

    public function test_failed_generation_does_not_remove_eligible_introducers(): void
    {
        [$introducer, $child] = $this->simplePair();
        $orderId = $this->seedOrder($child, $this->lk, $this->lkr);

        DB::table('orders')->where('id', $orderId)->update(['currency_code_snapshot' => 'MYR']);
        $this->assertValidation(
            fn () => $this->settlements()->generate($this->lk, 2026, 3, $this->admin),
            'order'
        );
        $this->assertSame(0, IntroducerBonusMonthlyBatch::query()->count());
        $this->assertSame(0, IntroducerBonusLine::query()->count());
        $this->assertSame(0, IntroducerBonusEvent::query()->count());

        DB::table('orders')->where('id', $orderId)->update(['currency_code_snapshot' => 'LKR']);
        $restored = $this->settlements()->preview($this->lk, 2026, 3);
        $this->assertSame([$introducer->id], $this->eligibleIds($restored));

        $relationshipId = (int) ReferralRelationship::query()->where('child_user_id', $child->id)->value('id');
        $receiptRow = DB::table('courier_receipt_import_rows')->where('matched_order_id', $orderId)->first();
        $february = IntroducerBonusMonthlyBatch::query()->create([
            'uuid' => UuidService::generate(),
            'batch_number' => 'IBM-LK-202602',
            'market_id' => $this->lk->id,
            'market_code_snapshot' => 'LK',
            'timezone_snapshot' => 'Asia/Colombo',
            'period_year' => 2026,
            'period_month' => 2,
            'currency_id' => $this->lkr->id,
            'currency_code_snapshot' => 'LKR',
            'bonus_rate_snapshot' => '50.00',
            'payable_total' => '50.00',
            'line_count' => 1,
            'status' => IntroducerBonusMonthlyBatch::STATUS_GENERATED,
            'generation_source' => IntroducerBonusMonthlyBatch::GENERATION_SOURCE_MANUAL,
            'generated_by' => $this->admin->id,
            'generated_at' => now(),
        ]);
        IntroducerBonusLine::query()->create([
            'uuid' => UuidService::generate(),
            'batch_id' => $february->id,
            'introducer_user_id' => $introducer->id,
            'order_id' => $orderId,
            'referral_relationship_id' => $relationshipId,
            'business_date' => '2026-03-15',
            'courier_receipt_import_id' => (int) $receiptRow->courier_receipt_import_id,
            'courier_receipt_import_row_id' => (int) $receiptRow->id,
            'bonus_rate_snapshot' => '50.00',
            'amount' => '50.00',
            'currency_code_snapshot' => 'LKR',
            'order_number_snapshot' => 'MARCH-ORDER',
        ]);

        $failed = false;

        try {
            $this->settlements()->generate($this->lk, 2026, 3, $this->admin);
        } catch (ValidationException|QueryException) {
            $failed = true;
        }

        $this->assertTrue($failed);
        $this->assertSame(0, IntroducerBonusMonthlyBatch::query()->where('period_month', 3)->count());
        $this->assertSame(1, IntroducerBonusLine::query()->count());
        $this->assertSame([$introducer->id], $this->eligibleIds($this->settlements()->preview($this->lk, 2026, 3)));
    }

    public function test_duplicate_generation_for_the_same_introducer_and_month_is_rejected(): void
    {
        [$introducer, $child] = $this->simplePair();
        $this->seedOrder($child, $this->lk, $this->lkr);
        $batch = $this->settlements()->generate($this->lk, 2026, 3, $this->admin);
        $lineIds = IntroducerBonusLine::query()->orderBy('id')->pluck('id')->all();
        $eventCount = IntroducerBonusEvent::query()->count();

        $this->assertValidation(
            fn () => $this->settlements()->generate($this->lk, 2026, 3, $this->admin),
            'batch'
        );
        $this->assertSame(1, IntroducerBonusMonthlyBatch::query()->count());
        $this->assertSame($lineIds, IntroducerBonusLine::query()->orderBy('id')->pluck('id')->all());
        $this->assertSame($eventCount, IntroducerBonusEvent::query()->count());
        $this->assertSame([], $this->eligibleIds($this->settlements()->preview($this->lk, 2026, 3)));

        $batch->forceFill(['status' => IntroducerBonusMonthlyBatch::STATUS_PAID])->save();
        $this->assertSame([], $this->eligibleIds($this->settlements()->preview($this->lk, 2026, 3)));

        $duplicateBlocked = false;

        try {
            IntroducerBonusMonthlyBatch::query()->create([
                'uuid' => UuidService::generate(),
                'batch_number' => 'IBM-LK-DUP',
                'market_id' => $batch->market_id,
                'market_code_snapshot' => 'LK',
                'timezone_snapshot' => 'Asia/Colombo',
                'period_year' => 2026,
                'period_month' => 3,
                'currency_id' => $batch->currency_id,
                'currency_code_snapshot' => 'LKR',
                'bonus_rate_snapshot' => '50.00',
                'payable_total' => '50.00',
                'line_count' => 1,
                'status' => IntroducerBonusMonthlyBatch::STATUS_GENERATED,
                'generation_source' => IntroducerBonusMonthlyBatch::GENERATION_SOURCE_MANUAL,
                'generated_by' => $this->admin->id,
                'generated_at' => now(),
            ]);
        } catch (QueryException) {
            $duplicateBlocked = true;
        }

        $this->assertTrue($duplicateBlocked);
        $this->assertSame(1, IntroducerBonusMonthlyBatch::query()->count());
        $this->assertSame([$introducer->id], IntroducerBonusLine::query()->pluck('introducer_user_id')->map(fn ($id) => (int) $id)->unique()->values()->all());
    }

    public function test_market_eligibility_stays_independent_after_another_market_is_generated(): void
    {
        $introducer = $this->makeReseller('Both Markets', true);
        $child = $this->makeReseller('Both Child');
        $this->refer($introducer, $child);
        $myr = $this->makeCurrency('MYR');
        $my = $this->makeMarket('my', 'Malaysia', $myr);
        app(IntroducerBonusService::class)->setIntroducerBonus($my, '5.00');
        $this->seedOrder($child, $this->lk, $this->lkr);
        $this->seedOrder($child, $my, $myr);

        $lkPreview = $this->settlements()->preview($this->lk, 2026, 3);
        $myPreview = $this->settlements()->preview($my, 2026, 3);
        $this->assertSame([$introducer->id], $this->eligibleIds($lkPreview));
        $this->assertSame([$introducer->id], $this->eligibleIds($myPreview));
        $this->assertSame('50.00', $lkPreview['bonus_rate']);
        $this->assertSame('LKR', $lkPreview['currency_code']);
        $this->assertSame('5.00', $myPreview['bonus_rate']);
        $this->assertSame('MYR', $myPreview['currency_code']);
        $this->assertSame('5.00', $myPreview['payable_total']);

        $this->settlements()->generate($this->lk, 2026, 3, $this->admin);

        $lkAfter = $this->settlements()->preview($this->lk, 2026, 3);
        $myAfter = $this->settlements()->preview($my, 2026, 3);
        $this->assertSame([], $lkAfter['eligible_introducers']);
        $this->assertSame('50.00', $lkAfter['payable_total']);
        $this->assertSame([$introducer->id], $this->eligibleIds($myAfter));
        $this->assertSame('5.00', $myAfter['bonus_rate']);
        $this->assertSame('MYR', $myAfter['currency_code']);
        $this->assertSame(0, IntroducerBonusMonthlyBatch::query()->where('market_id', $my->id)->count());
        $this->assertSame(0, DB::table('supplier_settlement_batches')->count());
        $this->assertSame(0, DB::table('reseller_settlement_batches')->count());
    }

    public function test_concurrency_conflict_detection_leaves_unrelated_database_errors_alone(): void
    {
        $method = new \ReflectionMethod(IntroducerBonusMonthlySettlementService::class, 'isExpectedConcurrencyConflict');
        $service = $this->settlements();

        $this->assertTrue($method->invoke($service, $this->queryException('40001', 1213, 'Deadlock found when trying to get lock')));
        $this->assertTrue($method->invoke($service, $this->queryException('HY000', 1205, 'Lock wait timeout exceeded')));
        $this->assertFalse($method->invoke($service, $this->queryException('23000', 1062, 'Duplicate entry for key ibm_batch_market_period_unique')));
        $this->assertFalse($method->invoke($service, $this->queryException('42S22', 1054, 'Unknown column in field list')));
    }

    public function test_scheduled_command_generates_each_markets_previous_month_and_is_idempotent(): void
    {
        $introducer = $this->makeReseller('Scheduled', true);
        $child = $this->makeReseller('Direct Child');
        $this->refer($introducer, $child);
        $this->seedOrder($child, $this->lk, $this->lkr);

        $myr = $this->makeCurrency('MYR');
        $my = $this->makeMarket('my', 'Malaysia', $myr);
        app(IntroducerBonusService::class)->setIntroducerBonus($my, '5.00');

        Carbon::setTestNow(Carbon::parse('2026-09-30 17:00:00', 'UTC'));
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-30 17:00:00', 'UTC'));
        config(['feeder.settlement.scheduled_actor_user_id' => $this->admin->id]);

        try {
            $previewExit = Artisan::call('settlement:process-monthly-introducer-bonus');
            $previewOutput = Artisan::output();

            $this->assertSame(0, $previewExit);
            $this->assertStringContainsString('[LK] skipped period=August 2026', $previewOutput);
            $this->assertStringContainsString('[MY] skipped period=September 2026', $previewOutput);
            $this->assertStringNotContainsString('[LK] success', $previewOutput);
            $this->assertStringNotContainsString('[MY] FAILED', $previewOutput);
            $this->assertSame(0, IntroducerBonusMonthlyBatch::query()->count());

            Carbon::setTestNow(Carbon::parse('2026-04-01 00:30:00', 'Asia/Colombo'));
            CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-04-01 00:30:00', 'Asia/Colombo'));

            $exit = Artisan::call('settlement:process-monthly-introducer-bonus');
            $output = Artisan::output();

            $this->assertSame(0, $exit);
            $this->assertStringContainsString('[LK] success period=March 2026', $output);
            $this->assertStringContainsString('SCHEDULED', $output);
            $batch = IntroducerBonusMonthlyBatch::query()->where('market_id', $this->lk->id)->firstOrFail();
            $this->assertSame(2026, (int) $batch->period_year);
            $this->assertSame(3, (int) $batch->period_month);
            $this->assertSame(IntroducerBonusMonthlyBatch::GENERATION_SOURCE_SCHEDULED, $batch->generation_source);
            $this->assertSame(IntroducerBonusMonthlyBatch::STATUS_GENERATED, $batch->status);
            $this->assertSame('50.00', $batch->payable_total);
            $this->assertSame(0, IntroducerBonusPayment::query()->count());
            $generatedEvent = IntroducerBonusEvent::query()
                ->where('event_type', IntroducerBonusEvent::TYPE_GENERATED)
                ->first();
            $this->assertSame(
                IntroducerBonusMonthlyBatch::GENERATION_SOURCE_SCHEDULED,
                $generatedEvent?->payload['generation_source'] ?? null,
            );

            $payableBefore = $batch->payable_total;
            $lineCount = IntroducerBonusLine::query()->count();
            $again = Artisan::call('settlement:process-monthly-introducer-bonus');
            $againOutput = Artisan::output();

            $this->assertSame(0, $again);
            $this->assertStringContainsString('already exists', $againOutput);
            $this->assertStringContainsString('left unchanged', $againOutput);
            $this->assertSame(1, IntroducerBonusMonthlyBatch::query()->where('market_id', $this->lk->id)->count());
            $this->assertSame($payableBefore, $batch->fresh()->payable_total);
            $this->assertSame($lineCount, IntroducerBonusLine::query()->count());
            $this->assertSame(0, DB::table('supplier_settlement_batches')->count());
            $this->assertSame(0, DB::table('reseller_settlement_batches')->count());
        } finally {
            Carbon::setTestNow();
            CarbonImmutable::setTestNow();
        }
    }

    public function test_scheduled_command_fails_when_one_market_fails_and_when_the_lock_is_held(): void
    {
        $my = $this->makeMarket('my', 'Malaysia', $this->makeCurrency('MYR'));
        config(['feeder.settlement.scheduled_actor_user_id' => $this->admin->id]);
        Carbon::setTestNow(Carbon::parse('2026-04-01 00:30:00', 'Asia/Colombo'));
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-04-01 00:30:00', 'Asia/Colombo'));

        try {
            $exit = Artisan::call('settlement:process-monthly-introducer-bonus');
            $output = Artisan::output();

            $this->assertSame(1, $exit);
            $this->assertStringContainsString('[MY] FAILED', $output);
            $this->assertStringContainsString('[LK] skipped', $output);
            $this->assertStringNotContainsString('[MY] success', $output);
            $this->assertSame(0, IntroducerBonusMonthlyBatch::query()->where('market_id', $my->id)->count());

            app(IntroducerBonusService::class)->setIntroducerBonus($my, '5.00');
            $lock = Cache::lock(AdminIntroducerBonusMonthlyGenerationService::LOCK_NAME, 60);
            $this->assertTrue($lock->get());
            Cache::put(AdminIntroducerBonusMonthlyGenerationService::LOCK_NAME.':owner-meta', [
                'owner' => $lock->owner(),
                'pid' => getmypid(),
                'started_at' => gmdate('c'),
            ], 60);

            try {
                $busy = Artisan::call('settlement:process-monthly-introducer-bonus');
                $busyOutput = Artisan::output();
            } finally {
                $lock->release();
                Cache::forget(AdminIntroducerBonusMonthlyGenerationService::LOCK_NAME.':owner-meta');
            }

            $this->assertSame(1, $busy);
            $this->assertStringContainsString('already running', $busyOutput);
            $this->assertSame(0, IntroducerBonusMonthlyBatch::query()->count());
        } finally {
            Carbon::setTestNow();
            CarbonImmutable::setTestNow();
        }
    }

    public function test_invalid_generation_source_is_rejected_without_creating_a_batch(): void
    {
        $this->assertValidation(
            fn () => $this->settlements()->generate($this->lk, 2026, 3, $this->admin, 'REBUILT'),
            'generation_source',
        );
        $this->assertSame(0, IntroducerBonusMonthlyBatch::query()->count());
    }

    /**
     * @param  callable(): mixed  $callback
     */
    private function assertValidation(callable $callback, string $key): void
    {
        try {
            $callback();
            $this->fail('Expected a validation error for '.$key.'.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($key, $exception->errors());
        }
    }

    private function settlements(): IntroducerBonusMonthlySettlementService
    {
        return app(IntroducerBonusMonthlySettlementService::class);
    }

    private function generateSimpleBatch(): IntroducerBonusMonthlyBatch
    {
        [, $child] = $this->simplePair();
        $this->seedOrder($child, $this->lk, $this->lkr);

        return $this->settlements()->generate($this->lk, 2026, 3, $this->admin);
    }

    /**
     * @return array{0: User, 1: User}
     */
    private function simplePair(): array
    {
        $introducer = $this->makeReseller('Simple', true);
        $child = $this->makeReseller('Simple Child');
        $this->refer($introducer, $child);

        return [$introducer, $child];
    }

    /**
     * @param  array<string, mixed>  $statement
     * @return list<int>
     */
    private function eligibleIds(array $statement): array
    {
        return array_map(
            fn (array $row): int => (int) $row['introducer_user_id'],
            $statement['eligible_introducers']
        );
    }

    /**
     * @return list<int>
     */
    private function lineOrderIds(int $batchId): array
    {
        return IntroducerBonusLine::query()
            ->where('batch_id', $batchId)
            ->orderBy('order_id')
            ->pluck('order_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    private function makeCurrency(string $iso): Currency
    {
        return Currency::query()->create([
            'uuid' => UuidService::generate(),
            'iso_code' => $iso,
            'name' => $iso,
            'is_active' => true,
        ]);
    }

    private function makeMarket(string $code, string $name, Currency $currency): Market
    {
        return Market::query()->create([
            'uuid' => UuidService::generate(),
            'code' => $code,
            'name' => $name,
            'currency_id' => $currency->id,
            'is_active' => true,
            'market_number' => 1,
        ]);
    }

    private function makeReseller(string $name, bool $exception = false): User
    {
        return $this->makeUser($name, UserType::OWNER->value, UserStatus::ACTIVE->value, $this->resellerCompany->id, $exception);
    }

    private function makeUser(string $name, string $type, string $status, ?int $companyId = null, bool $exception = false): User
    {
        $user = User::query()->create([
            'uuid' => UuidService::generate(),
            'email' => Str::lower(Str::random(8)).'@example.test',
            'password' => 'secret',
            'user_type' => $type,
            'status' => $status,
            'company_id' => $companyId,
            'introducer_bonus_target_exception' => $exception,
        ]);

        UserProfile::query()->create([
            'user_id' => $user->id,
            'first_name' => $name,
            'last_name' => 'Reseller',
        ]);

        return $user;
    }

    private function makeReferralCode(User $user, string $code, bool $active, array $extra = []): ReferralCode
    {
        return ReferralCode::query()->create(array_merge([
            'uuid' => (string) Str::uuid(),
            'user_id' => $user->id,
            'code' => $code,
            'is_active' => $active,
        ], $extra));
    }

    /**
     * @param  callable(): void  $callback
     * @return list<string>
     */
    private function captureForUpdateTableOrder(callable $callback): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            $callback();
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $lockOrder = [];

        foreach ($queries as $query) {
            $sql = strtolower((string) ($query['query'] ?? ''));

            if (! str_contains($sql, 'for update')) {
                continue;
            }

            if (preg_match('/\bfrom\s+[`"]?markets[`"]?\b/', $sql) === 1) {
                $lockOrder[] = 'markets';

                continue;
            }

            if (preg_match('/\bfrom\s+[`"]?introducer_bonus_monthly_batches[`"]?\b/', $sql) === 1) {
                $lockOrder[] = 'introducer_bonus_monthly_batches';
            }
        }

        return $lockOrder;
    }

    /**
     * @param  list<string>  $lockOrder
     */
    private function assertMarketLockedBeforeBatch(array $lockOrder, string $operation): void
    {
        $marketIndex = array_search('markets', $lockOrder, true);
        $batchIndex = array_search('introducer_bonus_monthly_batches', $lockOrder, true);

        $this->assertNotFalse($marketIndex, 'Expected a markets FOR UPDATE lock during '.$operation.'.');
        $this->assertNotFalse($batchIndex, 'Expected an introducer bonus batch FOR UPDATE lock during '.$operation.'.');
        $this->assertLessThan(
            $batchIndex,
            $marketIndex,
            ucfirst($operation).' must lock markets before introducer_bonus_monthly_batches. Observed: '.implode(' → ', $lockOrder)
        );
    }

    private function queryException(string $sqlState, int $driverCode, string $message): QueryException
    {
        $previous = new \PDOException($message);
        $previous->errorInfo = [$sqlState, $driverCode, $message];

        return new QueryException('mysql', 'select 1', [], $previous);
    }

    private function refer(User $parent, User $child): ReferralRelationship
    {
        return ReferralRelationship::query()->create([
            'uuid' => (string) Str::uuid(),
            'parent_user_id' => $parent->id,
            'child_user_id' => $child->id,
        ]);
    }

    /**
     * @return list<int>
     */
    private function seedQualifyingOrders(User $reseller, Market $market, Currency $currency, int $count, string $confirmedAt): array
    {
        if ($count < 1) {
            return [];
        }

        $now = now();
        $rows = [];
        for ($index = 0; $index < $count; $index++) {
            $rows[] = [
                'reseller_id' => $reseller->id,
                'market_id' => $market->id,
                'currency_id' => $currency->id,
                'order_number' => 'OWN-'.$reseller->id.'-'.$index,
                'status' => 'DELIVERED',
                'currency_code_snapshot' => $currency->iso_code,
                'confirmed_at' => '2026-01-01 00:00:00',
                'delivered_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        $before = (int) DB::table('orders')->max('id');
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('orders')->insert($chunk);
        }

        $orderIds = DB::table('orders')->where('id', '>', $before)->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
        $importId = (int) DB::table('courier_receipt_imports')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'courier_service_id' => $this->courierServiceId,
            'status' => 'CONFIRMED',
            'confirmed_at' => $confirmedAt,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $shipments = [];
        $receiptRows = [];
        foreach ($orderIds as $orderId) {
            $shipments[] = [
                'uuid' => (string) Str::uuid(),
                'order_id' => $orderId,
                'courier_service_id' => $this->courierServiceId,
                'tracking_number' => 'TRK'.$orderId,
            ];
        }
        foreach (array_chunk($shipments, 200) as $chunk) {
            DB::table('shipments')->insert($chunk);
        }

        $shipmentIds = DB::table('shipments')->whereIn('order_id', $orderIds)->pluck('id', 'order_id');
        foreach ($orderIds as $orderId) {
            $receiptRows[] = [
                'courier_receipt_import_id' => $importId,
                'normalized_tracking_number' => 'TRK'.$orderId,
                'match_result' => 'MATCHED',
                'matched_order_id' => $orderId,
                'matched_shipment_id' => (int) $shipmentIds[$orderId],
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        foreach (array_chunk($receiptRows, 200) as $chunk) {
            DB::table('courier_receipt_import_rows')->insert($chunk);
        }

        return $orderIds;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function seedOrder(User $reseller, Market $market, Currency $currency, array $options = []): int
    {
        $now = now();
        $orderId = (int) DB::table('orders')->insertGetId([
            'reseller_id' => $reseller->id,
            'market_id' => $market->id,
            'currency_id' => $currency->id,
            'order_number' => $options['order_number'] ?? ('ORD-'.Str::lower(Str::random(8))),
            'status' => $options['status'] ?? 'DELIVERED',
            'currency_code_snapshot' => $options['currency_code'] ?? $currency->iso_code,
            'confirmed_at' => $options['order_confirmed_at'] ?? null,
            'delivered_at' => $options['delivered_at'] ?? null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $tracking = 'TRK'.$orderId;
        $shipmentId = (int) DB::table('shipments')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'order_id' => $orderId,
            'courier_service_id' => $this->courierServiceId,
            'tracking_number' => $tracking,
        ]);
        $importId = (int) DB::table('courier_receipt_imports')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'courier_service_id' => $this->courierServiceId,
            'status' => $options['import_status'] ?? 'CONFIRMED',
            'confirmed_at' => ($options['import_status'] ?? 'CONFIRMED') === 'CONFIRMED'
                ? ($options['confirmed_at'] ?? '2026-03-15 10:00:00')
                : null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('courier_receipt_import_rows')->insert([
            'courier_receipt_import_id' => $importId,
            'normalized_tracking_number' => ($options['consistent'] ?? true) ? $tracking : 'BAD'.$orderId,
            'match_result' => $options['match_result'] ?? 'MATCHED',
            'matched_order_id' => $orderId,
            'matched_shipment_id' => $shipmentId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $orderId;
    }
}

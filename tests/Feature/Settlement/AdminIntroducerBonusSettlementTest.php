<?php

namespace Tests\Feature\Settlement;

use App\Models\User;
use Feeder\Core\Authorization\Menu\AdminMenu;
use Feeder\Core\Authorization\Services\PermissionService;
use Feeder\Core\Contracts\PermissionServiceInterface;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Enums\UserType;
use Feeder\Core\Models\Company;
use Feeder\Core\Models\Currency;
use Feeder\Core\Models\IntroducerBonusEvent;
use Feeder\Core\Models\IntroducerBonusMonthlyBatch;
use Feeder\Core\Models\IntroducerBonusPayment;
use Feeder\Core\Models\Market;
use Feeder\Core\Models\Portal;
use Feeder\Core\Models\ReferralCode;
use Feeder\Core\Models\ReferralRelationship;
use Feeder\Core\Models\UserProfile;
use Feeder\Core\Services\IntroducerBonus\IntroducerBonusMonthlySettlementService;
use Feeder\Core\Services\IntroducerBonusService;
use Feeder\Core\Services\UuidService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Mockery;
use Tests\Support\UsesIsolatedSqliteIntroducerBonusDatabase;
use Tests\TestCase;

class AdminIntroducerBonusSettlementTest extends TestCase
{
    use UsesIsolatedSqliteIntroducerBonusDatabase;

    /** @var list<string> */
    private array $allowedPermissions = [];

    private User $admin;

    private User $reseller;

    private Currency $lkr;

    private Market $lk;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpIsolatedSqliteIntroducerBonusDatabase();
        config(['cache.default' => 'array']);

        $portal = Portal::query()->create(['code' => 'RESELLER', 'name' => 'Reseller']);
        $company = Company::query()->create([
            'uuid' => UuidService::generate(),
            'name' => 'Profile Reseller',
            'portal_id' => $portal->id,
            'status' => 'ACTIVE',
        ]);
        $this->admin = $this->makeUser('Admin', UserType::SUPER_ADMIN->value, null);
        $this->reseller = $this->makeUser('Profile', UserType::OWNER->value, $company->id);
        $this->lkr = Currency::query()->create([
            'uuid' => UuidService::generate(),
            'iso_code' => 'LKR',
            'name' => 'Sri Lankan Rupee',
            'is_active' => true,
        ]);
        $this->lk = Market::query()->create([
            'uuid' => UuidService::generate(),
            'code' => 'lk',
            'name' => 'Sri Lanka',
            'currency_id' => $this->lkr->id,
            'is_active' => true,
        ]);
        app(IntroducerBonusService::class)->setIntroducerBonus($this->lk, '50.00');
    }

    public function test_menu_adds_introducer_bonus_without_changing_reseller_settlement_children(): void
    {
        $introducer = null;
        $resellerChildren = [];

        foreach (AdminMenu::build()->getSections() as $section) {
            foreach ($section->getItems() as $item) {
                if ($item->getTitle() === 'Introducer Bonus') {
                    $introducer = $item;
                }
                if ($item->getTitle() === 'Reseller Settlement') {
                    foreach ($item->getChildren() as $child) {
                        $resellerChildren[] = $child->getTitle();
                    }
                }
            }
        }

        $this->assertNotNull($introducer);
        $this->assertSame('settlements.introducer-bonus.batches', $introducer->getRoute());
        $children = $introducer->getChildren();
        $this->assertSame(
            ['Bonus Generations', 'Bonus Settlements'],
            array_map(static fn ($child) => $child->getTitle(), $children),
        );
        $this->assertSame('settlements.introducer-bonus.monthly-generation', $children[0]->getRoute());
        $this->assertSame('settlements.introducer-bonus.batches', $children[1]->getRoute());
        $this->assertSame(['Payment Batches', 'Plus Report', 'Minus Report'], $resellerChildren);
        $this->assertNotContains('Daily Generation', $resellerChildren);

        foreach (AdminMenu::build()->getSections() as $section) {
            foreach ($section->getItems() as $item) {
                $this->assertNotSame('Introducer Bonus Generation', $item->getTitle());
            }
        }
    }

    public function test_pages_require_view_permission(): void
    {
        $this->get(route('settlements.introducer-bonus.batches'))
            ->assertRedirect(route('login', absolute: false));

        $this->get(route('settlements.introducer-bonus.batches.preview'))
            ->assertRedirect(route('login', absolute: false));

        $this->get(route('settlements.introducer-bonus.resellers.show', $this->reseller->uuid))
            ->assertRedirect(route('login', absolute: false));

        $this->allowPermissions(['dashboard.view', 'resellers.financial.update']);

        $this->actingAs($this->admin)
            ->get(route('settlements.introducer-bonus.batches'))
            ->assertForbidden();

        $this->actingAs($this->admin)
            ->post(route('settlements.introducer-bonus.batches.generate'), [
                'market_uuid' => $this->lk->uuid,
                'period_year' => 2026,
                'period_month' => 3,
                'confirm_generate' => '1',
            ])
            ->assertForbidden();

        $this->assertSame(0, IntroducerBonusMonthlyBatch::query()->count());
    }

    public function test_view_permission_renders_the_batch_screen_without_generation_controls(): void
    {
        $this->allowPermissions(['settlements.introducer_bonus.view', 'dashboard.view']);

        $this->actingAs($this->admin)
            ->get(route('settlements.introducer-bonus.batches'))
            ->assertOk()
            ->assertSee('id="introducerBonusBatchesPage"', false)
            ->assertSee('No introducer bonus batches found')
            ->assertSee('No introducer bonus settlements found')
            ->assertDontSee('id="introducerBonusPreviewCard"', false);

        $this->actingAs($this->admin)
            ->get(route('settlements.introducer-bonus.resellers.show', $this->reseller->uuid))
            ->assertOk()
            ->assertSee('id="introducerBonusResellerDetailPage"', false)
            ->assertSee('This reseller has no persisted introducer bonus lines.', false);

        $this->actingAs($this->admin)
            ->post(route('settlements.introducer-bonus.batches.preview'), [
                'market_uuid' => $this->lk->uuid,
                'period_year' => 2026,
                'period_month' => 3,
            ])
            ->assertForbidden();

        $this->actingAs($this->admin)
            ->get(route('settlements.introducer-bonus.batches.preview'))
            ->assertForbidden();
    }

    public function test_unfiltered_batch_history_includes_earlier_months_newest_first(): void
    {
        $older = $this->insertBatch(2024, 11, 'IBM-LK-202411');
        $middle = $this->insertBatch(2025, 1, 'IBM-LK-202501');
        $newer = $this->insertBatch(2026, 3, 'IBM-LK-202603');
        $myr = Currency::query()->create([
            'uuid' => UuidService::generate(),
            'iso_code' => 'MYR',
            'name' => 'Malaysian Ringgit',
            'is_active' => true,
        ]);
        $my = Market::query()->create([
            'uuid' => UuidService::generate(),
            'code' => 'my',
            'name' => 'Malaysia',
            'currency_id' => $myr->id,
            'is_active' => true,
        ]);
        $sameMonth = $this->insertBatch(2026, 3, 'IBM-MY-202603', $my, 'MYR');

        $this->allowPermissions(['settlements.introducer_bonus.view', 'dashboard.view']);
        $index = $this->actingAs($this->admin)->get(route('settlements.introducer-bonus.batches'));
        $index->assertOk();
        $index->assertDontSee('id="introducerBonusBatchesEmptyState"', false);
        $this->assertBatchOrder($index->getContent(), [
            $sameMonth->batch_number,
            $newer->batch_number,
            $middle->batch_number,
            $older->batch_number,
        ]);

        $this->allowPermissions([
            'settlements.introducer_bonus.view',
            'settlements.introducer_bonus.generate',
            'dashboard.view',
        ]);
        $preview = $this->actingAs($this->admin)->get(route('settlements.introducer-bonus.batches.preview', [
            'market_uuid' => $this->lk->uuid,
            'period_year' => 2026,
            'period_month' => 3,
        ]));
        $preview->assertOk();
        $preview->assertSee('id="introducerBonusPreview"', false);
        $preview->assertDontSee('id="introducerBonusMarket"', false);
        $preview->assertDontSee('id="introducerBonusBatchSearch"', false);
        $preview->assertDontSee('>Batch number<', false);
        $preview->assertSee('No eligible introducer has a payable team order for this month.', false);
        $this->assertBatchOrder($preview->getContent(), [
            $sameMonth->batch_number,
            $newer->batch_number,
            $middle->batch_number,
            $older->batch_number,
        ]);
    }

    public function test_batch_pagination_returns_the_requested_page_and_keeps_filters(): void
    {
        $this->allowPermissions([
            'settlements.introducer_bonus.view',
            'settlements.introducer_bonus.generate',
            'dashboard.view',
        ]);

        for ($year = 2001; $year <= 2021; $year++) {
            $this->insertBatch($year, 1, sprintf('KEEP-%04d', $year));
        }
        $myr = Currency::query()->create([
            'uuid' => UuidService::generate(),
            'iso_code' => 'MYR',
            'name' => 'Malaysian Ringgit',
            'is_active' => true,
        ]);
        $my = Market::query()->create([
            'uuid' => UuidService::generate(),
            'code' => 'my',
            'name' => 'Malaysia',
            'currency_id' => $myr->id,
            'is_active' => true,
        ]);
        $this->insertBatch(2020, 6, 'OTHER-2020', $my, 'MYR');

        $first = $this->actingAs($this->admin)->get(route('settlements.introducer-bonus.batches.preview', [
            'batch_market_uuid' => $this->lk->uuid,
        ]));
        $first->assertOk();
        $first->assertSee('KEEP-2021', false);
        $first->assertSee('KEEP-2002', false);
        $first->assertDontSee('KEEP-2001', false);
        $first->assertDontSee('OTHER-2020', false);
        $first->assertSee('batches_page=2', false);
        $first->assertSee('batch_market_uuid='.$this->lk->uuid, false);
        $this->assertDoesNotMatchRegularExpression('/(?:\?|&(?:amp;)?)page=2(?:&|"|&amp;)/', $first->getContent());

        $ignoredPage = $this->actingAs($this->admin)->get(route('settlements.introducer-bonus.batches.preview', [
            'page' => 2,
            'batch_market_uuid' => $this->lk->uuid,
        ]));
        $ignoredPage->assertOk();
        $ignoredPage->assertSee('KEEP-2021', false);
        $ignoredPage->assertDontSee('KEEP-2001', false);

        $second = $this->actingAs($this->admin)->get(route('settlements.introducer-bonus.batches.preview', [
            'batch_market_uuid' => $this->lk->uuid,
            'batches_page' => 2,
        ]));
        $second->assertOk();
        $second->assertSee('KEEP-2001', false);
        $second->assertDontSee('KEEP-2021', false);
        $second->assertDontSee('OTHER-2020', false);
        $second->assertSee('batch_market_uuid='.$this->lk->uuid, false);
        $second->assertSee('batches_page=1', false);
    }

    public function test_batch_filter_limits_history_and_clearing_restores_it(): void
    {
        $this->allowPermissions([
            'settlements.introducer_bonus.view',
            'settlements.introducer_bonus.generate',
            'dashboard.view',
        ]);
        $this->insertBatch(2024, 5, 'IBM-LK-202405');
        $this->insertBatch(2026, 3, 'IBM-LK-202603');
        $this->insertBatch(2019, 8, 'IBM-LK-PAID', null, 'LKR', IntroducerBonusMonthlyBatch::STATUS_PAID);

        $filtered = $this->actingAs($this->admin)->get(route('settlements.introducer-bonus.batches.preview', [
            'batch_period_year' => 2024,
        ]));
        $filtered->assertOk();
        $filtered->assertSee('IBM-LK-202405', false);
        $filtered->assertDontSee('IBM-LK-202603', false);
        $filtered->assertDontSee('IBM-LK-PAID', false);
        $clearUrl = route('settlements.introducer-bonus.batches.preview');
        $this->assertMatchesRegularExpression(
            '/href="'.preg_quote($clearUrl, '/').'"[^>]*id="introducerBonusBatchFilterClear"/',
            $filtered->getContent()
        );

        $paid = $this->actingAs($this->admin)->get(route('settlements.introducer-bonus.batches.preview', [
            'batch_status' => IntroducerBonusMonthlyBatch::STATUS_PAID,
        ]));
        $paid->assertOk();
        $paid->assertSee('IBM-LK-PAID', false);
        $paid->assertDontSee('IBM-LK-202603', false);
        $paid->assertDontSee('IBM-LK-202405', false);

        $empty = $this->actingAs($this->admin)->get(route('settlements.introducer-bonus.batches.preview', [
            'batch_period_year' => 2099,
        ]));
        $empty->assertOk();
        $empty->assertSee('id="introducerBonusBatchesEmptyState"', false);
        $empty->assertSee('No introducer bonus batches match the current filters.', false);
        $empty->assertDontSee('IBM-LK-202603', false);

        $cleared = $this->actingAs($this->admin)->get($clearUrl);
        $cleared->assertOk();
        $cleared->assertSee('IBM-LK-202405', false);
        $cleared->assertSee('IBM-LK-202603', false);
        $cleared->assertSee('IBM-LK-PAID', false);
        $cleared->assertDontSee('id="introducerBonusBatchesEmptyState"', false);
    }

    public function test_generated_introducer_leaves_only_the_selected_month(): void
    {
        $this->allowPermissions([
            'settlements.introducer_bonus.view',
            'settlements.introducer_bonus.generate',
            'dashboard.view',
        ]);
        $child = $this->makeUser('Child', UserType::OWNER->value, $this->reseller->company_id, true);
        $this->reseller->forceFill(['introducer_bonus_target_exception' => true])->save();
        ReferralRelationship::query()->create([
            'uuid' => (string) Str::uuid(),
            'parent_user_id' => $this->reseller->id,
            'child_user_id' => $child->id,
        ]);
        $this->seedOrder($child->id, '2026-03-15 10:00:00');
        $this->seedOrder($child->id, '2026-04-15 10:00:00');

        $this->actingAs($this->admin)
            ->post(route('settlements.introducer-bonus.batches.preview'), [
                'market_uuid' => $this->lk->uuid,
                'period_year' => 2026,
                'period_month' => 3,
            ])
            ->assertOk()
            ->assertSee('id="introducerBonusEligibleIntroducers"', false)
            ->assertSee('Profile Reseller', false)
            ->assertSee('id="introducerBonusGenerateForm"', false);

        $this->actingAs($this->admin)
            ->post(route('settlements.introducer-bonus.batches.generate'), [
                'market_uuid' => $this->lk->uuid,
                'period_year' => 2026,
                'period_month' => 3,
            ])
            ->assertSessionHasErrors('confirm_generate');
        $this->assertSame(0, IntroducerBonusMonthlyBatch::query()->count());

        $this->actingAs($this->admin)
            ->post(route('settlements.introducer-bonus.batches.preview'), [
                'market_uuid' => $this->lk->uuid,
                'period_year' => 2026,
                'period_month' => 3,
            ])
            ->assertOk()
            ->assertSee('Profile Reseller', false);

        $this->actingAs($this->admin)
            ->post(route('settlements.introducer-bonus.batches.generate'), [
                'market_uuid' => $this->lk->uuid,
                'period_year' => 2026,
                'period_month' => 3,
                'confirm_generate' => '1',
            ])
            ->assertRedirect();
        $this->assertSame(1, IntroducerBonusMonthlyBatch::query()->count());

        $this->actingAs($this->admin)
            ->post(route('settlements.introducer-bonus.batches.preview'), [
                'market_uuid' => $this->lk->uuid,
                'period_year' => 2026,
                'period_month' => 3,
            ])
            ->assertOk()
            ->assertSee('Eligible introducers for this month already have a generated bonus batch.', false)
            ->assertDontSee('id="introducerBonusEligibleIntroducers"', false)
            ->assertDontSee('id="introducerBonusGenerateForm"', false)
            ->assertSee('Profile Reseller', false)
            ->assertSee('id="introducerBonusResellerSettlements"', false);

        $this->actingAs($this->admin)
            ->post(route('settlements.introducer-bonus.batches.preview'), [
                'market_uuid' => $this->lk->uuid,
                'period_year' => 2026,
                'period_month' => 4,
            ])
            ->assertOk()
            ->assertSee('id="introducerBonusEligibleIntroducers"', false)
            ->assertSee('Profile Reseller', false)
            ->assertSee('id="introducerBonusGenerateForm"', false);
    }

    public function test_generate_permission_previews_and_generates_one_batch(): void
    {
        $this->allowPermissions([
            'settlements.introducer_bonus.view',
            'settlements.introducer_bonus.generate',
            'dashboard.view',
        ]);
        $child = $this->makeUser('Child', UserType::OWNER->value, $this->reseller->company_id, true);
        $this->reseller->forceFill(['introducer_bonus_target_exception' => true])->save();
        ReferralRelationship::query()->create([
            'uuid' => (string) Str::uuid(),
            'parent_user_id' => $this->reseller->id,
            'child_user_id' => $child->id,
        ]);
        $orderId = $this->seedOrder($child->id);

        $this->actingAs($this->admin)
            ->post(route('settlements.introducer-bonus.batches.preview'), [
                'market_uuid' => $this->lk->uuid,
                'period_year' => 2026,
                'period_month' => 3,
            ])
            ->assertOk()
            ->assertSee('id="introducerBonusPreview"', false)
            ->assertSee('Profile Reseller')
            ->assertSee('50.00 LKR');

        $this->actingAs($this->admin)
            ->post(route('settlements.introducer-bonus.batches.generate'), [
                'market_uuid' => $this->lk->uuid,
                'period_year' => 2026,
                'period_month' => 3,
            ])
            ->assertSessionHasErrors('confirm_generate');
        $this->assertSame(0, IntroducerBonusMonthlyBatch::query()->count());

        $this->actingAs($this->admin)
            ->post(route('settlements.introducer-bonus.batches.generate'), [
                'market_uuid' => $this->lk->uuid,
                'period_year' => 2026,
                'period_month' => 3,
                'confirm_generate' => '1',
            ])
            ->assertRedirect();

        $batch = IntroducerBonusMonthlyBatch::query()->firstOrFail();
        $this->assertSame('50.00', $batch->payable_total);
        $this->assertSame(IntroducerBonusMonthlyBatch::GENERATION_SOURCE_MANUAL, $batch->generation_source);
        $this->assertSame($orderId, (int) $batch->lines()->value('order_id'));

        $this->actingAs($this->admin)
            ->get(route('settlements.introducer-bonus.batches.show', $batch))
            ->assertOk()
            ->assertSee('id="introducerBonusBatchDetailPage"', false)
            ->assertSee('id="introducerBonusRebuildForm"', false)
            ->assertDontSee('id="introducerBonusPaymentForm"', false);

        $this->actingAs($this->admin)
            ->post(route('settlements.introducer-bonus.batches.payment', $batch), [
                'amount' => '50.00',
                'currency_code' => 'LKR',
                'paid_on' => '2026-04-01',
                'reference' => 'SHOULD-NOT-POST',
                'confirm_payment' => '1',
            ])
            ->assertForbidden();
        $this->assertSame(0, IntroducerBonusPayment::query()->count());
    }

    public function test_payment_permission_records_only_the_exact_full_amount(): void
    {
        $this->allowPermissions([
            'settlements.introducer_bonus.view',
            'settlements.introducer_bonus.generate',
            'settlements.introducer_bonus.payments.record',
            'dashboard.view',
        ]);
        $batch = $this->generatedBatch();

        $this->actingAs($this->admin)
            ->get(route('settlements.introducer-bonus.batches.show', $batch))
            ->assertOk()
            ->assertSee('id="introducerBonusPaymentForm"', false);

        $this->actingAs($this->admin)
            ->from(route('settlements.introducer-bonus.batches.show', $batch))
            ->post(route('settlements.introducer-bonus.batches.payment', $batch), [
                'amount' => '10.00',
                'currency_code' => 'LKR',
                'paid_on' => '2026-04-01',
                'reference' => 'PARTIAL',
                'confirm_payment' => '1',
            ])
            ->assertRedirect()
            ->assertSessionHasErrors('amount');
        $this->assertSame(0, IntroducerBonusPayment::query()->count());

        $this->actingAs($this->admin)
            ->post(route('settlements.introducer-bonus.batches.payment', $batch), [
                'amount' => '50.00',
                'currency_code' => 'LKR',
                'paid_on' => '2026-04-01',
                'reference' => 'BANK-100',
                'confirm_payment' => '1',
            ])
            ->assertRedirect(route('settlements.introducer-bonus.batches.show', $batch));

        $this->assertSame(1, IntroducerBonusPayment::query()->count());

        $this->actingAs($this->admin)
            ->get(route('settlements.introducer-bonus.batches.show', $batch))
            ->assertOk()
            ->assertSee('id="introducerBonusPaymentRecord"', false)
            ->assertSee('BANK-100')
            ->assertDontSee('id="introducerBonusRebuildForm"', false)
            ->assertDontSee('id="introducerBonusPaymentForm"', false);
    }

    public function test_generation_page_previews_the_previous_month_without_a_date_picker(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-04-15 12:00:00', 'Asia/Colombo'));
        \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-04-15 12:00:00', 'Asia/Colombo'));

        try {
            $this->allowPermissions([
                'settlements.introducer_bonus.view',
                'settlements.introducer_bonus.generate',
                'dashboard.view',
            ]);
            $child = $this->makeUser('Child', UserType::OWNER->value, $this->reseller->company_id);
            $this->reseller->forceFill(['introducer_bonus_target_exception' => true])->save();
            ReferralRelationship::query()->create([
                'uuid' => (string) Str::uuid(),
                'parent_user_id' => $this->reseller->id,
                'child_user_id' => $child->id,
            ]);
            $this->seedOrder($child->id);

            $this->actingAs($this->admin)
                ->get(route('settlements.introducer-bonus.monthly-generation'))
                ->assertOk()
                ->assertSee('Generate Monthly Bonuses', false)
                ->assertSee('March 2026', false)
                ->assertSee('Profile Reseller', false)
                ->assertSee('Target exception applied', false)
                ->assertSee('50.00', false)
                ->assertSee('LKR', false)
                ->assertSee('Not recorded', false)
                ->assertDontSee('name="period_month"', false)
                ->assertDontSee('name="settlement_date"', false)
                ->assertDontSee('type="date"', false);
        } finally {
            \Carbon\Carbon::setTestNow();
            \Carbon\CarbonImmutable::setTestNow();
        }
    }

    public function test_reseller_settlement_keeps_generated_and_paid_amounts_separate(): void
    {
        $this->allowPermissions([
            'settlements.introducer_bonus.view',
            'settlements.introducer_bonus.generate',
            'settlements.introducer_bonus.payments.record',
            'dashboard.view',
        ]);
        $batch = $this->generatedBatch();

        $this->actingAs($this->admin)
            ->get(route('settlements.introducer-bonus.batches'))
            ->assertOk()
            ->assertSee('id="introducerBonusResellerStatus-'.$this->reseller->id.'-LKR"', false)
            ->assertSee('Unpaid', false)
            ->assertSee('50.00', false);

        $this->actingAs($this->admin)
            ->get(route('settlements.introducer-bonus.batches', [
                'reseller_search' => 'Missing Person',
            ]))
            ->assertOk()
            ->assertSee('id="introducerBonusResellerEmptyState"', false)
            ->assertDontSee('Profile Reseller', false);

        $this->actingAs($this->admin)
            ->post(route('settlements.introducer-bonus.batches.payment', $batch), [
                'amount' => '50.00',
                'currency_code' => 'LKR',
                'paid_on' => '2026-04-02',
                'reference' => 'BANK-200',
                'confirm_payment' => '1',
            ])
            ->assertRedirect();

        $this->actingAs($this->admin)
            ->post(route('settlements.introducer-bonus.batches.payment', $batch), [
                'amount' => '50.00',
                'currency_code' => 'LKR',
                'paid_on' => '2026-04-03',
                'reference' => 'BANK-201',
                'confirm_payment' => '1',
            ])
            ->assertSessionHasErrors('payment');
        $this->assertSame(1, IntroducerBonusPayment::query()->count());

        $this->actingAs($this->admin)
            ->get(route('settlements.introducer-bonus.resellers.show', $this->reseller->uuid))
            ->assertOk()
            ->assertSee($batch->batch_number, false)
            ->assertSee('Target exception applied', false)
            ->assertSee('50.00', false)
            ->assertSee('BANK-200', false)
            ->assertSee('id="introducerBonusResellerBatchStatus-'.$batch->batch_number.'"', false)
            ->assertSee('Paid', false)
            ->assertSee('2026-04-02', false);

        $this->actingAs($this->admin)
            ->get(route('settlements.introducer-bonus.batches'))
            ->assertOk()
            ->assertSee('Paid', false);
    }

    public function test_target_exception_uses_its_own_permission_and_profile_issues_a_referral_link(): void
    {
        $this->allowPermissions(['resellers.view', 'resellers.financial.update', 'dashboard.view']);

        $this->actingAs($this->admin)
            ->post(route('resellers.introducer-bonus-exception.update', $this->reseller), [
                'introducer_bonus_target_exception' => '1',
            ])
            ->assertForbidden();
        $this->assertFalse($this->reseller->fresh()->introducer_bonus_target_exception);
        $this->assertSame(0, IntroducerBonusEvent::query()->count());

        $this->allowPermissions([
            'resellers.view',
            'resellers.introducer_bonus_exception.update',
            'dashboard.view',
        ]);

        $this->actingAs($this->admin)
            ->get(route('resellers.show', $this->reseller))
            ->assertOk()
            ->assertSee('id="introducerBonusTargetExceptionForm"', false)
            ->assertSee('/auth/register?ref=', false);

        $this->assertNotNull(ReferralCode::query()->where('user_id', $this->reseller->id)->first());
        $this->assertSame(0, ReferralRelationship::query()->count());

        $this->actingAs($this->admin)
            ->post(route('resellers.introducer-bonus-exception.update', $this->reseller), [
                'introducer_bonus_target_exception' => '1',
            ])
            ->assertRedirect(route('resellers.show', $this->reseller));

        $fresh = $this->reseller->fresh();
        $this->assertTrue($fresh->introducer_bonus_target_exception);
        $this->assertSame($this->admin->id, (int) $fresh->introducer_bonus_target_exception_updated_by);
        $this->assertSame(1, IntroducerBonusEvent::query()->where('event_type', IntroducerBonusEvent::TYPE_TARGET_EXCEPTION_UPDATED)->count());
        $this->assertSame(0, IntroducerBonusMonthlyBatch::query()->count());
        $this->assertSame(0, IntroducerBonusPayment::query()->count());
    }

    public function test_profile_restores_a_soft_deleted_referral_code_and_shows_its_status(): void
    {
        $this->allowPermissions(['resellers.view', 'dashboard.view']);

        $activeCode = ReferralCode::query()->create([
            'uuid' => (string) Str::uuid(),
            'user_id' => $this->reseller->id,
            'code' => 'KEEPCODE',
            'is_active' => true,
        ]);
        $child = $this->makeUser('Child', UserType::OWNER->value, $this->reseller->company_id);
        $relationship = ReferralRelationship::query()->create([
            'uuid' => (string) Str::uuid(),
            'parent_user_id' => $this->reseller->id,
            'child_user_id' => $child->id,
            'source_referral_code_id' => $activeCode->id,
        ]);
        $activeCode->delete();

        $this->actingAs($this->admin)
            ->get(route('resellers.show', $this->reseller))
            ->assertOk()
            ->assertSee('/auth/register?ref='.urlencode('KEEPCODE'), false)
            ->assertDontSee('Not Created', false)
            ->assertDontSee('Unavailable', false)
            ->assertSee('mt-1 fs-14 fw-normal d-inline-block default-badge">', false);

        $restored = ReferralCode::withTrashed()->find($activeCode->id);
        $this->assertNotNull($restored);
        $this->assertNull($restored->deleted_at);
        $this->assertTrue($restored->is_active);
        $this->assertSame('KEEPCODE', $restored->code);
        $this->assertSame($this->reseller->id, (int) $restored->user_id);
        $this->assertSame(1, ReferralCode::withTrashed()->where('user_id', $this->reseller->id)->count());
        $this->assertSame($activeCode->id, (int) $relationship->fresh()->source_referral_code_id);

        $response = $this->actingAs($this->admin)->get(route('resellers.show', $this->reseller));
        $this->assertMatchesRegularExpression(
            '/mt-1 fs-14 fw-normal d-inline-block default-badge">\s*Active\s*</',
            $response->getContent()
        );

        $inactiveOwner = $this->makeUser('Inactive Code', UserType::OWNER->value, $this->reseller->company_id);
        $inactiveCode = ReferralCode::query()->create([
            'uuid' => (string) Str::uuid(),
            'user_id' => $inactiveOwner->id,
            'code' => 'STAYSOFF',
            'is_active' => false,
            'deactivated_at' => '2026-02-03 04:05:06',
        ]);
        $inactiveCode->delete();

        $inactiveResponse = $this->actingAs($this->admin)->get(route('resellers.show', $inactiveOwner));
        $inactiveResponse->assertOk();
        $inactiveResponse->assertSee('/auth/register?ref='.urlencode('STAYSOFF'), false);
        $inactiveResponse->assertDontSee('Not Created', false);
        $this->assertMatchesRegularExpression(
            '/mt-1 fs-14 fw-normal d-inline-block default-badge">\s*Inactive\s*</',
            $inactiveResponse->getContent()
        );
        $this->assertFalse((bool) ReferralCode::withTrashed()->find($inactiveCode->id)?->is_active);
        $this->assertNull(ReferralCode::withTrashed()->find($inactiveCode->id)?->deleted_at);

        $pending = $this->makeUser('Pending', UserType::OWNER->value, $this->reseller->company_id);
        $pending->forceFill(['status' => UserStatus::PENDING->value])->save();
        $pendingCode = ReferralCode::query()->create([
            'uuid' => (string) Str::uuid(),
            'user_id' => $pending->id,
            'code' => 'STILLGONE',
            'is_active' => false,
        ]);
        $pendingCode->delete();

        $pendingResponse = $this->actingAs($this->admin)->get(route('resellers.show', $pending));
        $pendingResponse->assertOk();
        $pendingResponse->assertDontSee('Not Created', false);
        $pendingResponse->assertDontSee('/auth/register?ref='.urlencode('STILLGONE'), false);
        $this->assertMatchesRegularExpression(
            '/mt-1 fs-14 fw-normal d-inline-block default-badge">\s*Unavailable\s*</',
            $pendingResponse->getContent()
        );
        $this->assertNotNull(ReferralCode::withTrashed()->find($pendingCode->id)?->deleted_at);
    }

    private function generatedBatch(): IntroducerBonusMonthlyBatch
    {
        $child = $this->makeUser('Payable', UserType::OWNER->value, $this->reseller->company_id);
        $this->reseller->forceFill(['introducer_bonus_target_exception' => true])->save();
        ReferralRelationship::query()->create([
            'uuid' => (string) Str::uuid(),
            'parent_user_id' => $this->reseller->id,
            'child_user_id' => $child->id,
        ]);
        $this->seedOrder($child->id);

        return app(IntroducerBonusMonthlySettlementService::class)
            ->generate($this->lk, 2026, 3, $this->admin);
    }

    private function seedOrder(int $resellerId, string $confirmedAt = '2026-03-15 10:00:00'): int
    {
        $courierId = (int) DB::table('courier_services')->insertGetId([]);
        $orderId = (int) DB::table('orders')->insertGetId([
            'reseller_id' => $resellerId,
            'market_id' => $this->lk->id,
            'currency_id' => $this->lkr->id,
            'order_number' => 'UI-'.$resellerId.'-'.Str::lower(Str::random(4)),
            'status' => 'DELIVERED',
            'currency_code_snapshot' => 'LKR',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $shipmentId = (int) DB::table('shipments')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'order_id' => $orderId,
            'courier_service_id' => $courierId,
            'tracking_number' => 'TRK'.$orderId,
        ]);
        $importId = (int) DB::table('courier_receipt_imports')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'courier_service_id' => $courierId,
            'status' => 'CONFIRMED',
            'confirmed_at' => $confirmedAt,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('courier_receipt_import_rows')->insert([
            'courier_receipt_import_id' => $importId,
            'normalized_tracking_number' => 'TRK'.$orderId,
            'match_result' => 'MATCHED',
            'matched_order_id' => $orderId,
            'matched_shipment_id' => $shipmentId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $orderId;
    }

    private function makeUser(string $name, string $type, ?int $companyId, bool $exception = false): User
    {
        $user = User::query()->create([
            'uuid' => UuidService::generate(),
            'email' => Str::lower(Str::random(8)).'@example.test',
            'password' => 'secret',
            'user_type' => $type,
            'status' => UserStatus::ACTIVE->value,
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

    private function insertBatch(
        int $year,
        int $month,
        string $number,
        ?Market $market = null,
        string $currencyCode = 'LKR',
        string $status = IntroducerBonusMonthlyBatch::STATUS_GENERATED,
    ): IntroducerBonusMonthlyBatch {
        $market ??= $this->lk;

        return IntroducerBonusMonthlyBatch::query()->create([
            'uuid' => UuidService::generate(),
            'batch_number' => $number,
            'market_id' => $market->id,
            'market_code_snapshot' => strtoupper((string) $market->code),
            'timezone_snapshot' => 'Asia/Colombo',
            'period_year' => $year,
            'period_month' => $month,
            'currency_id' => $market->currency_id,
            'currency_code_snapshot' => $currencyCode,
            'bonus_rate_snapshot' => '50.00',
            'payable_total' => '50.00',
            'line_count' => 1,
            'status' => $status,
            'generation_source' => IntroducerBonusMonthlyBatch::GENERATION_SOURCE_MANUAL,
            'generated_by' => $this->admin->id,
            'generated_at' => now(),
            'rebuild_count' => 0,
        ]);
    }

    /**
     * @param  list<string>  $batchNumbers
     */
    private function assertBatchOrder(string $html, array $batchNumbers): void
    {
        $previous = -1;

        foreach ($batchNumbers as $batchNumber) {
            $position = strpos($html, $batchNumber);
            $this->assertNotFalse($position, 'Expected to see batch '.$batchNumber.'.');
            $this->assertGreaterThan($previous, $position, 'Expected '.$batchNumber.' to follow the previous batch.');
            $previous = $position;
        }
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

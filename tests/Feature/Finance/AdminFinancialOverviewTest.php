<?php

namespace Tests\Feature\Finance;

use App\Models\User;
use App\Services\Finance\AdminFinancialOverviewService;
use App\Services\Finance\FinancialOverviewPeriod;
use Carbon\Carbon;
use Feeder\Core\Authorization\Menu\AdminMenu;
use Feeder\Core\Authorization\Menu\Menu;
use Feeder\Core\Authorization\Services\MenuService;
use Feeder\Core\Authorization\Services\PermissionService;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Enums\UserType;
use Feeder\Core\Services\UuidService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * Read-only financial overview against the existing dropshipping database.
 *
 * Fixture rows are created inside a transaction and rolled back. Marker
 * cleanup deletes only rows this test can identify. Tables that are not
 * present yet are exercised through session temporary tables and are not
 * created as permanent schema.
 */
class AdminFinancialOverviewTest extends TestCase
{
    /** @var list<string> */
    private array $temporaryTables = [];

    private bool $transactionOpen = false;

    private int $fixtureSequence = 1;

    /** @var list<int> */
    private array $createdUserIds = [];

    /** @var list<int> */
    private array $createdPermissionIds = [];

    /** @var list<int> */
    private array $createdRolePermissionIds = [];

    /** @var list<string> */
    private array $allowedPermissions = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['cache.default' => 'array']);
        $this->useDropshippingDatabase();
        $this->createMissingLedgerTables();
        DB::beginTransaction();
        $this->transactionOpen = true;
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        if ($this->transactionOpen) {
            DB::rollBack();
            $this->transactionOpen = false;
        }

        try {
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
            $this->deleteLeakedFixtures();
        } finally {
            $this->dropTemporaryTables();
        }

        parent::tearDown();
    }

    public function test_connection_is_the_dropshipping_database(): void
    {
        $active = (string) DB::select('select database() as name')[0]->name;

        $this->assertSame('dropshipping', $active);
        $this->assertSame('dropshipping', (string) DB::connection()->getDatabaseName());
    }

    public function test_overview_access_follows_super_admin_bypass_and_manager_permission(): void
    {
        $this->get('/finance/overview')->assertRedirect(route('login'));

        $superAdmin = $this->makeUser(UserType::SUPER_ADMIN);
        $permissionService = app(PermissionService::class);

        $this->assertNull($superAdmin->role_id);
        $this->assertFalse(
            $permissionService->getEffectivePermissions($superAdmin)->contains(AdminFinancialOverviewService::PERMISSION_VIEW)
        );
        $this->assertTrue($superAdmin->hasPermission(AdminFinancialOverviewService::PERMISSION_VIEW));
        $this->actingAs($superAdmin)->get('/finance/overview')->assertOk();

        $managerRoleId = $this->adminManagerRoleId();
        $this->detachOverviewPermission($managerRoleId);

        $managerWithout = $this->makeManager($managerRoleId);
        $this->assertFalse($managerWithout->hasPermission(AdminFinancialOverviewService::PERMISSION_VIEW));
        $this->actingAs($managerWithout)->get('/finance/overview')->assertForbidden();

        $this->grantOverviewPermission($managerRoleId);

        $managerWith = $this->makeManager($managerRoleId);
        $this->assertTrue($managerWith->hasPermission(AdminFinancialOverviewService::PERMISSION_VIEW));
        $this->actingAs($managerWith)->get('/finance/overview')->assertOk();
    }

    public function test_permission_route_and_menu_follow_the_existing_pattern(): void
    {
        $this->assertTrue(Route::has('finance.overview'));
        $this->assertFalse(Route::has('finance.overview.store'));
        $this->assertFalse(Route::has('finance.overview.update'));
        $this->assertFalse(Route::has('finance.overview.destroy'));

        $root = dirname(base_path());
        $migration = file_get_contents($root.'/dropshipping-db/database/migrations/2026_10_23_100000_add_financial_overview_permission.php');
        $seeder = file_get_contents($root.'/dropshipping-db/database/seeders/PermissionSeeder.php');
        $roles = file_get_contents($root.'/dropshipping-db/database/seeders/RolePermissionSeeder.php');

        $this->assertIsString($migration);
        $this->assertIsString($seeder);
        $this->assertIsString($roles);
        $this->assertStringContainsString("'finance.overview.view'", $migration);
        $this->assertStringContainsString("'finance.overview.view'", $seeder);
        $this->assertStringContainsString("'finance.overview.view'", $roles);
        $this->assertStringNotContainsString('finance.overview.create', $migration);
        $this->assertStringNotContainsString('insert into company_expenses', strtolower($migration));

        $matches = [];
        $mainItems = null;
        $overviewItems = null;
        $settingsTitles = null;

        foreach (AdminMenu::build()->getSections() as $section) {
            if ($section->getTitle() === 'MAIN') {
                $mainItems = $section->getItems();
            }

            if ($section->getTitle() === 'OVERVIEW') {
                $overviewItems = $section->getItems();
            }

            if ($section->getTitle() === 'SETTINGS') {
                $settingsTitles = array_map(
                    static fn ($candidate) => $candidate->getTitle(),
                    $section->getItems(),
                );
            }

            foreach ($section->getItems() as $candidate) {
                if ($candidate->getTitle() === 'Financial Overview') {
                    $matches[] = [$section->getTitle(), $candidate];
                }
            }
        }

        $this->assertNotNull($mainItems);
        $this->assertNotNull($overviewItems);
        $this->assertNotNull($settingsTitles);
        $this->assertCount(1, $matches);
        $this->assertSame('OVERVIEW', $matches[0][0]);
        $this->assertSame('Dashboard', $mainItems[0]->getTitle());
        $this->assertSame('dashboard', $mainItems[0]->getRoute());
        $this->assertSame('Financial Overview', $overviewItems[0]->getTitle());

        $item = $matches[0][1];
        $this->assertSame('finance.overview', $item->getRoute());
        $this->assertSame(AdminFinancialOverviewService::PERMISSION_VIEW, $item->getPermission());
        $this->assertSame('monitoring', $item->getIcon());
        $this->assertSame(['Financial Settings'], $settingsTitles);

        $admin = $this->makeUser(UserType::SUPER_ADMIN);
        $this->allowPermissions(['dashboard.view']);
        $this->assertNotContains('Financial Overview', $this->menuTitles(app(MenuService::class)->getForUser($admin)));

        $this->allowPermissions(['finance.overview.view']);
        $permittedMenu = app(MenuService::class)->getForUser($admin);
        $this->assertContains('Financial Overview', $this->menuTitles($permittedMenu));
        $this->assertNotContains('Expenses', $this->menuTitles($permittedMenu));

        $restricted = $this->actingAs($admin)
            ->get(route('finance.overview'))
            ->assertOk()
            ->assertSee('Today’s position and a day-by-day report.', false)
            ->assertDontSee(route('payments.courier.update'), false)
            ->assertDontSee(route('settlements.suppliers.batches'), false)
            ->assertDontSee(route('settlements.suppliers.payments'), false)
            ->assertDontSee(route('settlements.resellers.batches'), false)
            ->assertDontSee(route('settlements.resellers.payments'), false)
            ->assertDontSee(route('settlements.introducer-bonus.batches'), false)
            ->assertDontSee(route('expenses.index'), false);

        $restricted->assertDontSee('payment_date_from=', false);

        foreach ([
            resource_path('views/pages/finance/overview.blade.php'),
            resource_path('views/pages/finance/partials/amount.blade.php'),
            resource_path('views/pages/finance/partials/report-figure.blade.php'),
        ] as $view) {
            $this->assertStringNotContainsString('method="POST"', (string) file_get_contents($view));
        }

        $service = (string) file_get_contents((new \ReflectionClass(AdminFinancialOverviewService::class))->getFileName());
        $this->assertStringNotContainsString('product_variants', $service);
        $this->assertStringNotContainsString('courier_receipt_import_rows', $service);
        $this->assertStringNotContainsString('->insert(', $service);
        $this->assertStringNotContainsString('->update(', $service);
        $this->assertStringNotContainsString('->delete(', $service);
    }

    public function test_date_filter_rejects_an_inverted_range(): void
    {
        $admin = $this->makeUser(UserType::SUPER_ADMIN);

        $this->actingAs($admin)
            ->from(route('finance.overview'))
            ->get(route('finance.overview', [
                'date_from' => '2037-02-01',
                'date_to' => '2037-01-01',
            ]))
            ->assertRedirect(route('finance.overview'))
            ->assertSessionHasErrors('date_to');
    }

    public function test_courier_receipts_use_applied_rows_and_persisted_amounts_only(): void
    {
        $admin = $this->makeUser(UserType::SUPER_ADMIN);
        $this->assertNoRowsInRange('courier_remittance_applications', 'business_date', '2037-01-01', '2037-02-28');

        // excluded_missing_business_date_count is global (all NULL business_date rows),
        // not period-scoped. The shared dropshipping table can already contain such rows;
        // assert this test adds exactly one more.
        $nullBusinessDateBaseline = (int) DB::table('courier_remittance_applications')
            ->whereNull('business_date')
            ->count();

        $this->insertRemittance($admin->id, 'LKR', '2037-01-10', '100.10', '5.05', '90.00');
        $this->insertRemittance($admin->id, 'LKR', '2037-01-11', '0.20', null, null);
        $this->insertRemittance($admin->id, 'LKR', '2037-02-01', '10.00', '1.00', '9.00');
        $this->insertRemittance($admin->id, 'MYR', '2037-01-12', null, null, '3.30');
        $this->insertRemittance($admin->id, null, '2037-01-13', '50.00', '0.00', '50.00');
        $this->insertRemittance($admin->id, 'LKR', null, '7.00', '0.00', '7.00');

        $overview = $this->overview('2037-01-01', '2037-01-31');
        $lkr = $overview['courier']['currencies']['LKR'];
        $myr = $overview['courier']['currencies']['MYR'];

        $this->assertTrue($overview['courier']['available']);
        $this->assertSame('courier_remittance_applications.business_date', $overview['courier']['date_field']);
        $this->assertSame(2, $lkr['applied_count']);
        $this->assertSame('100.30', $lkr['gross_amount']);
        $this->assertSame(0, $lkr['gross_omitted_count']);
        $this->assertSame('5.05', $lkr['charges_amount']);
        $this->assertSame(1, $lkr['charges_omitted_count']);
        $this->assertSame('90.00', $lkr['net_amount']);
        $this->assertSame(1, $lkr['net_omitted_count']);
        $this->assertNotSame('95.05', $lkr['net_amount']);
        $this->assertSame(1, $myr['applied_count']);
        $this->assertNull($myr['gross_amount']);
        $this->assertSame(1, $myr['gross_omitted_count']);
        $this->assertSame('3.30', $myr['net_amount']);
        $this->assertSame(1, $overview['courier']['excluded_missing_currency_count']);
        $this->assertSame(
            $nullBusinessDateBaseline + 1,
            $overview['courier']['excluded_missing_business_date_count'],
        );
        $this->assertArrayNotHasKey('combined', $overview['courier']['currencies']);

        $this->actingAs($admin)
            ->get(route('finance.overview', ['date_from' => '2037-01-01', 'date_to' => '2037-01-31']))
            ->assertOk()
            // Daily metric income is COD gross (or approved BT), never net remittance.
            ->assertSee('data-report-date="2037-01-10" data-currency="LKR" data-field="income" data-amount="100.10"', false)
            ->assertSee('data-report-date="2037-01-10" data-currency="LKR" data-field="charges" data-amount="5.05"', false)
            ->assertSee('data-report-date="2037-01-12" data-currency="MYR" data-field="income" data-amount=""', false)
            ->assertSee('data-report-date="2037-01-11" data-currency="LKR" data-field="income" data-amount="0.20"', false)
            ->assertDontSee('data-field="income" data-amount="90.00"', false)
            ->assertDontSee('data-field="income" data-amount="100.30"', false)
            ->assertDontSee('data-field="income" data-amount="95.05"', false)
            ->assertDontSee('Not yet calculable', false)
            ->assertDontSee('data-net-operating-result=', false)
            ->assertDontSee('Net operating result', false)
            ->assertSee('No records', false)
            ->assertDontSee('Comparison of financial totals', false)
            ->assertDontSee('>Remittances<', false)
            ->assertDontSee('>Supplier batches<', false)
            ->assertDontSee('>Supplier payments<', false)
            ->assertDontSee('>Reseller batches<', false)
            ->assertDontSee('>Reseller payments<', false)
            ->assertDontSee('>Introducer bonuses<', false)
            ->assertDontSee('payment_date_from=', false)
            ->assertSee('name="date_from"', false)
            ->assertSee('value="2037-01-01"', false)
            ->assertSee('name="date_to"', false)
            ->assertSee('value="2037-01-31"', false);
    }

    public function test_supplier_figures_keep_payable_paid_and_outstanding_separate(): void
    {
        $admin = $this->makeUser(UserType::SUPER_ADMIN);
        $companyId = $this->existingCompanyId();
        $lkr = $this->currencyId('LKR');
        $myr = $this->currencyId('MYR');
        $this->assertNoRowsInRange('supplier_settlement_batches', 'settlement_date', '2037-07-01', '2037-08-31');

        $unpaidBatch = $this->insertSupplierBatch($admin->id, '2037-07-10');
        $this->insertSupplierInvoice($unpaidBatch, $companyId, $lkr, 'LKR', '10.10', 'UNPAID', 'ACTIVE', '2037-07-10');

        $paidBatch = $this->insertSupplierBatch($admin->id, '2037-07-11');
        $paidInvoice = $this->insertSupplierInvoice($paidBatch, $companyId, $lkr, 'LKR', '0.20', 'PAID', 'ACTIVE', '2037-07-11');
        $paymentId = $this->insertSupplierPayment($paidInvoice, $companyId, $admin->id, $lkr, 'LKR', '0.20', 'PAYMENT', '2037-07-11 12:00:00');
        $this->insertSupplierPayment($paidInvoice, $companyId, $admin->id, $lkr, 'LKR', '0.10', 'REVERSAL', '2037-07-12 12:00:00', $paymentId);

        $voidInvoiceBatch = $this->insertSupplierBatch($admin->id, '2037-07-12');
        $this->insertSupplierInvoice($voidInvoiceBatch, $companyId, $lkr, 'LKR', '9.99', 'UNPAID', 'VOIDED', '2037-07-12');

        $voidBatch = $this->insertSupplierBatch($admin->id, '2037-07-13', [
            'voided_by' => $admin->id,
            'voided_at' => '2037-07-13 12:00:00',
            'void_reason' => 'Overview fixture',
        ]);
        $this->insertSupplierInvoice($voidBatch, $companyId, $lkr, 'LKR', '8.00', 'UNPAID', 'ACTIVE', '2037-07-13');

        $laterBatch = $this->insertSupplierBatch($admin->id, '2037-08-01');
        $laterInvoice = $this->insertSupplierInvoice($laterBatch, $companyId, $lkr, 'LKR', '70.00', 'UNPAID', 'ACTIVE', '2037-08-01');
        $this->insertSupplierPayment($laterInvoice, $companyId, $admin->id, $lkr, 'LKR', '50.00', 'PAYMENT', '2037-08-02 12:00:00');

        $myrBatch = $this->insertSupplierBatch($admin->id, '2037-07-14', [
            'market_id' => 880000102,
            'market_code_snapshot' => 'MY',
        ]);
        $this->insertSupplierInvoice($myrBatch, $companyId, $myr, 'MYR', '4.40', 'UNPAID', 'ACTIVE', '2037-07-14');

        $supplier = $this->overview('2037-07-01', '2037-07-31')['supplier'];

        $this->assertSame('supplier_settlement_batches.settlement_date and supplier_payments.confirmed_at', $supplier['date_field']);
        $this->assertSame(4, $supplier['batch_count']);
        $this->assertSame('10.30', $supplier['currencies']['LKR']['invoiced_amount']);
        $this->assertSame(2, $supplier['currencies']['LKR']['invoice_count']);
        $this->assertSame('0.10', $supplier['currencies']['LKR']['paid_amount']);
        $this->assertSame(1, $supplier['currencies']['LKR']['payment_count']);
        $this->assertSame(1, $supplier['currencies']['LKR']['reversal_count']);
        $this->assertSame('10.10', $supplier['currencies']['LKR']['outstanding_amount']);
        $this->assertSame('4.40', $supplier['currencies']['MYR']['invoiced_amount']);
        $this->assertSame('4.40', $supplier['currencies']['MYR']['outstanding_amount']);
        $this->assertNull($supplier['currencies']['MYR']['paid_amount']);
        $this->assertNotSame('14.70', $supplier['currencies']['LKR']['invoiced_amount']);
    }

    public function test_reseller_figures_use_persisted_net_payable_payments_and_outstanding(): void
    {
        $admin = $this->makeUser(UserType::SUPER_ADMIN);
        $lkr = $this->currencyId('LKR');
        $myr = $this->currencyId('MYR');
        $this->assertNoRowsInRange('reseller_settlement_batches', 'settlement_date', '2037-05-01', '2037-06-30');

        $batch = $this->insertResellerBatch($admin->id, '2037-06-10');
        $invoice = $this->insertResellerInvoice($batch, $admin->id, $lkr, 'LKR', [
            'gross_earnings_total' => '200.00',
            'debt_deduction_total' => '50.00',
            'previous_invoice_offset_total' => '3.00',
            'net_payable' => '80.15',
            'amount_paid' => '5.00',
            'offset_applied_total' => '10.00',
            'outstanding_balance' => '64.40',
            'payment_status' => 'PARTIALLY_PAID',
        ]);
        $paymentId = $this->insertResellerPayment($invoice, $admin->id, $lkr, 'LKR', '5.00', 'PAYMENT', '2037-06-10 12:00:00');
        $this->insertResellerPayment($invoice, $admin->id, $lkr, 'LKR', '1.25', 'REVERSAL', '2037-06-11 12:00:00', $paymentId);

        $voidedBatch = $this->insertResellerBatch($admin->id, '2037-06-11');
        $this->insertResellerInvoice($voidedBatch, $admin->id, $lkr, 'LKR', [
            'net_payable' => '500.00',
            'outstanding_balance' => '500.00',
            'instruction_status' => 'VOIDED',
        ]);

        $voidBatch = $this->insertResellerBatch($admin->id, '2037-06-12', [
            'voided_by' => $admin->id,
            'voided_at' => '2037-06-12 12:00:00',
        ]);
        $this->insertResellerInvoice($voidBatch, $admin->id, $lkr, 'LKR', [
            'net_payable' => '400.00',
            'outstanding_balance' => '400.00',
        ]);

        $earlier = $this->insertResellerBatch($admin->id, '2037-05-01');
        $this->insertResellerInvoice($earlier, $admin->id, $lkr, 'LKR', [
            'net_payable' => '77.00',
            'outstanding_balance' => '77.00',
        ]);

        $myrBatch = $this->insertResellerBatch($admin->id, '2037-06-18', [
            'market_id' => 880000202,
            'market_code_snapshot' => 'MY',
        ]);
        $this->insertResellerInvoice($myrBatch, $admin->id, $myr, 'MYR', [
            'net_payable' => '9.05',
            'outstanding_balance' => '9.05',
        ]);

        $reseller = $this->overview('2037-06-01', '2037-06-30')['reseller'];
        $lkrFigures = $reseller['currencies']['LKR'];

        $this->assertSame('80.15', $lkrFigures['generated_amount']);
        $this->assertSame('3.75', $lkrFigures['paid_amount']);
        $this->assertSame('64.40', $lkrFigures['outstanding_amount']);
        $this->assertSame(1, $lkrFigures['invoice_count']);
        $this->assertNotSame('200.00', $lkrFigures['generated_amount']);
        $this->assertNotSame('5.00', $lkrFigures['paid_amount']);
        $this->assertNotSame('65.15', $lkrFigures['outstanding_amount']);
        $this->assertSame('9.05', $reseller['currencies']['MYR']['generated_amount']);
        $this->assertNull($reseller['currencies']['MYR']['paid_amount']);
        $this->assertSame(3, $reseller['batch_count']);
    }

    public function test_introducer_bonus_payment_is_not_inferred_from_batch_status(): void
    {
        $admin = $this->makeUser(UserType::SUPER_ADMIN);
        $lkr = $this->currencyId('LKR');
        $myr = $this->currencyId('MYR');
        $this->assertSame(0, (int) DB::table('introducer_bonus_monthly_batches')->where('period_year', 2037)->count());

        $this->insertIntroducerBatch($admin->id, $lkr, 'LKR', 2037, 3, '10.10', 'GENERATED');
        $this->insertIntroducerBatch($admin->id, $lkr, 'LKR', 2037, 3, '0.20', 'PAID', 880000302);
        $february = $this->insertIntroducerBatch($admin->id, $lkr, 'LKR', 2037, 2, '0.30', 'PAID', 880000303);
        $this->insertIntroducerPayment($february, $admin->id, $lkr, 'LKR', '0.30', '2037-03-05');

        $marchMyr = $this->insertIntroducerBatch($admin->id, $myr, 'MYR', 2037, 3, '2.00', 'PAID', 880000304);
        $this->insertIntroducerPayment($marchMyr, $admin->id, $myr, 'MYR', '2.00', '2037-03-08');

        $aprilMyr = $this->insertIntroducerBatch($admin->id, $myr, 'MYR', 2037, 4, '8.00', 'PAID', 880000305);
        $this->insertIntroducerPayment($aprilMyr, $admin->id, $myr, 'MYR', '8.00', '2037-04-02');

        $introducer = $this->overview('2037-03-01', '2037-03-31')['introducer'];
        $lkrFigures = $introducer['currencies']['LKR'];
        $myrFigures = $introducer['currencies']['MYR'];

        $this->assertSame('introducer_bonus_monthly_batches.period_year/period_month and introducer_bonus_payments.paid_on', $introducer['date_field']);
        $this->assertSame('10.30', $lkrFigures['batched_amount']);
        $this->assertSame(2, $lkrFigures['batch_count']);
        $this->assertSame('10.30', $lkrFigures['outstanding_amount']);
        $this->assertSame('0.30', $lkrFigures['paid_amount']);
        $this->assertSame(1, $lkrFigures['payment_count']);
        $this->assertSame('2.00', $myrFigures['batched_amount']);
        $this->assertSame('2.00', $myrFigures['paid_amount']);
        $this->assertSame('0.00', $myrFigures['outstanding_amount']);
        $this->assertNotSame('10.00', $myrFigures['batched_amount']);
    }

    public function test_voided_expenses_are_excluded_and_corrections_stay_posted(): void
    {
        $admin = $this->makeUser(UserType::SUPER_ADMIN);
        $lkr = $this->currencyId('LKR');
        $myr = $this->currencyId('MYR');
        $this->assertNoRowsInRange('company_expenses', 'expense_date', '2037-08-01', '2037-09-30');

        $this->insertExpense($admin->id, $lkr, 'LKR', '0.10', '2037-08-01', 'POSTED');
        $this->insertExpense($admin->id, $lkr, 'LKR', '0.20', '2037-08-02', 'POSTED');
        $voided = $this->insertExpense($admin->id, $lkr, 'LKR', '9.99', '2037-08-03', 'VOIDED');
        $this->insertExpense($admin->id, $lkr, 'LKR', '1.15', '2037-08-04', 'POSTED', $voided);
        $this->insertExpense($admin->id, $myr, 'MYR', '2.50', '2037-08-05', 'POSTED');
        $this->insertExpense($admin->id, $lkr, 'LKR', '8.00', '2037-09-01', 'POSTED');

        $expenses = $this->overview('2037-08-01', '2037-08-31')['expenses'];

        $this->assertSame('company_expenses.expense_date', $expenses['date_field']);
        $this->assertSame(1, $expenses['voided_count']);
        $this->assertSame('1.45', $expenses['currencies']['LKR']['posted_amount']);
        $this->assertSame(3, $expenses['currencies']['LKR']['expense_count']);
        $this->assertSame('2.50', $expenses['currencies']['MYR']['posted_amount']);
        $this->assertNotSame('11.44', $expenses['currencies']['LKR']['posted_amount']);
    }

    public function test_empty_period_does_not_fabricate_money(): void
    {
        $overview = $this->overview('1900-01-01', '1900-01-02');

        foreach (['courier', 'supplier', 'reseller', 'introducer', 'expenses'] as $section) {
            $this->assertTrue($overview[$section]['available'], $section.' should be readable in this test.');
            $this->assertFalse($overview[$section]['currencies']['LKR']['recorded']);
            $this->assertFalse($overview[$section]['currencies']['MYR']['recorded']);
        }

        $this->assertNull($overview['courier']['currencies']['LKR']['net_amount']);
        $this->assertNull($overview['supplier']['currencies']['LKR']['invoiced_amount']);
        $this->assertNull($overview['supplier']['currencies']['LKR']['paid_amount']);
        $this->assertNull($overview['supplier']['currencies']['LKR']['outstanding_amount']);
        $this->assertNull($overview['reseller']['currencies']['MYR']['generated_amount']);
        $this->assertNull($overview['introducer']['currencies']['LKR']['batched_amount']);
        $this->assertNull($overview['introducer']['currencies']['LKR']['outstanding_amount']);
        $this->assertNull($overview['expenses']['currencies']['LKR']['posted_amount']);
        $this->assertFalse($overview['net_operating_result']['calculable']);
    }

    public function test_net_operating_result_stays_unavailable_when_period_figures_exist(): void
    {
        $admin = $this->makeUser(UserType::SUPER_ADMIN);
        $lkr = $this->currencyId('LKR');
        $companyId = $this->existingCompanyId();

        $this->insertRemittance($admin->id, 'LKR', '2037-11-01', '100.00', '5.00', '95.00');
        $batch = $this->insertSupplierBatch($admin->id, '2037-11-02');
        $this->insertSupplierInvoice($batch, $companyId, $lkr, 'LKR', '40.00', 'UNPAID', 'ACTIVE', '2037-11-02');
        $this->insertExpense($admin->id, $lkr, 'LKR', '3.00', '2037-11-03', 'POSTED');

        $overview = $this->overview('2037-11-01', '2037-11-30');

        $this->assertSame('95.00', $overview['courier']['currencies']['LKR']['net_amount']);
        $this->assertSame('40.00', $overview['supplier']['currencies']['LKR']['invoiced_amount']);
        $this->assertSame('3.00', $overview['expenses']['currencies']['LKR']['posted_amount']);
        $this->assertFalse($overview['net_operating_result']['calculable']);
        $this->assertSame('Not yet calculable', $overview['net_operating_result']['label']);
        $this->assertSame(AdminFinancialOverviewService::NET_OPERATING_RESULT_EXPLANATION, $overview['net_operating_result']['explanation']);

        $this->actingAs($admin)
            ->get(route('finance.overview', ['date_from' => '2037-11-01', 'date_to' => '2037-11-30']))
            ->assertOk()
            ->assertDontSee('data-net-operating-result=', false)
            ->assertDontSee('Not yet calculable', false)
            ->assertDontSee('Net operating result', false)
            ->assertDontSee('Period profit is not calculated from these totals.', false);
    }

    public function test_missing_source_tables_do_not_invent_receipts_or_expenses(): void
    {
        if (! in_array('courier_remittance_applications', $this->temporaryTables, true)
            || ! in_array('company_expenses', $this->temporaryTables, true)) {
            $this->markTestSkipped('Both source tables already exist, so the missing-table state cannot be exercised without dropping them.');
        }

        DB::statement('DROP TEMPORARY TABLE `courier_remittance_applications`');
        DB::statement('DROP TEMPORARY TABLE `company_expenses`');
        $this->temporaryTables = array_values(array_filter(
            $this->temporaryTables,
            static fn (string $table): bool => ! in_array($table, ['courier_remittance_applications', 'company_expenses'], true),
        ));

        $overview = $this->overview('2037-01-01', '2037-01-31');

        $this->assertFalse($overview['courier']['available']);
        $this->assertFalse($overview['expenses']['available']);
        $this->assertSame([], $overview['courier']['currencies']);
        $this->assertSame([], $overview['expenses']['currencies']);
        $this->assertNotNull($overview['courier']['unavailable_reason']);
        $this->assertNotNull($overview['expenses']['unavailable_reason']);
    }

    public function test_overview_does_not_mutate_financial_records(): void
    {
        $admin = $this->makeUser(UserType::SUPER_ADMIN);
        $lkr = $this->currencyId('LKR');
        $companyId = $this->existingCompanyId();
        $batch = $this->insertSupplierBatch($admin->id, '2037-12-01');
        $invoice = $this->insertSupplierInvoice($batch, $companyId, $lkr, 'LKR', '15.25', 'UNPAID', 'ACTIVE', '2037-12-01');
        $this->insertSupplierPayment($invoice, $companyId, $admin->id, $lkr, 'LKR', '15.25', 'PAYMENT', '2037-12-01 12:00:00');
        $this->insertRemittance($admin->id, 'LKR', '2037-12-01', '15.25', '0.25', '15.00');
        $this->insertExpense($admin->id, $lkr, 'LKR', '1.05', '2037-12-01', 'POSTED');

        $before = $this->fingerprint();
        $overview = $this->overview('2037-12-01', '2037-12-31');
        $this->actingAs($admin)
            ->get(route('finance.overview', ['date_from' => '2037-12-01', 'date_to' => '2037-12-31']))
            ->assertOk();
        $after = $this->fingerprint();

        $this->assertSame($before, $after);
        $this->assertSame('15.25', $overview['supplier']['currencies']['LKR']['invoiced_amount']);
        $this->assertSame('15.00', $overview['courier']['currencies']['LKR']['net_amount']);
    }

    public function test_today_cards_follow_market_dates_and_do_not_treat_invoices_as_paid(): void
    {
        $admin = $this->makeUser(UserType::SUPER_ADMIN);
        $companyId = $this->existingCompanyId();
        $lkr = $this->currencyId('LKR');
        $myr = $this->currencyId('MYR');

        foreach (['2037-01-20', '2037-01-21'] as $date) {
            $this->assertNoRowsInRange('courier_remittance_applications', 'business_date', $date, $date);
            $this->assertNoRowsInRange('supplier_settlement_batches', 'settlement_date', $date, $date);
            $this->assertNoRowsInRange('reseller_settlement_batches', 'settlement_date', $date, $date);
        }

        config([
            'feeder.markets.timezones' => [
                'lk' => 'Asia/Colombo',
                'my' => 'Asia/Kuala_Lumpur',
            ],
        ]);
        Carbon::setTestNow(Carbon::parse('2037-01-20 17:00:00', 'UTC'));

        $this->insertRemittance($admin->id, 'LKR', '2037-01-20', '12.00', '1.00', '11.00');
        $this->insertRemittance($admin->id, 'LKR', '2037-01-21', '99.00', '9.00', '90.00');
        $this->insertRemittance($admin->id, 'MYR', '2037-01-21', '4.50', '0.50', '4.00');
        $this->insertRemittance($admin->id, 'MYR', '2037-01-20', '8.00', '0.00', '8.00');

        $unpaid = $this->insertSupplierBatch($admin->id, '2037-01-20');
        $this->insertSupplierInvoice($unpaid, $companyId, $lkr, 'LKR', '6.00', 'UNPAID', 'ACTIVE', '2037-01-20');
        $paidBatch = $this->insertSupplierBatch($admin->id, '2037-01-20');
        $paidInvoice = $this->insertSupplierInvoice($paidBatch, $companyId, $lkr, 'LKR', '2.00', 'PAID', 'ACTIVE', '2037-01-20');
        $this->insertSupplierPayment($paidInvoice, $companyId, $admin->id, $lkr, 'LKR', '2.00', 'PAYMENT', '2037-01-20 12:00:00');
        $laterUnpaid = $this->insertSupplierBatch($admin->id, '2037-01-21');
        $this->insertSupplierInvoice($laterUnpaid, $companyId, $lkr, 'LKR', '50.00', 'UNPAID', 'ACTIVE', '2037-01-21');

        $myrBatch = $this->insertSupplierBatch($admin->id, '2037-01-21', [
            'market_id' => 880000102,
            'market_code_snapshot' => 'MY',
        ]);
        $this->insertSupplierInvoice($myrBatch, $companyId, $myr, 'MYR', '3.00', 'UNPAID', 'ACTIVE', '2037-01-21');

        $resellerBatch = $this->insertResellerBatch($admin->id, '2037-01-20');
        $resellerInvoice = $this->insertResellerInvoice($resellerBatch, $admin->id, $lkr, 'LKR', [
            'net_payable' => '15.00',
            'outstanding_balance' => '15.00',
            'payment_status' => 'UNPAID',
        ]);
        $this->insertResellerPayment($resellerInvoice, $admin->id, $lkr, 'LKR', '4.00', 'PAYMENT', '2037-01-21 12:00:00');

        $today = app(AdminFinancialOverviewService::class)->todaySummary();
        $income = $today['cards']['income']['currencies'];
        $charges = $today['cards']['charges']['currencies'];
        $supplier = $today['cards']['supplier']['currencies'];
        $reseller = $today['cards']['reseller']['currencies'];

        $this->assertSame('2037-01-20', $income['LKR']['date']);
        $this->assertSame('Asia/Colombo', $income['LKR']['timezone']);
        $this->assertSame('11.00', $income['LKR']['amount']);
        $this->assertSame('1.00', $charges['LKR']['amount']);
        $this->assertNotSame('12.00', $income['LKR']['amount']);
        $this->assertNotSame('90.00', $income['LKR']['amount']);
        $this->assertSame('2037-01-21', $income['MYR']['date']);
        $this->assertSame('Asia/Kuala_Lumpur', $income['MYR']['timezone']);
        $this->assertSame('4.00', $income['MYR']['amount']);
        $this->assertSame('0.50', $charges['MYR']['amount']);
        $this->assertNotSame('8.00', $income['MYR']['amount']);
        $this->assertSame('2.00', $supplier['LKR']['paid_amount']);
        $this->assertSame('6.00', $supplier['LKR']['outstanding_amount']);
        $this->assertNotSame('8.00', $supplier['LKR']['paid_amount']);
        $this->assertNotSame('50.00', $supplier['LKR']['outstanding_amount']);
        $this->assertNull($supplier['MYR']['paid_amount']);
        $this->assertSame('3.00', $supplier['MYR']['outstanding_amount']);
        $this->assertNull($reseller['LKR']['paid_amount']);
        $this->assertSame('15.00', $reseller['LKR']['outstanding_amount']);
        $this->assertNotSame('4.00', $reseller['LKR']['paid_amount']);

        $report = app(AdminFinancialOverviewService::class)->dailyReport(new FinancialOverviewPeriod('2037-01-20', '2037-01-21'), 1);
        $byDate = [];

        foreach ($report['rows'] as $row) {
            $byDate[$row['date']] = $row;
        }

        $this->assertSame(['2037-01-21', '2037-01-20'], array_keys($byDate));
        $this->assertSame('90.00', $byDate['2037-01-21']['income']['currencies']['LKR']['net_amount']);
        $this->assertSame('4.00', $byDate['2037-01-21']['reseller']['currencies']['LKR']['paid_amount']);
        $this->assertNull($byDate['2037-01-21']['reseller']['currencies']['LKR']['outstanding_amount']);
        $this->assertSame('15.00', $byDate['2037-01-20']['reseller']['currencies']['LKR']['outstanding_amount']);
        $this->assertNull($byDate['2037-01-20']['reseller']['currencies']['LKR']['paid_amount']);
        $this->assertSame(
            $this->overview('2037-01-20', '2037-01-20')['courier']['currencies']['LKR']['net_amount'],
            $byDate['2037-01-20']['income']['currencies']['LKR']['net_amount'],
        );
        $this->assertSame(
            $this->overview('2037-01-20', '2037-01-20')['supplier']['currencies']['LKR']['paid_amount'],
            $byDate['2037-01-20']['supplier']['currencies']['LKR']['paid_amount'],
        );
        $this->assertSame(
            $this->overview('2037-01-21', '2037-01-21')['supplier']['currencies']['MYR']['outstanding_amount'],
            $byDate['2037-01-21']['supplier']['currencies']['MYR']['outstanding_amount'],
        );

        $this->actingAs($admin)
            ->get(route('finance.overview', [
                'date_from' => '2037-01-20',
                'date_to' => '2037-01-21',
            ]))
            ->assertOk()
            ->assertSee('data-report-date="2037-01-20" data-currency="LKR" data-field="supplier" data-paid="2.00"', false)
            ->assertSee('data-report-date="2037-01-21" data-currency="LKR" data-field="reseller" data-paid="4.00"', false)
            ->assertDontSee('data-field="supplier" data-paid="2.00" data-outstanding', false)
            ->assertDontSee('data-field="reseller" data-outstanding', false);
    }

    public function test_day_report_pages_fifteen_newest_dates_and_keeps_the_period(): void
    {
        $admin = $this->makeUser(UserType::SUPER_ADMIN);
        $this->assertNoRowsInRange('courier_remittance_applications', 'business_date', '2038-01-01', '2038-01-16');
        $this->assertNoRowsInRange('supplier_settlement_batches', 'settlement_date', '2038-01-01', '2038-01-16');
        $this->assertNoRowsInRange('supplier_payments', 'confirmed_at', '2038-01-01', '2038-01-16');
        $this->assertNoRowsInRange('reseller_settlement_batches', 'settlement_date', '2038-01-01', '2038-01-16');
        $this->assertNoRowsInRange('reseller_payments', 'confirmed_at', '2038-01-01', '2038-01-16');

        for ($day = 1; $day <= 16; $day++) {
            $date = sprintf('2038-01-%02d', $day);
            // Remittance ledger net stays day-scaled; Total Income metric uses COD gross (2.00).
            $this->insertRemittance($admin->id, 'LKR', $date, '2.00', '0.25', sprintf('%d.00', $day));
        }

        $service = app(AdminFinancialOverviewService::class);
        $period = new FinancialOverviewPeriod('2038-01-01', '2038-01-16');
        $first = $service->dailyReport($period, 1);
        $second = $service->dailyReport($period, 2);

        $this->assertSame(15, AdminFinancialOverviewService::DAILY_PAGE_SIZE);
        $this->assertSame(15, $first['per_page']);
        $this->assertSame(16, $first['total']);
        $this->assertCount(15, $first['rows']);
        $this->assertSame('2038-01-16', $first['rows'][0]['date']);
        $this->assertSame('16.00', $first['rows'][0]['income']['currencies']['LKR']['net_amount']);
        $this->assertSame('2038-01-02', $first['rows'][14]['date']);
        $this->assertSame('2.00', $first['rows'][14]['income']['currencies']['LKR']['net_amount']);
        $this->assertCount(1, $second['rows']);
        $this->assertSame('2038-01-01', $second['rows'][0]['date']);
        $this->assertSame('1.00', $second['rows'][0]['income']['currencies']['LKR']['net_amount']);
        $this->assertNotSame('136.00', $first['rows'][0]['income']['currencies']['LKR']['net_amount']);

        $this->actingAs($admin)
            ->get(route('finance.overview', [
                'date_from' => '2038-01-01',
                'date_to' => '2038-01-16',
            ]))
            ->assertOk()
            ->assertSee('Showing 1 to 15', false)
            ->assertSee('of 16 entries', false)
            ->assertSee('aria-current="page"', false)
            ->assertSee('>1</span>', false)
            ->assertSee('data-report-date="2038-01-16" data-currency="LKR" data-field="income" data-amount="2.00"', false)
            ->assertSee('page=2', false)
            ->assertSee('date_from=2038-01-01', false)
            ->assertSee('date_to=2038-01-16', false)
            ->assertSee('Loading report', false)
            ->assertDontSee('data-report-date="2038-01-01"', false);

        $this->actingAs($admin)
            ->get(route('finance.overview', [
                'date_from' => '2038-01-01',
                'date_to' => '2038-01-16',
                'page' => 2,
            ]))
            ->assertOk()
            ->assertSee('Showing 16 to 16', false)
            ->assertSee('of 16 entries', false)
            ->assertSee('aria-label="Previous page"', false)
            ->assertSee('data-report-date="2038-01-01" data-currency="LKR" data-field="income" data-amount="2.00"', false)
            ->assertSee('date_from=2038-01-01', false)
            ->assertSee('date_to=2038-01-16', false)
            ->assertDontSee('data-report-date="2038-01-16"', false);

        $this->actingAs($admin)
            ->from(route('finance.overview'))
            ->get(route('finance.overview', [
                'date_from' => '2038-01-01',
                'date_to' => '2038-01-16',
                'page' => 0,
            ]))
            ->assertRedirect(route('finance.overview'))
            ->assertSessionHasErrors('page');

        $fragment = $this->actingAs($admin)
            ->withHeaders(['X-Finance-Overview-Fragment' => 'report'])
            ->get(route('finance.overview', [
                'date_from' => '2038-01-01',
                'date_to' => '2038-01-16',
                'page' => 2,
                'report_only' => 1,
            ]));

        $fragment->assertOk();
        $fragment->assertSee('data-report-date="2038-01-01"', false);
        $fragment->assertSee('date_from=2038-01-01', false);
        $fragment->assertDontSee('Financial Overview', false);
        $fragment->assertDontSee('id="financeSummaryCards"', false);
        $this->assertStringContainsString('financialDailyReportTable', $fragment->getContent());
    }

    private function overview(string $from, string $to): array
    {
        return app(AdminFinancialOverviewService::class)->summarize(new FinancialOverviewPeriod($from, $to));
    }

    private function useDropshippingDatabase(): void
    {
        $path = base_path('.env');
        $vars = [];

        foreach (file($path, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || ! str_contains($line, '=')) {
                continue;
            }

            [$key, $value] = explode('=', $line, 2);
            $vars[trim($key)] = trim($value, " \t\"'");
        }

        if (($vars['DB_DATABASE'] ?? '') !== 'dropshipping') {
            throw new RuntimeException('Overview tests refuse to run unless feeder-admin/.env DB_DATABASE is dropshipping.');
        }

        config([
            'database.default' => 'mysql',
            'database.connections.mysql.url' => null,
            'database.connections.mysql.host' => $vars['DB_HOST'] ?? '127.0.0.1',
            'database.connections.mysql.port' => $vars['DB_PORT'] ?? '3306',
            'database.connections.mysql.database' => 'dropshipping',
            'database.connections.mysql.username' => $vars['DB_USERNAME'] ?? 'root',
            'database.connections.mysql.password' => $vars['DB_PASSWORD'] ?? '',
        ]);

        DB::purge('mysql');
        DB::reconnect('mysql');

        $active = (string) DB::select('select database() as name')[0]->name;
        if ($active !== 'dropshipping') {
            throw new RuntimeException('Refusing to use database ['.$active.'].');
        }
    }

    private function createMissingLedgerTables(): void
    {
        if (! $this->tableExists('courier_remittance_applications')) {
            DB::statement(<<<'SQL'
                CREATE TEMPORARY TABLE courier_remittance_applications (
                    id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    uuid char(36) NOT NULL,
                    courier_receipt_import_id bigint unsigned NOT NULL,
                    courier_receipt_import_row_id bigint unsigned NOT NULL,
                    order_id bigint unsigned NOT NULL,
                    shipment_id bigint unsigned NOT NULL,
                    courier_service_id bigint unsigned NOT NULL,
                    normalized_tracking_number varchar(191) NOT NULL,
                    gross_remittance_amount decimal(15,2) NULL,
                    courier_charge_amount decimal(15,2) NULL,
                    net_remittance_amount decimal(15,2) NULL,
                    currency_code char(3) NULL,
                    business_date date NULL,
                    order_status_before varchar(30) NOT NULL,
                    order_status_after varchar(30) NOT NULL,
                    order_status_history_id bigint unsigned NULL,
                    applied_by bigint unsigned NOT NULL,
                    applied_at timestamp NOT NULL,
                    created_at timestamp NULL,
                    updated_at timestamp NULL
                )
            SQL);
            $this->temporaryTables[] = 'courier_remittance_applications';
        }

        if (! $this->tableExists('company_expenses')) {
            DB::statement(<<<'SQL'
                CREATE TEMPORARY TABLE company_expenses (
                    id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    uuid varchar(10) NOT NULL,
                    expense_reference varchar(40) NOT NULL,
                    expense_date date NOT NULL,
                    category varchar(40) NOT NULL,
                    description text NOT NULL,
                    payee varchar(200) NULL,
                    currency_id bigint unsigned NOT NULL,
                    currency_code char(3) NOT NULL,
                    amount decimal(15,2) NOT NULL,
                    supporting_document_file_uuid varchar(10) NULL,
                    supporting_document_original_name varchar(255) NULL,
                    status varchar(20) NOT NULL,
                    created_by bigint unsigned NOT NULL,
                    voided_by bigint unsigned NULL,
                    voided_at timestamp NULL,
                    void_reason text NULL,
                    corrects_expense_id bigint unsigned NULL,
                    created_at timestamp NULL,
                    updated_at timestamp NULL
                )
            SQL);
            $this->temporaryTables[] = 'company_expenses';
        }
    }

    private function tableExists(string $table): bool
    {
        try {
            DB::select('select 1 as present from `'.$table.'` limit 1');

            return true;
        } catch (QueryException $exception) {
            $sqlState = (string) ($exception->errorInfo[0] ?? '');
            $driverCode = (int) ($exception->errorInfo[1] ?? 0);

            if ($driverCode === 1146 || $sqlState === '42S02') {
                return false;
            }

            throw $exception;
        }
    }

    private function dropTemporaryTables(): void
    {
        foreach ($this->temporaryTables as $table) {
            DB::statement('DROP TEMPORARY TABLE IF EXISTS `'.$table.'`');
        }

        $this->temporaryTables = [];
    }

    private function deleteLeakedFixtures(): void
    {
        $this->deleteWhere('supplier_payments', 'payment_number', 'like', 'ZFOV-%');
        $this->deleteWhere('supplier_settlement_invoices', 'invoice_number', 'like', 'ZFOV-%');
        $this->deleteWhere('supplier_settlement_batches', 'batch_number', 'like', 'ZFOV-%');
        $this->deleteWhere('reseller_payments', 'payment_number', 'like', 'ZFOV-%');
        $this->deleteWhere('reseller_settlement_invoices', 'invoice_number', 'like', 'ZFOV-%');
        $this->deleteWhere('reseller_settlement_batches', 'batch_number', 'like', 'ZFOV-%');
        $this->deleteWhere('introducer_bonus_payments', 'reference', 'like', 'ZFOV-%');
        $this->deleteWhere('introducer_bonus_monthly_batches', 'batch_number', 'like', 'ZFOV-%');

        if ($this->tableExists('company_expenses') && ! in_array('company_expenses', $this->temporaryTables, true)) {
            $this->deleteWhere('company_expenses', 'expense_reference', 'like', 'ZFOV-%');
        }

        if ($this->tableExists('courier_remittance_applications') && ! in_array('courier_remittance_applications', $this->temporaryTables, true)) {
            $this->deleteWhere('courier_remittance_applications', 'normalized_tracking_number', 'like', 'ZFOV-%');
        }

        if ($this->createdUserIds !== [] && $this->tableExists('users')) {
            DB::table('users')->whereIn('id', $this->createdUserIds)->delete();
        }

        if ($this->createdRolePermissionIds !== []) {
            DB::table('role_permissions')->whereIn('id', $this->createdRolePermissionIds)->delete();
        }

        if ($this->createdPermissionIds !== []) {
            DB::table('permissions')->whereIn('id', $this->createdPermissionIds)->delete();
        }
    }

    private function deleteWhere(string $table, string $column, string $operator, string $value): void
    {
        if (! $this->tableExists($table)) {
            return;
        }

        DB::table($table)->where($column, $operator, $value)->delete();
    }

    /**
     * @param  list<string>  $permissions
     */
    private function allowPermissions(array $permissions): void
    {
        $this->allowedPermissions = $permissions;
        $permissionService = \Mockery::mock(PermissionService::class);
        $permissionService->shouldReceive('hasPermission')
            ->andReturnUsing(fn ($user, string $permission): bool => in_array($permission, $this->allowedPermissions, true));
        $permissionService->shouldReceive('hasAnyPermission')
            ->andReturnUsing(fn ($user, array $permissions): bool => collect($permissions)->intersect($this->allowedPermissions)->isNotEmpty());
        $permissionService->shouldReceive('hasAllPermissions')
            ->andReturnUsing(fn ($user, array $permissions): bool => collect($permissions)->diff($this->allowedPermissions)->isEmpty());
        $this->app->instance(PermissionService::class, $permissionService);
    }

    /**
     * @return list<string>
     */
    private function menuTitles(Menu $menu): array
    {
        $titles = [];

        foreach ($menu->getSections() as $section) {
            foreach ($section->getItems() as $item) {
                $titles[] = $item->getTitle();
            }
        }

        return $titles;
    }

    private function adminManagerRoleId(): int
    {
        $portalId = DB::table('portals')->where('code', 'ADMIN')->value('id');
        $this->assertNotNull($portalId, 'ADMIN portal is required.');

        $roleId = DB::table('roles')
            ->where('portal_id', $portalId)
            ->where('slug', 'manager')
            ->whereNull('deleted_at')
            ->value('id');
        $this->assertNotNull($roleId, 'Admin manager role is required.');

        return (int) $roleId;
    }

    private function detachOverviewPermission(int $roleId): void
    {
        $permissionIds = DB::table('permissions')
            ->where('slug', AdminFinancialOverviewService::PERMISSION_VIEW)
            ->pluck('id');

        if ($permissionIds->isEmpty()) {
            return;
        }

        DB::table('role_permissions')
            ->where('role_id', $roleId)
            ->whereIn('permission_id', $permissionIds)
            ->delete();
    }

    private function grantOverviewPermission(int $roleId): void
    {
        $portalId = (int) DB::table('roles')->where('id', $roleId)->value('portal_id');
        $permissionId = DB::table('permissions')
            ->where('portal_id', $portalId)
            ->where('slug', AdminFinancialOverviewService::PERMISSION_VIEW)
            ->whereNull('deleted_at')
            ->value('id');

        if ($permissionId === null) {
            $maxSort = (int) DB::table('permissions')->where('portal_id', $portalId)->max('sort_order');
            $permissionId = DB::table('permissions')->insertGetId([
                'uuid' => UuidService::generate(),
                'portal_id' => $portalId,
                'module' => 'Finance',
                'group' => 'Financial Overview',
                'name' => 'View Financial Overview',
                'slug' => AdminFinancialOverviewService::PERMISSION_VIEW,
                'description' => null,
                'sort_order' => $maxSort + 10,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->createdPermissionIds[] = (int) $permissionId;
        }

        $rolePermissionId = DB::table('role_permissions')
            ->where('role_id', $roleId)
            ->where('permission_id', $permissionId)
            ->value('id');

        if ($rolePermissionId !== null) {
            return;
        }

        $this->createdRolePermissionIds[] = (int) DB::table('role_permissions')->insertGetId([
            'role_id' => $roleId,
            'permission_id' => $permissionId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function makeManager(int $roleId): User
    {
        $manager = $this->makeUser(UserType::EMPLOYEE);
        $manager->role_id = $roleId;
        $manager->save();

        return $manager->fresh();
    }

    private function makeUser(UserType $type): User
    {
        $user = User::query()->create([
            'uuid' => (string) Str::uuid(),
            'email' => 'fov-'.Str::uuid().'@feeder.local',
            'password' => Hash::make('password'),
            'user_type' => $type->value,
            'status' => UserStatus::ACTIVE->value,
            'is_master_reseller' => false,
            'introducer_bonus_target_exception' => false,
        ]);

        $this->createdUserIds[] = (int) $user->id;

        return $user;
    }

    private function currencyId(string $code): int
    {
        $id = DB::table('currencies')->where('iso_code', $code)->whereNull('deleted_at')->value('id');
        $this->assertNotNull($id, $code.' currency is missing from the dropshipping database.');

        return (int) $id;
    }

    private function existingCompanyId(): int
    {
        $id = DB::table('companies')->orderBy('id')->value('id');
        $this->assertNotNull($id, 'A company row is required as a settlement fixture parent.');

        return (int) $id;
    }

    private function assertNoRowsInRange(string $table, string $column, string $from, string $to): void
    {
        $count = (int) DB::table($table)
            ->whereDate($column, '>=', $from)
            ->whereDate($column, '<=', $to)
            ->count();

        $this->assertSame(0, $count, $table.' already contains rows between '.$from.' and '.$to.'.');
    }

    private function nextToken(): string
    {
        return str_pad((string) $this->fixtureSequence++, 6, '0', STR_PAD_LEFT).Str::upper(Str::random(6));
    }

    /**
     * @return array<string, string>
     */
    private function fingerprint(): array
    {
        $tables = [
            'supplier_settlement_batches',
            'supplier_settlement_invoices',
            'supplier_settlement_invoice_lines',
            'supplier_payments',
            'reseller_settlement_batches',
            'reseller_settlement_invoices',
            'reseller_settlement_invoice_lines',
            'reseller_payments',
            'introducer_bonus_monthly_batches',
            'introducer_bonus_lines',
            'introducer_bonus_payments',
            'courier_receipt_import_rows',
            'product_variants',
            'orders',
            'users',
        ];

        if ($this->tableExists('company_expenses') && ! in_array('company_expenses', $this->temporaryTables, true)) {
            $tables[] = 'company_expenses';
        }

        if ($this->tableExists('courier_remittance_applications') && ! in_array('courier_remittance_applications', $this->temporaryTables, true)) {
            $tables[] = 'courier_remittance_applications';
        }

        $fingerprint = [];

        foreach ($tables as $table) {
            if (! $this->tableExists($table)) {
                continue;
            }

            $row = DB::table($table)
                ->selectRaw('COUNT(*) as row_count, COALESCE(SUM(id), 0) as id_sum, COALESCE(MAX(updated_at), "") as max_updated')
                ->first();

            $fingerprint[$table] = ((string) $row->row_count).'|'.((string) $row->id_sum).'|'.((string) $row->max_updated);
        }

        return $fingerprint;
    }

    private function insertRemittance(int $userId, ?string $currency, ?string $businessDate, ?string $gross, ?string $charge, ?string $net): void
    {
        $token = $this->nextToken();
        $rowId = 910000000 + $this->fixtureSequence;

        DB::table('courier_remittance_applications')->insert([
            'uuid' => (string) Str::uuid(),
            'courier_receipt_import_id' => $rowId,
            'courier_receipt_import_row_id' => $rowId,
            'order_id' => $rowId,
            'shipment_id' => $rowId,
            'courier_service_id' => 1,
            'normalized_tracking_number' => 'ZFOV-'.$token,
            'gross_remittance_amount' => $gross,
            'courier_charge_amount' => $charge,
            'net_remittance_amount' => $net,
            'currency_code' => $currency,
            'business_date' => $businessDate,
            'order_status_before' => 'DISPATCHED',
            'order_status_after' => 'DELIVERED',
            'order_status_history_id' => null,
            'applied_by' => $userId,
            'applied_at' => '2037-01-15 12:00:00',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function insertSupplierBatch(int $userId, string $date, array $overrides = []): int
    {
        return (int) DB::table('supplier_settlement_batches')->insertGetId(array_merge([
            'uuid' => UuidService::generate(),
            'batch_number' => 'ZFOV-SB-'.$this->nextToken(),
            'market_id' => 880000101,
            'market_code_snapshot' => 'LK',
            'timezone_snapshot' => 'Asia/Colombo',
            'settlement_date' => $date,
            'kind' => 'DAILY',
            'sequence' => $this->fixtureSequence++,
            'status' => 'LOCKED',
            'generation_source' => 'MANUAL',
            'generated_by' => $userId,
            'generated_at' => $date.' 12:00:00',
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides));
    }

    private function insertSupplierInvoice(
        int $batchId,
        int $companyId,
        int $currencyId,
        string $currency,
        string $payable,
        string $paymentStatus,
        string $instructionStatus,
        string $date,
    ): int {
        return (int) DB::table('supplier_settlement_invoices')->insertGetId([
            'uuid' => UuidService::generate(),
            'invoice_number' => 'ZFOV-SI-'.$this->nextToken(),
            'batch_id' => $batchId,
            'supplier_company_id' => $companyId,
            'supplier_company_name_snapshot' => 'Overview fixture supplier',
            'currency_id' => $currencyId,
            'currency_code_snapshot' => $currency,
            'payable_total' => $payable,
            'payment_status' => $paymentStatus,
            'instruction_status' => $instructionStatus,
            'issued_at' => $date.' 12:00:00',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertSupplierPayment(
        int $invoiceId,
        int $companyId,
        int $userId,
        int $currencyId,
        string $currency,
        string $amount,
        string $entryType,
        string $confirmedAt,
        ?int $reversesPaymentId = null,
    ): int {
        $token = $this->nextToken();

        return (int) DB::table('supplier_payments')->insertGetId([
            'uuid' => UuidService::generate(),
            'payment_number' => 'ZFOV-SP-'.$token,
            'entry_type' => $entryType,
            'invoice_id' => $invoiceId,
            'bank_export_line_id' => null,
            'supplier_company_id' => $companyId,
            'currency_id' => $currencyId,
            'currency_code_snapshot' => $currency,
            'amount' => $amount,
            'confirmed_by' => $userId,
            'confirmed_at' => $confirmedAt,
            'reverses_payment_id' => $reversesPaymentId,
            'reversal_reason' => $entryType === 'REVERSAL' ? 'Overview fixture reversal' : null,
            'idempotency_key' => 'ZFOV-SPK-'.$token,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function insertResellerBatch(int $userId, string $date, array $overrides = []): int
    {
        return (int) DB::table('reseller_settlement_batches')->insertGetId(array_merge([
            'uuid' => UuidService::generate(),
            'batch_number' => 'ZFOV-RB-'.$this->nextToken(),
            'market_id' => 880000201,
            'market_code_snapshot' => 'LK',
            'timezone_snapshot' => 'Asia/Colombo',
            'settlement_date' => $date,
            'kind' => 'DAILY',
            'sequence' => $this->fixtureSequence++,
            'status' => 'LOCKED',
            'generation_source' => 'MANUAL',
            'generated_by' => $userId,
            'generated_at' => $date.' 12:00:00',
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function insertResellerInvoice(int $batchId, int $resellerId, int $currencyId, string $currency, array $overrides = []): int
    {
        return (int) DB::table('reseller_settlement_invoices')->insertGetId(array_merge([
            'uuid' => UuidService::generate(),
            'invoice_number' => 'ZFOV-RI-'.$this->nextToken(),
            'batch_id' => $batchId,
            'reseller_id' => $resellerId,
            'reseller_company_id' => null,
            'reseller_name_snapshot' => 'Overview fixture reseller',
            'currency_id' => $currencyId,
            'currency_code_snapshot' => $currency,
            'gross_earnings_total' => '0.00',
            'debt_deduction_total' => '0.00',
            'adjustment_total' => '0.00',
            'transfer_fee_amount' => '0.00',
            'transfer_fee_status' => 'transfer_fee_not_configured',
            'previous_invoice_offset_total' => '0.00',
            'net_payable' => '0.00',
            'amount_paid' => '0.00',
            'offset_applied_total' => '0.00',
            'outstanding_balance' => '0.00',
            'payment_status' => 'UNPAID',
            'instruction_status' => 'ACTIVE',
            'issued_at' => '2037-06-10 12:00:00',
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides));
    }

    private function insertResellerPayment(
        int $invoiceId,
        int $resellerId,
        int $currencyId,
        string $currency,
        string $amount,
        string $entryType,
        string $confirmedAt,
        ?int $reversesPaymentId = null,
    ): int {
        $token = $this->nextToken();

        return (int) DB::table('reseller_payments')->insertGetId([
            'uuid' => UuidService::generate(),
            'payment_number' => 'ZFOV-RP-'.$token,
            'entry_type' => $entryType,
            'invoice_id' => $invoiceId,
            'reseller_id' => $resellerId,
            'reseller_company_id' => null,
            'currency_id' => $currencyId,
            'currency_code_snapshot' => $currency,
            'amount' => $amount,
            'confirmed_by' => $resellerId,
            'confirmed_at' => $confirmedAt,
            'reverses_payment_id' => $reversesPaymentId,
            'reversal_reason' => $entryType === 'REVERSAL' ? 'Overview fixture reversal' : null,
            'idempotency_key' => 'ZFOV-RPK-'.$token,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertIntroducerBatch(
        int $userId,
        int $currencyId,
        string $currency,
        int $year,
        int $month,
        string $payable,
        string $status,
        int $marketId = 880000301,
    ): int {
        return (int) DB::table('introducer_bonus_monthly_batches')->insertGetId([
            'uuid' => UuidService::generate(),
            'batch_number' => 'ZFOV-IB-'.$this->nextToken(),
            'market_id' => $marketId,
            'market_code_snapshot' => $currency === 'MYR' ? 'MY' : 'LK',
            'timezone_snapshot' => 'Asia/Colombo',
            'period_year' => $year,
            'period_month' => $month,
            'currency_id' => $currencyId,
            'currency_code_snapshot' => $currency,
            'bonus_rate_snapshot' => '1.00',
            'payable_total' => $payable,
            'line_count' => 0,
            'status' => $status,
            'generation_source' => 'MANUAL',
            'generated_by' => $userId,
            'generated_at' => sprintf('%04d-%02d-01 12:00:00', $year, $month),
            'rebuild_count' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertIntroducerPayment(
        int $batchId,
        int $userId,
        int $currencyId,
        string $currency,
        string $amount,
        string $paidOn,
    ): void {
        DB::table('introducer_bonus_payments')->insert([
            'uuid' => UuidService::generate(),
            'batch_id' => $batchId,
            'amount' => $amount,
            'currency_id' => $currencyId,
            'currency_code_snapshot' => $currency,
            'paid_on' => $paidOn,
            'reference' => 'ZFOV-'.$this->nextToken(),
            'recorded_by' => $userId,
            'recorded_at' => $paidOn.' 12:00:00',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertExpense(
        int $userId,
        int $currencyId,
        string $currency,
        string $amount,
        string $date,
        string $status,
        ?int $correctsExpenseId = null,
    ): int {
        return (int) DB::table('company_expenses')->insertGetId([
            'uuid' => UuidService::generate(),
            'expense_reference' => 'ZFOV-EX-'.$this->nextToken(),
            'expense_date' => $date,
            'category' => 'RENT',
            'description' => 'Overview fixture expense',
            'payee' => null,
            'currency_id' => $currencyId,
            'currency_code' => $currency,
            'amount' => $amount,
            'status' => $status,
            'created_by' => $userId,
            'voided_by' => $status === 'VOIDED' ? $userId : null,
            'voided_at' => $status === 'VOIDED' ? $date.' 12:00:00' : null,
            'void_reason' => $status === 'VOIDED' ? 'Overview fixture void' : null,
            'corrects_expense_id' => $correctsExpenseId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}

<?php

namespace Tests\Feature\Expense;

use App\Models\User;
use App\Services\Expense\AdminCompanyExpenseListService;
use App\Services\FileServer\FileProxyService;
use Feeder\Core\Authorization\Menu\AdminMenu;
use Feeder\Core\Authorization\Menu\Menu;
use Feeder\Core\Authorization\Services\MenuService;
use Feeder\Core\Authorization\Services\PermissionService;
use Feeder\Core\Enums\CompanyExpenseCategory;
use Feeder\Core\Enums\CompanyExpenseStatus;
use Feeder\Core\Enums\FileCategory;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Enums\UserType;
use Feeder\Core\Models\CompanyExpense;
use Feeder\Core\Models\Currency;
use Feeder\Core\Models\File;
use Feeder\Core\Services\Expense\CompanyExpenseLedgerService;
use Feeder\Core\Services\Expense\RecordCompanyExpenseData;
use Feeder\Core\Services\FileService;
use Feeder\Core\Services\UuidService;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Mockery;
use PDO;
use RuntimeException;
use Tests\TestCase;

/**
 * Company expense ledger on an isolated MySQL database.
 *
 * Never opens the shared dropshipping database and never runs migrations.
 */
class CompanyExpenseLedgerTest extends TestCase
{
    private const ISOLATED_MYSQL_DATABASE = 'dropshipping_company_expense_test';

    /** @var list<string> */
    private array $allowedPermissions = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->useIsolatedMysqlDatabase();
        config(['cache.default' => 'array']);
        $this->createSchema();
        $this->allowPermissions([]);
    }

    public function test_isolated_database_is_not_dropshipping(): void
    {
        $active = (string) DB::select('select database() as name')[0]->name;

        $this->assertSame(self::ISOLATED_MYSQL_DATABASE, $active);
        $this->assertNotSame('dropshipping', $active);
        $this->assertNotSame('dropshipping', (string) DB::connection()->getDatabaseName());
    }

    public function test_migration_files_declare_the_ledger_without_seeded_expenses(): void
    {
        $root = dirname(base_path());
        $table = file_get_contents($root.'/dropshipping-db/database/migrations/2026_10_22_190000_create_company_expenses_table.php');
        $permissions = file_get_contents($root.'/dropshipping-db/database/migrations/2026_10_22_190001_add_company_expense_permissions.php');

        $this->assertIsString($table);
        $this->assertIsString($permissions);

        foreach ([
            'expense_reference',
            'expense_date',
            'description',
            'category',
            'amount',
            'currency_id',
            'currency_code',
            'payee',
            'supporting_document_file_uuid',
            'created_by',
            'status',
            'voided_by',
            'voided_at',
            'void_reason',
            'corrects_expense_id',
        ] as $column) {
            $this->assertStringContainsString($column, $table);
        }

        $this->assertStringNotContainsString('insert(', strtolower($table));
        $this->assertStringContainsString("'expenses.view'", $permissions);
        $this->assertStringContainsString("'expenses.create'", $permissions);
        $this->assertStringContainsString("'expenses.void'", $permissions);
        $this->assertStringNotContainsString('expenses.delete', $permissions);
        $this->assertStringNotContainsString('expenses.update', $permissions);
    }

    public function test_routes_and_menu_expose_view_create_and_void_only(): void
    {
        $this->assertTrue(Route::has('expenses.index'));
        $this->assertTrue(Route::has('expenses.create'));
        $this->assertTrue(Route::has('expenses.store'));
        $this->assertTrue(Route::has('expenses.show'));
        $this->assertTrue(Route::has('expenses.void'));
        $this->assertFalse(Route::has('expenses.update'));
        $this->assertFalse(Route::has('expenses.destroy'));

        $expenses = null;
        foreach (AdminMenu::build()->getSections() as $section) {
            foreach ($section->getItems() as $item) {
                if ($item->getTitle() === 'Expenses') {
                    $expenses = $item;
                }
            }
        }

        $this->assertNotNull($expenses);
        $this->assertSame('expenses.index', $expenses->getRoute());
        $this->assertSame('expenses.view', $expenses->getPermission());

        $hidden = $this->makeAdmin();
        $this->allowPermissions(['dashboard.view']);
        $this->assertNotContains('Expenses', $this->menuTitles(app(MenuService::class)->getForUser($hidden)));

        $this->allowPermissions(['expenses.view']);
        $titles = $this->menuTitles(app(MenuService::class)->getForUser($hidden));
        $this->assertContains('Expenses', $titles);
    }

    public function test_authorization_blocks_guests_and_missing_permissions(): void
    {
        $admin = $this->makeAdmin();
        $currency = $this->makeCurrency('LKR', 'Sri Lankan Rupee');
        $this->allowPermissions(['expenses.view', 'expenses.create', 'expenses.void']);
        $expense = $this->record($admin, $currency->id, '1000.00', 'LKR rent');

        $this->get(route('expenses.index'))->assertRedirect(route('login'));
        $this->post(route('expenses.store'), $this->payload($currency->id))->assertRedirect(route('login'));

        $this->allowPermissions([]);
        $this->actingAs($admin)->get(route('expenses.index'))->assertForbidden();
        $this->actingAs($admin)->get(route('expenses.show', $expense))->assertForbidden();
        $this->actingAs($admin)->post(route('expenses.store'), $this->payload($currency->id))->assertForbidden();
        $this->actingAs($admin)
            ->post(route('expenses.void', $expense), ['void_reason' => 'Not an expense'])
            ->assertForbidden();
        $this->assertSame(CompanyExpenseStatus::POSTED, $expense->fresh()->status);

        $this->allowPermissions(['expenses.view']);
        $this->actingAs($admin)
            ->get(route('expenses.index'))
            ->assertOk()
            ->assertSee('Expenses')
            ->assertDontSee('Record expense');
        $this->actingAs($admin)
            ->post(route('expenses.store'), $this->payload($currency->id, ['description' => 'Should not save']))
            ->assertForbidden();
        $this->actingAs($admin)
            ->get(route('expenses.show', $expense))
            ->assertOk()
            ->assertDontSee('Void this expense');
        $this->assertSame(1, CompanyExpense::query()->count());
    }

    public function test_validation_rejects_invalid_amounts_categories_and_currencies(): void
    {
        $admin = $this->makeAdmin();
        $lkr = $this->makeCurrency('LKR', 'Sri Lankan Rupee');
        $inactive = $this->makeCurrency('USD', 'US Dollar', false);
        $this->allowPermissions(['expenses.view', 'expenses.create']);

        $cases = [
            ['amount' => '0.00', 'error' => 'amount'],
            ['amount' => '-5.00', 'error' => 'amount'],
            ['amount' => '1e2', 'error' => 'amount'],
            ['amount' => '10.555', 'error' => 'amount'],
            ['amount' => '10.5.0', 'error' => 'amount'],
            ['category' => 'COURIER_REMITTANCE', 'error' => 'category'],
            ['category' => 'SUPPLIER_INVOICE', 'error' => 'category'],
            ['category' => 'RESELLER_SETTLEMENT', 'error' => 'category'],
            ['category' => 'TRANSFER_FEE', 'error' => 'category'],
            ['description' => '   ', 'error' => 'description'],
            ['expense_date' => '2026-02-31', 'error' => 'expense_date'],
            ['currency_id' => $inactive->id, 'error' => 'currency_id'],
            ['currency_id' => 999999, 'error' => 'currency_id'],
        ];

        foreach ($cases as $case) {
            $error = $case['error'];
            unset($case['error']);

            $this->actingAs($admin)
                ->from(route('expenses.create'))
                ->post(route('expenses.store'), $this->payload($lkr->id, $case))
                ->assertRedirect(route('expenses.create'))
                ->assertSessionHasErrors($error);
        }

        $this->assertSame(0, CompanyExpense::query()->count());
        $this->assertNull(CompanyExpenseCategory::tryFrom('COURIER_REMITTANCE'));
        $this->assertNull(CompanyExpenseCategory::tryFrom('TRANSFER_FEE'));

        $this->actingAs($admin)
            ->from(route('expenses.index'))
            ->get(route('expenses.index', ['category' => 'COURIER_REMITTANCE']))
            ->assertRedirect(route('expenses.index'))
            ->assertSessionHasErrors('category');
    }

    public function test_create_list_view_filters_and_pagination(): void
    {
        $admin = $this->makeAdmin();
        $lkr = $this->makeCurrency('LKR', 'Sri Lankan Rupee');
        $myr = $this->makeCurrency('MYR', 'Malaysian Ringgit');
        $this->allowPermissions(['expenses.view', 'expenses.create', 'expenses.void']);

        $this->actingAs($admin)
            ->post(route('expenses.store'), $this->payload($lkr->id, [
                'expense_date' => '2026-10-01',
                'category' => 'RENT',
                'description' => 'October office rent',
                'amount' => '1000.00',
                'payee' => 'Landlord',
            ]))
            ->assertRedirect();

        $rent = CompanyExpense::query()->firstOrFail();
        $this->assertSame(CompanyExpenseStatus::POSTED, $rent->status);
        $this->assertMatchesRegularExpression('/^EXP-\d{8}-0001$/', $rent->expense_reference);
        $this->assertSame('1000.00', $rent->amountString());
        $this->assertSame('LKR', $rent->currency_code);
        $this->assertSame((int) $lkr->id, (int) $rent->currency_id);
        $this->assertSame((int) $admin->id, (int) $rent->created_by);
        $this->assertSame('2026-10-01', $rent->expense_date?->toDateString());
        $this->assertNull($rent->supporting_document_file_uuid);
        $this->assertNotNull($rent->created_at);

        $this->actingAs($admin)
            ->get(route('expenses.show', $rent))
            ->assertOk()
            ->assertSee($rent->expense_reference)
            ->assertSee('October office rent')
            ->assertSee('Landlord')
            ->assertSee('LKR 1,000.00')
            ->assertSee('No supporting document was attached.')
            ->assertSee($admin->email);

        $this->record($admin, $lkr->id, '200.50', 'October utilities', [
            'expenseDate' => '2026-10-15',
            'category' => CompanyExpenseCategory::UTILITIES,
            'payee' => 'Power Co',
        ]);
        $this->record($admin, $myr->id, '80.00', 'Hosting subscription', [
            'expenseDate' => '2026-10-20',
            'category' => CompanyExpenseCategory::SOFTWARE,
            'payee' => 'Host',
        ]);
        $voided = $this->record($admin, $lkr->id, '500.00', 'Duplicate stationery', [
            'expenseDate' => '2026-10-18',
            'category' => CompanyExpenseCategory::OFFICE,
        ]);
        app(CompanyExpenseLedgerService::class)->void($voided, $admin, 'Entered against the wrong vendor');

        $this->actingAs($admin)
            ->get(route('expenses.index'))
            ->assertOk()
            ->assertSee('data-posted-total="LKR:1200.50"', false)
            ->assertSee('data-posted-total="MYR:80.00"', false)
            ->assertDontSee('data-posted-total="LKR:1700.50"', false)
            ->assertSee($rent->expense_reference)
            ->assertSee('Hosting subscription');

        $this->actingAs($admin)
            ->get(route('expenses.index', [
                'date_from' => '2026-10-01',
                'date_to' => '2026-10-10',
            ]))
            ->assertOk()
            ->assertSee('October office rent')
            ->assertDontSee('October utilities')
            ->assertDontSee('Hosting subscription');

        $this->actingAs($admin)
            ->get(route('expenses.index', ['category' => 'SOFTWARE']))
            ->assertOk()
            ->assertSee('Hosting subscription')
            ->assertDontSee('October office rent');

        $this->actingAs($admin)
            ->get(route('expenses.index', ['currency_id' => $myr->id]))
            ->assertOk()
            ->assertSee('Hosting subscription')
            ->assertDontSee('October utilities');

        $this->actingAs($admin)
            ->get(route('expenses.index', ['status' => 'VOIDED', 'search' => 'stationery']))
            ->assertOk()
            ->assertSee('Duplicate stationery')
            ->assertDontSee('October office rent')
            ->assertSee('data-posted-total="LKR:1200.50"', false);

        $this->actingAs($admin)
            ->get(route('expenses.index', ['search' => 'Landlord']))
            ->assertOk()
            ->assertSee('October office rent')
            ->assertDontSee('Power Co');

        for ($day = 1; $day <= 16; $day++) {
            $this->record($admin, $lkr->id, '10.00', sprintf('Paged expense %02d', $day), [
                'expenseDate' => sprintf('2026-01-%02d', $day),
                'category' => CompanyExpenseCategory::OFFICE,
                'payee' => null,
            ]);
        }

        $this->assertSame(15, AdminCompanyExpenseListService::PER_PAGE);

        $this->actingAs($admin)
            ->get(route('expenses.index', ['search' => 'Paged expense', 'page' => 1]))
            ->assertOk()
            ->assertSeeText('Showing 1 to 15 of 16 entries')
            ->assertSee('Paged expense 16')
            ->assertDontSee('Paged expense 01');

        $this->actingAs($admin)
            ->get(route('expenses.index', ['search' => 'Paged expense', 'page' => 2]))
            ->assertOk()
            ->assertSeeText('Showing 16 to 16 of 16 entries')
            ->assertSee('Paged expense 01')
            ->assertDontSee('Paged expense 16');
    }

    public function test_currencies_stay_separate_and_voided_rows_leave_posted_totals(): void
    {
        $admin = $this->makeAdmin();
        $lkr = $this->makeCurrency('LKR', 'Sri Lankan Rupee');
        $myr = $this->makeCurrency('MYR', 'Malaysian Ringgit');
        $ledger = app(CompanyExpenseLedgerService::class);

        $first = $this->record($admin, $lkr->id, '10.10', 'LKR expense');
        $second = $this->record($admin, $lkr->id, '0.20', 'LKR extra');
        $malaysia = $this->record($admin, $myr->id, '20.20', 'MYR expense');
        $removed = $this->record($admin, $lkr->id, '100.00', 'LKR to void');

        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $bindings = array_map(static fn (mixed $binding): string => is_scalar($binding) ? (string) $binding : '', $query->bindings);
            $queries[] = strtolower($query->sql.' '.implode(' ', $bindings));
        });

        $totals = $ledger->postedTotalsByCurrency();
        $sql = implode("\n", $queries);

        $this->assertSame('110.30', $totals['LKR']);
        $this->assertSame('20.20', $totals['MYR']);
        $this->assertCount(2, $totals);
        $this->assertStringContainsString('company_expenses', $sql);
        $this->assertStringContainsString('posted', $sql);
        $this->assertStringNotContainsString('courier', $sql);
        $this->assertStringNotContainsString('supplier_settlement', $sql);
        $this->assertStringNotContainsString('reseller_settlement', $sql);
        $this->assertStringNotContainsString('supplier_payments', $sql);
        $this->assertStringNotContainsString('reseller_payments', $sql);

        $ledger->void($removed, $admin, 'Recorded in error');

        $afterVoid = $ledger->postedTotalsByCurrency();
        $this->assertSame('10.30', $afterVoid['LKR']);
        $this->assertSame('20.20', $afterVoid['MYR']);
        $this->assertSame('100.00', $removed->fresh()->amountString());
        $this->assertSame('LKR', $first->fresh()->currency_code);
        $this->assertSame('MYR', $malaysia->fresh()->currency_code);
        $this->assertSame('0.20', $second->fresh()->amountString());

        $source = (string) file_get_contents((new \ReflectionClass(CompanyExpenseLedgerService::class))->getFileName());
        $this->assertStringNotContainsString('CourierRemittance', $source);
        $this->assertStringNotContainsString('SupplierSettlement', $source);
        $this->assertStringNotContainsString('ResellerSettlement', $source);
        $this->assertStringNotContainsString('transfer_fee', $source);
    }

    public function test_void_keeps_the_original_record_and_correction_does_not_change_it(): void
    {
        $admin = $this->makeAdmin();
        $other = $this->makeAdmin();
        $lkr = $this->makeCurrency('LKR', 'Sri Lankan Rupee');
        $myr = $this->makeCurrency('MYR', 'Malaysian Ringgit');
        $this->allowPermissions(['expenses.view', 'expenses.create', 'expenses.void']);

        $expense = $this->record($admin, $lkr->id, '1000.00', 'Office rent');
        $createdAt = $expense->created_at?->toDateTimeString();

        $this->actingAs($other)
            ->from(route('expenses.show', $expense))
            ->post(route('expenses.void', $expense), ['void_reason' => ' '])
            ->assertRedirect(route('expenses.show', $expense))
            ->assertSessionHasErrors('void_reason');
        $this->assertSame(CompanyExpenseStatus::POSTED, $expense->fresh()->status);

        $this->actingAs($other)
            ->post(route('expenses.void', $expense), ['void_reason' => 'Wrong amount entered'])
            ->assertRedirect(route('expenses.show', $expense))
            ->assertSessionHas('success');

        $voided = $expense->fresh();
        $this->assertNotNull($voided);
        $this->assertSame(CompanyExpenseStatus::VOIDED, $voided->status);
        $this->assertSame('1000.00', $voided->amountString());
        $this->assertSame('LKR', $voided->currency_code);
        $this->assertSame((int) $lkr->id, (int) $voided->currency_id);
        $this->assertSame((int) $admin->id, (int) $voided->created_by);
        $this->assertSame($createdAt, $voided->created_at?->toDateTimeString());
        $this->assertSame((int) $other->id, (int) $voided->voided_by);
        $this->assertSame('Wrong amount entered', $voided->void_reason);
        $this->assertNotNull($voided->voided_at);

        $this->actingAs($other)
            ->get(route('expenses.show', $voided))
            ->assertOk()
            ->assertSee('Wrong amount entered')
            ->assertSee($other->email)
            ->assertDontSee('Void this expense');

        try {
            app(CompanyExpenseLedgerService::class)->void($voided, $other, 'Void again');
            $this->fail('A voided expense was voided again.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('expense', $exception->errors());
        }

        $this->actingAs($admin)
            ->post(route('expenses.store'), $this->payload($myr->id, [
                'amount' => '25.00',
                'description' => 'Wrong currency correction',
                'corrects_expense_reference' => $voided->expense_reference,
            ]))
            ->assertSessionHasErrors('corrects_expense_reference');

        $this->actingAs($admin)
            ->post(route('expenses.store'), $this->payload($lkr->id, [
                'amount' => '1250.00',
                'description' => 'Corrected office rent',
                'corrects_expense_reference' => $voided->expense_reference,
            ]))
            ->assertRedirect();

        $correction = CompanyExpense::query()->where('description', 'Corrected office rent')->firstOrFail();
        $original = $voided->fresh();
        $this->assertSame((int) $original->id, (int) $correction->corrects_expense_id);
        $this->assertSame('1250.00', $correction->amountString());
        $this->assertSame('1000.00', $original->amountString());
        $this->assertSame(CompanyExpenseStatus::VOIDED, $original->status);
        $this->assertSame(CompanyExpenseStatus::POSTED, $correction->status);

        $this->actingAs($admin)
            ->get(route('expenses.show', $original))
            ->assertOk()
            ->assertSee($correction->expense_reference);

        $this->actingAs($admin)
            ->from(route('expenses.create'))
            ->post(route('expenses.store'), $this->payload($lkr->id, [
                'amount' => '1300.00',
                'description' => 'Second correction',
                'corrects_expense_reference' => $original->expense_reference,
            ]))
            ->assertSessionHasErrors('corrects_expense_reference');

        $this->assertSame(2, CompanyExpense::query()->count());
        $this->assertSame(['LKR' => '1250.00'], app(CompanyExpenseLedgerService::class)->postedTotalsByCurrency());
    }

    public function test_supporting_document_uses_the_file_record_and_expense_documents_are_protected(): void
    {
        $admin = $this->makeAdmin();
        $lkr = $this->makeCurrency('LKR', 'Sri Lankan Rupee');
        $this->allowPermissions(['expenses.view', 'expenses.create']);

        $files = Mockery::mock(FileService::class);
        $files->shouldReceive('upload')->once()->andReturnUsing(function () {
            File::query()->create([
                'uuid' => 'EXPDOC0001',
                'application' => 'ADMIN',
                'entity_type' => 'COMPANY_EXPENSE',
                'entity_uuid' => 'ENTITY0001',
                'category' => FileCategory::EXPENSE_DOCUMENT->value,
                'disk' => 'feeder',
                'path' => 'expenses/EXPDOC0001.pdf',
                'original_name' => 'rent-receipt.pdf',
                'extension' => 'pdf',
                'mime_type' => 'application/pdf',
                'size' => 1200,
                'visibility' => 'PRIVATE',
                'status' => 'ACTIVE',
            ]);

            return ['file' => ['uuid' => 'EXPDOC0001', 'original_name' => 'ignored-client-name.pdf']];
        });
        $this->app->instance(FileService::class, $files);

        $this->actingAs($admin)
            ->post(route('expenses.store'), $this->payload($lkr->id, [
                'description' => 'Rent with receipt',
                'supporting_document' => UploadedFile::fake()->create('rent-receipt.pdf', 20, 'application/pdf'),
            ]))
            ->assertRedirect();

        $expense = CompanyExpense::query()->where('description', 'Rent with receipt')->firstOrFail();
        $this->assertSame('EXPDOC0001', $expense->supporting_document_file_uuid);
        $this->assertSame('rent-receipt.pdf', $expense->supporting_document_original_name);

        $this->actingAs($admin)
            ->get(route('expenses.show', $expense))
            ->assertOk()
            ->assertSee('rent-receipt.pdf')
            ->assertSee('EXPDOC0001')
            ->assertSee(route('files.view', 'EXPDOC0001'), false);

        $proof = File::query()->create([
            'uuid' => 'PAYPROOF01',
            'application' => 'ADMIN',
            'entity_type' => 'ORDER_PAYMENT',
            'entity_uuid' => 'ORDER00001',
            'category' => FileCategory::PAYMENT_PROOF->value,
            'disk' => 'feeder',
            'path' => 'proofs/PAYPROOF01.pdf',
            'original_name' => 'slip.pdf',
            'extension' => 'pdf',
            'mime_type' => 'application/pdf',
            'size' => 100,
            'visibility' => 'PRIVATE',
            'status' => 'ACTIVE',
        ]);

        $proxy = Mockery::mock(FileProxyService::class);
        $proxy->shouldReceive('view')->once()->andReturn(new Response('expense-document', 200));
        $this->app->instance(FileProxyService::class, $proxy);

        $this->allowPermissions(['expenses.view']);
        $this->actingAs($admin)
            ->get(route('files.view', 'EXPDOC0001'))
            ->assertOk()
            ->assertSee('expense-document');

        $this->allowPermissions([]);
        $this->actingAs($admin)
            ->get(route('files.view', 'EXPDOC0001'))
            ->assertForbidden();

        $this->allowPermissions(['expenses.view']);
        $this->actingAs($admin)
            ->get(route('files.view', 'PAYPROOF01'))
            ->assertForbidden();

        $document = File::query()->where('uuid', 'EXPDOC0001')->firstOrFail();
        $this->assertFalse($document->delete());
        $this->assertFalse($proof->delete());
        $this->assertNotNull(File::query()->where('uuid', 'EXPDOC0001')->first());
        $this->assertNotNull(File::query()->where('uuid', 'PAYPROOF01')->first());
    }

    public function test_posted_amounts_cannot_be_edited_or_deleted(): void
    {
        $admin = $this->makeAdmin();
        $lkr = $this->makeCurrency('LKR', 'Sri Lankan Rupee');
        $this->allowPermissions(['expenses.view', 'expenses.create']);
        $expense = $this->record($admin, $lkr->id, '1000.00', 'Protected rent');

        $this->actingAs($admin)
            ->put(route('expenses.show', $expense), ['amount' => '1.00'])
            ->assertStatus(405);
        $this->actingAs($admin)
            ->patch(route('expenses.show', $expense), ['amount' => '1.00'])
            ->assertStatus(405);
        $this->actingAs($admin)
            ->delete(route('expenses.show', $expense))
            ->assertStatus(405);

        try {
            $expense->amount = '1.00';
            $expense->save();
            $this->fail('The posted amount was overwritten.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('expense', $exception->errors());
        }

        try {
            CompanyExpense::query()->whereKey($expense->id)->update(['amount' => '1.00']);
            $this->fail('A query update changed the posted amount.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('expense', $exception->errors());
        }

        $this->assertFalse($expense->fresh()->delete());

        try {
            CompanyExpense::query()->whereKey($expense->id)->delete();
            $this->fail('A query delete removed the expense.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('expense', $exception->errors());
        }

        $fresh = $expense->fresh();
        $this->assertNotNull($fresh);
        $this->assertSame('1000.00', $fresh->amountString());
        $this->assertSame('LKR', $fresh->currency_code);
        $this->assertSame(CompanyExpenseStatus::POSTED, $fresh->status);

        try {
            $lkr->forceDelete();
            $this->fail('The currency used by an expense was deleted.');
        } catch (QueryException) {
            $this->assertNotNull(Currency::query()->find($lkr->id));
        }

        try {
            $admin->forceDelete();
            $this->fail('The expense creator was deleted.');
        } catch (QueryException) {
            $this->assertNotNull(User::query()->find($admin->id));
        }

        $this->assertNotNull(CompanyExpense::query()->find($expense->id));
    }

    public function test_wrong_file_category_does_not_create_an_expense(): void
    {
        $admin = $this->makeAdmin();
        $lkr = $this->makeCurrency('LKR', 'Sri Lankan Rupee');
        $this->allowPermissions(['expenses.create']);

        File::query()->create([
            'uuid' => 'PAYPROOF02',
            'application' => 'ADMIN',
            'entity_type' => 'ORDER_PAYMENT',
            'entity_uuid' => 'ORDER00002',
            'category' => FileCategory::PAYMENT_PROOF->value,
            'disk' => 'feeder',
            'path' => 'proofs/PAYPROOF02.pdf',
            'original_name' => 'slip.pdf',
            'extension' => 'pdf',
            'mime_type' => 'application/pdf',
            'size' => 100,
            'visibility' => 'PRIVATE',
            'status' => 'ACTIVE',
        ]);

        $files = Mockery::mock(FileService::class);
        $files->shouldReceive('upload')->once()->andReturn([
            'file' => ['uuid' => 'PAYPROOF02', 'original_name' => 'slip.pdf'],
        ]);
        $this->app->instance(FileService::class, $files);

        $this->actingAs($admin)
            ->from(route('expenses.create'))
            ->post(route('expenses.store'), $this->payload($lkr->id, [
                'supporting_document' => UploadedFile::fake()->create('slip.pdf', 20, 'application/pdf'),
            ]))
            ->assertRedirect(route('expenses.create'))
            ->assertSessionHasErrors('supporting_document');

        $this->assertSame(0, CompanyExpense::query()->count());
    }

    private function useIsolatedMysqlDatabase(): void
    {
        $pdo = new PDO(
            'mysql:host='.env('DB_HOST', '127.0.0.1').';port='.env('DB_PORT', '3306'),
            (string) env('DB_USERNAME', 'root'),
            (string) env('DB_PASSWORD', 'admin'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        $database = self::ISOLATED_MYSQL_DATABASE;
        $pdo->exec(
            "CREATE DATABASE IF NOT EXISTS `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
        );
        $pdo = null;

        config([
            'database.default' => 'mysql',
            'database.connections.mysql.url' => null,
            'database.connections.mysql.host' => env('DB_HOST', '127.0.0.1'),
            'database.connections.mysql.port' => env('DB_PORT', '3306'),
            'database.connections.mysql.database' => self::ISOLATED_MYSQL_DATABASE,
            'database.connections.mysql.username' => env('DB_USERNAME', 'root'),
            'database.connections.mysql.password' => env('DB_PASSWORD', 'admin'),
        ]);
        DB::purge('mysql');
        DB::reconnect('mysql');

        $active = (string) DB::select('select database() as name')[0]->name;

        if ($active === 'dropshipping' || $active !== self::ISOLATED_MYSQL_DATABASE) {
            throw new RuntimeException('Refusing to use database ['.$active.'].');
        }
    }

    private function createSchema(): void
    {
        Schema::dropAllTables();

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('uuid', 10)->nullable();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->string('email')->nullable();
            $table->string('password')->nullable();
            $table->string('user_type')->nullable();
            $table->string('status')->nullable();
            $table->rememberToken();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('currencies', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('iso_code', 3)->unique();
            $table->string('name', 100);
            $table->string('symbol', 10);
            $table->unsignedTinyInteger('decimal_places')->default(2);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('files', function (Blueprint $table): void {
            $table->id();
            $table->string('uuid', 10)->unique();
            $table->string('application', 20);
            $table->string('entity_type', 30);
            $table->string('entity_uuid', 10);
            $table->string('category', 30);
            $table->string('disk', 30)->default('feeder');
            $table->string('path', 500);
            $table->string('original_name', 255);
            $table->string('extension', 20);
            $table->string('mime_type', 100);
            $table->unsignedBigInteger('size');
            $table->string('checksum', 64)->nullable();
            $table->string('visibility', 20)->default('PRIVATE');
            $table->string('status', 20)->default('ACTIVE');
            $table->json('metadata')->nullable();
            $table->string('uploaded_by', 10)->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('order_payment_submissions', function (Blueprint $table): void {
            $table->id();
            $table->string('slip_file_uuid', 10)->nullable();
            $table->timestamps();
        });

        Schema::create('company_expenses', function (Blueprint $table): void {
            $table->id();
            $table->string('uuid', 10)->unique();
            $table->string('expense_reference', 40)->unique();
            $table->date('expense_date');
            $table->string('category', 40);
            $table->text('description');
            $table->string('payee', 200)->nullable();
            $table->unsignedBigInteger('currency_id');
            $table->char('currency_code', 3);
            $table->decimal('amount', 15, 2);
            $table->string('supporting_document_file_uuid', 10)->nullable();
            $table->string('supporting_document_original_name', 255)->nullable();
            $table->string('status', 20);
            $table->unsignedBigInteger('created_by');
            $table->unsignedBigInteger('voided_by')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->text('void_reason')->nullable();
            $table->unsignedBigInteger('corrects_expense_id')->nullable();
            $table->timestamps();

            $table->unique('corrects_expense_id', 'company_expenses_one_correction_unique');
            $table->foreign('currency_id', 'company_expenses_currency_fk')
                ->references('id')->on('currencies')->restrictOnDelete()->cascadeOnUpdate();
            $table->foreign('created_by', 'company_expenses_created_by_fk')
                ->references('id')->on('users')->restrictOnDelete()->cascadeOnUpdate();
            $table->foreign('voided_by', 'company_expenses_voided_by_fk')
                ->references('id')->on('users')->restrictOnDelete()->cascadeOnUpdate();
            $table->foreign('corrects_expense_id', 'company_expenses_corrects_fk')
                ->references('id')->on('company_expenses')->restrictOnDelete()->cascadeOnUpdate();
            $table->foreign('supporting_document_file_uuid', 'company_expenses_document_fk')
                ->references('uuid')->on('files')->restrictOnDelete()->cascadeOnUpdate();
        });
    }

    /**
     * @param  list<string>  $permissions
     */
    private function allowPermissions(array $permissions): void
    {
        $this->allowedPermissions = $permissions;
        $permissionService = Mockery::mock(PermissionService::class);
        $permissionService->shouldReceive('hasPermission')
            ->andReturnUsing(fn ($user, string $permission): bool => in_array($permission, $this->allowedPermissions, true));
        $permissionService->shouldReceive('hasAnyPermission')
            ->andReturnUsing(fn ($user, array $permissions): bool => collect($permissions)->intersect($this->allowedPermissions)->isNotEmpty());
        $permissionService->shouldReceive('hasAllPermissions')
            ->andReturnUsing(fn ($user, array $permissions): bool => collect($permissions)->diff($this->allowedPermissions)->isEmpty());
        $this->app->instance(PermissionService::class, $permissionService);
    }

    private function makeAdmin(): User
    {
        return User::query()->create([
            'uuid' => UuidService::generate(),
            'email' => 'expense-admin-'.UuidService::generate().'@feeder.local',
            'password' => Hash::make('password'),
            'user_type' => UserType::SUPER_ADMIN->value,
            'status' => UserStatus::ACTIVE->value,
        ]);
    }

    private function makeCurrency(string $code, string $name, bool $active = true): Currency
    {
        return Currency::query()->create([
            'uuid' => (string) Str::uuid(),
            'iso_code' => $code,
            'name' => $name,
            'symbol' => $code,
            'decimal_places' => 2,
            'is_active' => $active,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(int $currencyId, array $overrides = []): array
    {
        return array_merge([
            'expense_date' => '2026-10-21',
            'category' => 'RENT',
            'description' => 'October office rent',
            'amount' => '1000.00',
            'currency_id' => $currencyId,
            'payee' => 'Landlord',
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function record(User $admin, int $currencyId, string $amount, string $description, array $overrides = []): CompanyExpense
    {
        return app(CompanyExpenseLedgerService::class)->record($admin, new RecordCompanyExpenseData(
            expenseDate: (string) ($overrides['expenseDate'] ?? '2026-10-21'),
            category: $overrides['category'] ?? CompanyExpenseCategory::RENT,
            description: $description,
            amount: $amount,
            currencyId: $currencyId,
            payee: $overrides['payee'] ?? 'Landlord',
        ));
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
                foreach ($item->getChildren() as $child) {
                    $titles[] = $child->getTitle();
                }
            }
        }

        return $titles;
    }
}

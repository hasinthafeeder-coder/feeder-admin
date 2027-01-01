<?php

namespace Tests\Feature\Reseller;

use Feeder\Core\Authorization\Services\PermissionService;
use Feeder\Core\Enums\CompanyStatus;
use Feeder\Core\Enums\PortalCode;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Enums\UserType;
use Feeder\Core\Models\Company;
use Feeder\Core\Models\CompanyBankAccount;
use Feeder\Core\Models\User;
use Feeder\Core\Services\Bank\SriLankaBankBranchCatalog;
use Feeder\Core\Services\UuidService;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Mockery;
use Tests\Support\SetsUpPortalRoles;
use Tests\Support\UsesMysqlTestDatabase;
use Tests\TestCase;

class AdminResellerProfileBankCatalogTest extends TestCase
{
    use SetsUpPortalRoles;
    use UsesMysqlTestDatabase;

    /**
     * @var list<string>
     */
    private array $allowedPermissions = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpMysqlTestDatabase();
        $this->allowPermissions(['resellers.view', 'companies.view', 'companies.update']);
    }

    protected function tearDown(): void
    {
        $this->tearDownMysqlTestDatabase();

        parent::tearDown();
    }

    public function test_reseller_profile_renders_shared_bank_catalog_options(): void
    {
        $reseller = $this->makeActiveReseller();
        $catalog = app(SriLankaBankBranchCatalog::class);
        $banks = $catalog->listBanks();
        $this->assertNotEmpty($banks);

        $response = $this->actingAs($this->makeAdmin())
            ->get(route('resellers.show', $reseller));

        $response->assertOk();
        $response->assertSee('id="resellerBankSelect"', false);
        $response->assertSee('id="resellerBranchSelect"', false);
        $response->assertSee($banks[0]['bank_name'], false);
        $response->assertSee('value="'.$banks[0]['bank_code'].'"', false);
        $response->assertDontSee('Peoples\'Bank', false);
        $response->assertSee(route('resellers.banks.branches', ['bankCode' => '__BANK__']), false);
    }

    public function test_bank_and_branch_catalog_endpoints_return_shared_catalog_data(): void
    {
        $catalog = app(SriLankaBankBranchCatalog::class);
        [$bank, $branches] = $this->firstBankWithBranches($catalog);
        $this->assertIsArray($branches);
        $this->assertNotEmpty($branches);

        $admin = $this->makeAdmin();

        $this->actingAs($admin)
            ->getJson(route('resellers.banks'))
            ->assertOk()
            ->assertJsonFragment([
                'bank_code' => $bank['bank_code'],
                'bank_name' => $bank['bank_name'],
            ]);

        $this->actingAs($admin)
            ->getJson(route('resellers.banks.branches', ['bankCode' => $bank['bank_code']]))
            ->assertOk()
            ->assertJsonPath('bank_code', $bank['bank_code'])
            ->assertJsonFragment([
                'branch_code' => $branches[0]['branch_code'],
                'branch_name' => $branches[0]['branch_name'],
            ]);

        $this->actingAs($admin)
            ->getJson(route('resellers.banks.branches', ['bankCode' => '999999']))
            ->assertStatus(422);
    }

    public function test_saved_bank_account_values_are_present_for_editing(): void
    {
        $reseller = $this->makeActiveReseller();
        $catalog = app(SriLankaBankBranchCatalog::class);
        [$bank, $branches] = $this->firstBankWithBranches($catalog);
        $branch = $branches[0];

        $account = CompanyBankAccount::query()->create([
            'uuid' => UuidService::generate(),
            'company_id' => $reseller->company_id,
            'account_name' => 'Saved Reseller Account',
            'account_number' => '1234567890',
            'bank_name' => $bank['bank_name'],
            'bank_code' => $bank['bank_code'],
            'branch_name' => $branch['branch_name'],
            'branch_code' => $branch['branch_code'],
        ]);

        $response = $this->actingAs($this->makeAdmin())
            ->get(route('resellers.show', $reseller));

        $response->assertOk();
        $response->assertSee('Saved Reseller Account', false);
        $response->assertSee('data-bank-code="'.$bank['bank_code'].'"', false);
        $response->assertSee('data-branch-code="'.$branch['branch_code'].'"', false);
        $response->assertSee(route('companies.bank-accounts.update', $account), false);
    }

    public function test_reseller_profile_shows_safe_error_when_bank_catalog_fails(): void
    {
        $reseller = $this->makeActiveReseller();

        $catalog = Mockery::mock(SriLankaBankBranchCatalog::class);
        $catalog->shouldReceive('listBanks')
            ->once()
            ->andThrow(new \RuntimeException('Catalog unavailable'));
        $this->app->instance(SriLankaBankBranchCatalog::class, $catalog);

        $response = $this->actingAs($this->makeAdmin())
            ->get(route('resellers.show', $reseller));

        $response->assertOk();
        $response->assertSee('Unable to load banks.', false);
        $response->assertSee('id="resellerBankSelect"', false);
    }

    public function test_bank_catalog_endpoint_returns_safe_error_when_catalog_fails(): void
    {
        $catalog = Mockery::mock(SriLankaBankBranchCatalog::class);
        $catalog->shouldReceive('listBanks')
            ->once()
            ->andThrow(new \RuntimeException('Catalog unavailable'));
        $this->app->instance(SriLankaBankBranchCatalog::class, $catalog);

        $this->actingAs($this->makeAdmin())
            ->getJson(route('resellers.banks'))
            ->assertStatus(503)
            ->assertJson([
                'message' => 'Unable to load banks.',
                'banks' => [],
            ]);
    }

    public function test_admin_can_update_reseller_bank_account_with_catalog_values(): void
    {
        $reseller = $this->makeActiveReseller();
        $catalog = app(SriLankaBankBranchCatalog::class);
        [$bank, $branches] = $this->firstBankWithBranches($catalog);
        $branch = $branches[0];
        $nextBranch = $branches[1] ?? $branch;

        $account = CompanyBankAccount::query()->create([
            'uuid' => UuidService::generate(),
            'company_id' => $reseller->company_id,
            'account_name' => 'Original Account',
            'account_number' => '1111111111',
            'bank_name' => $bank['bank_name'],
            'bank_code' => $bank['bank_code'],
            'branch_name' => $branch['branch_name'],
            'branch_code' => $branch['branch_code'],
        ]);

        $this->actingAs($this->makeAdmin())
            ->put(route('companies.bank-accounts.update', $account), [
                'account_name' => 'Updated Account',
                'account_number' => '2222222222',
                'bank_name' => $bank['bank_name'],
                'bank_code' => $bank['bank_code'],
                'branch_name' => $nextBranch['branch_name'],
                'branch_code' => $nextBranch['branch_code'],
            ])
            ->assertRedirect();

        $account->refresh();
        $this->assertSame('Updated Account', $account->account_name);
        $this->assertSame('2222222222', $account->account_number);
        $this->assertSame($nextBranch['branch_code'], $account->branch_code);
        $this->assertSame($bank['bank_code'], $account->bank_code);
    }

    /**
     * @return array{0: array{bank_code: string, bank_name: string}, 1: list<array{branch_code: string, branch_name: string}>}
     */
    private function firstBankWithBranches(SriLankaBankBranchCatalog $catalog): array
    {
        foreach ($catalog->listBanks() as $bank) {
            $branches = $catalog->listBranchesForBank($bank['bank_code']);

            if (is_array($branches) && $branches !== []) {
                return [$bank, $branches];
            }
        }

        $this->fail('The Sri Lankan bank catalogue has no bank with branches.');
    }

    private function makeActiveReseller(): User
    {
        $portal = $this->ensurePortal(PortalCode::RESELLER, 'Reseller Portal');

        $company = Company::query()->create([
            'uuid' => (string) Str::uuid(),
            'portal_id' => $portal->id,
            'name' => 'Bank Reseller '.Str::upper(Str::random(4)),
            'email' => 'reseller-'.Str::lower(Str::random(6)).'@feeder.local',
            'phone' => '078'.random_int(1000000, 9999999),
            'status' => CompanyStatus::ACTIVE->value,
        ]);

        $user = User::query()->create([
            'uuid' => (string) Str::uuid(),
            'company_id' => $company->id,
            'email' => $company->email,
            'phone' => $company->phone,
            'password' => Hash::make('password'),
            'user_type' => UserType::OWNER->value,
            'status' => UserStatus::ACTIVE->value,
            'phone_verified_at' => now(),
        ]);

        $company->forceFill(['owner_user_id' => $user->id])->save();

        return $user->fresh('company');
    }

    private function makeAdmin(): User
    {
        return User::query()->create([
            'uuid' => (string) Str::uuid(),
            'email' => 'admin-reseller-bank-'.Str::uuid().'@feeder.local',
            'phone' => '070'.random_int(1000000, 9999999),
            'password' => Hash::make('password'),
            'user_type' => UserType::SUPER_ADMIN->value,
            'status' => UserStatus::ACTIVE->value,
            'phone_verified_at' => now(),
        ]);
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
}

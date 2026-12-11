<?php

namespace Tests\Feature\Reseller;

use Feeder\Core\Authorization\Services\PermissionService;
use Feeder\Core\Enums\CompanyClassification;
use Feeder\Core\Enums\CompanyStatus;
use Feeder\Core\Enums\PortalCode;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Enums\UserType;
use Feeder\Core\Models\Company;
use Feeder\Core\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Mockery;
use Tests\Support\SetsUpPortalRoles;
use Tests\Support\UsesMysqlTestDatabase;
use Tests\TestCase;

class ResellerClassificationUpdateTest extends TestCase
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
        $this->allowPermissions(['resellers.view', 'resellers.approve']);
    }

    protected function tearDown(): void
    {
        $this->tearDownMysqlTestDatabase();

        parent::tearDown();
    }

    public function test_admin_can_update_reseller_classification(): void
    {
        $reseller = $this->makeActiveReseller(CompanyClassification::FULL_TIME);

        $response = $this->actingAs($this->makeAdmin())
            ->put(route('resellers.company-classification.update', $reseller), [
                'company_classification' => CompanyClassification::PART_TIME->value,
            ]);

        $response->assertRedirect(route('resellers.show', $reseller));
        $this->assertSame(
            CompanyClassification::PART_TIME,
            $reseller->company->fresh()->company_classification
        );
        $this->assertSame(UserStatus::ACTIVE, $reseller->fresh()->status);
        $this->assertSame(CompanyStatus::ACTIVE, $reseller->company->fresh()->status);
    }

    public function test_reseller_classification_update_requires_approve_permission(): void
    {
        $this->allowPermissions(['resellers.view']);
        $reseller = $this->makeActiveReseller(CompanyClassification::FULL_TIME);

        $response = $this->actingAs($this->makeAdmin())
            ->put(route('resellers.company-classification.update', $reseller), [
                'company_classification' => CompanyClassification::PART_TIME->value,
            ]);

        $response->assertForbidden();
        $this->assertSame(
            CompanyClassification::FULL_TIME,
            $reseller->company->fresh()->company_classification
        );
    }

    private function makeActiveReseller(CompanyClassification $classification): User
    {
        $portal = $this->ensurePortal(PortalCode::RESELLER, 'Reseller Portal');

        $company = Company::query()->create([
            'uuid' => (string) Str::uuid(),
            'portal_id' => $portal->id,
            'name' => 'Reseller '.Str::upper(Str::random(4)),
            'email' => 'reseller-'.Str::lower(Str::random(6)).'@feeder.local',
            'phone' => '078'.random_int(1000000, 9999999),
            'status' => CompanyStatus::ACTIVE->value,
            'company_classification' => $classification->value,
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
            'email' => 'admin-reseller-classification-'.Str::uuid().'@feeder.local',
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

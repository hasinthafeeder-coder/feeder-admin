<?php

namespace Tests\Feature\Sms;

use App\Services\Reseller\ResellerApprovalService;
use App\Services\Sms\AccountActivationSmsService;
use App\Services\Supplier\SupplierApprovalService;
use Feeder\Core\Enums\CompanyClassification;
use Feeder\Core\Enums\CompanyStatus;
use Feeder\Core\Enums\PortalCode;
use Feeder\Core\Enums\SupplierType;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Enums\UserType;
use Feeder\Core\Models\Company;
use Feeder\Core\Models\Role;
use Feeder\Core\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\SetsUpMarketData;
use Tests\Support\SetsUpPortalRoles;
use Tests\Support\UsesMysqlTestDatabase;
use Tests\TestCase;

class AccountActivationSmsTest extends TestCase
{
    use SetsUpMarketData;
    use SetsUpPortalRoles;
    use UsesMysqlTestDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpMysqlTestDatabase();
        $this->seedMarketLookups();

        config([
            'feeder.sms.ipromo.username' => 'test-user',
            'feeder.sms.ipromo.api_key' => 'test-key',
            'feeder.sms.ipromo.endpoint' => 'https://apiv2.ipromo.lk/post/send-sms/',
        ]);
    }

    protected function tearDown(): void
    {
        $this->tearDownMysqlTestDatabase();

        parent::tearDown();
    }

    public function test_pending_supplier_approval_sends_activation_sms_to_personal_mobile(): void
    {
        Http::fake([
            'apiv2.ipromo.lk/*' => Http::response([
                'status' => 'SENDING',
                'status_code' => '100',
            ], 200),
        ]);

        $this->ensureOwnerRole(PortalCode::SUPPLIER);
        $supplier = $this->makePendingSupplier('0771234567', '0112223333');

        app(SupplierApprovalService::class)->approve(
            $supplier,
            SupplierType::STANDARD,
            CompanyClassification::FULL_TIME
        );

        $this->assertSame(UserStatus::ACTIVE, $supplier->fresh()->status);

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request): bool {
            $payload = $request->data();

            return ($payload['message'] ?? null) === AccountActivationSmsService::SUPPLIER_MESSAGE
                && ($payload['country_code'] ?? null) === '94'
                && ($payload['numbers'] ?? null) === '771234567'
                && ($payload['username'] ?? null) === 'test-user'
                && ($payload['api_key'] ?? null) === 'test-key';
        });
    }

    public function test_pending_reseller_approval_sends_activation_sms_to_personal_mobile(): void
    {
        Http::fake([
            'apiv2.ipromo.lk/*' => Http::response([
                'status' => 'SENDING',
                'status_code' => '100',
            ], 200),
        ]);

        $this->ensureOwnerRole(PortalCode::RESELLER);
        $reseller = $this->makePendingReseller('0779876543', '0114445555');

        app(ResellerApprovalService::class)->approve(
            $reseller,
            $this->countryByIso('LK')->uuid,
            [$this->marketByCode('lk')->uuid],
            null,
            CompanyClassification::FULL_TIME
        );

        $this->assertSame(UserStatus::ACTIVE, $reseller->fresh()->status);

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request): bool {
            $payload = $request->data();

            return ($payload['message'] ?? null) === AccountActivationSmsService::RESELLER_MESSAGE
                && ($payload['country_code'] ?? null) === '94'
                && ($payload['numbers'] ?? null) === '779876543';
        });
    }

    public function test_already_approved_supplier_is_not_sent_another_activation_sms(): void
    {
        Http::fake([
            'apiv2.ipromo.lk/*' => Http::response([
                'status' => 'SENDING',
                'status_code' => '100',
            ], 200),
        ]);

        $this->ensureOwnerRole(PortalCode::SUPPLIER);
        $supplier = $this->makePendingSupplier('0771112233', '0110001111');
        $service = app(SupplierApprovalService::class);

        $service->approve($supplier, SupplierType::STANDARD, CompanyClassification::FULL_TIME);
        $service->approve($supplier->fresh());

        Http::assertSentCount(1);
    }

    public function test_reseller_reactivation_does_not_send_activation_sms(): void
    {
        Http::fake([
            'apiv2.ipromo.lk/*' => Http::response([
                'status' => 'SENDING',
                'status_code' => '100',
            ], 200),
        ]);

        $ownerRole = $this->ensureOwnerRole(PortalCode::RESELLER);
        $reseller = $this->makeSuspendedReseller($ownerRole);

        app(ResellerApprovalService::class)->approve($reseller);

        $this->assertSame(UserStatus::ACTIVE, $reseller->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_failed_reseller_approval_does_not_send_activation_sms(): void
    {
        Http::fake([
            'apiv2.ipromo.lk/*' => Http::response([
                'status' => 'SENDING',
                'status_code' => '100',
            ], 200),
        ]);

        $reseller = $this->makePendingReseller('0775556667', '0117778888');

        Role::query()
            ->where('slug', 'owner')
            ->whereHas('portal', fn ($query) => $query->where('code', PortalCode::RESELLER->value))
            ->delete();

        try {
            app(ResellerApprovalService::class)->approve(
                $reseller,
                $this->countryByIso('LK')->uuid,
                [$this->marketByCode('lk')->uuid],
                null,
                CompanyClassification::FULL_TIME
            );
            $this->fail('Expected reseller approval to fail when owner role is missing.');
        } catch (ValidationException) {
            // expected
        }

        $this->assertSame(UserStatus::PENDING, $reseller->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_sms_gateway_failure_does_not_undo_successful_supplier_approval(): void
    {
        Http::fake([
            'apiv2.ipromo.lk/*' => Http::response([
                'status' => 'FAILED',
                'status_code' => '500',
            ], 500),
        ]);

        $this->ensureOwnerRole(PortalCode::SUPPLIER);
        $supplier = $this->makePendingSupplier('0772223334', '0119990000');

        $approved = app(SupplierApprovalService::class)->approve(
            $supplier,
            SupplierType::STANDARD,
            CompanyClassification::FULL_TIME
        );

        $this->assertTrue($approved);
        $this->assertSame(UserStatus::ACTIVE, $supplier->fresh()->status);
        $this->assertSame(CompanyStatus::ACTIVE, $supplier->company->fresh()->status);
        Http::assertSentCount(1);
    }

    private function makePendingSupplier(string $personalPhone, string $companyPhone): User
    {
        $portal = $this->ensurePortal(PortalCode::SUPPLIER, 'Supplier Portal');

        $company = Company::query()->create([
            'uuid' => (string) Str::uuid(),
            'portal_id' => $portal->id,
            'name' => 'Pending Supplier Co',
            'email' => 'sms-supplier-'.Str::lower(Str::random(6)).'@feeder.local',
            'phone' => $companyPhone,
            'status' => CompanyStatus::PENDING->value,
        ]);

        $user = User::query()->create([
            'uuid' => (string) Str::uuid(),
            'company_id' => $company->id,
            'email' => $company->email,
            'phone' => $personalPhone,
            'password' => Hash::make('password'),
            'user_type' => UserType::OWNER->value,
            'status' => UserStatus::PENDING->value,
            'phone_verified_at' => now(),
        ]);

        $company->forceFill(['owner_user_id' => $user->id])->save();

        return $user->fresh('company');
    }

    private function makePendingReseller(string $personalPhone, string $companyPhone): User
    {
        $portal = $this->ensurePortal(PortalCode::RESELLER, 'Reseller Portal');

        $company = Company::query()->create([
            'uuid' => (string) Str::uuid(),
            'portal_id' => $portal->id,
            'name' => 'Pending Reseller Co',
            'email' => 'sms-reseller-'.Str::lower(Str::random(6)).'@feeder.local',
            'phone' => $companyPhone,
            'status' => CompanyStatus::PENDING->value,
        ]);

        $user = User::query()->create([
            'uuid' => (string) Str::uuid(),
            'company_id' => $company->id,
            'email' => $company->email,
            'phone' => $personalPhone,
            'password' => Hash::make('password'),
            'user_type' => UserType::OWNER->value,
            'status' => UserStatus::PENDING->value,
            'phone_verified_at' => now(),
        ]);

        $company->forceFill(['owner_user_id' => $user->id])->save();

        return $user->fresh('company');
    }

    private function makeSuspendedReseller(Role $ownerRole): User
    {
        $portal = $this->ensurePortal(PortalCode::RESELLER, 'Reseller Portal');
        $homeCountry = $this->countryByIso('LK');

        $company = Company::query()->create([
            'uuid' => (string) Str::uuid(),
            'portal_id' => $portal->id,
            'name' => 'Suspended Reseller Co',
            'email' => 'sms-suspended-'.Str::lower(Str::random(6)).'@feeder.local',
            'phone' => '0111231231',
            'home_country_id' => $homeCountry->id,
            'status' => CompanyStatus::SUSPENDED->value,
        ]);

        $user = User::query()->create([
            'uuid' => (string) Str::uuid(),
            'company_id' => $company->id,
            'role_id' => $ownerRole->id,
            'email' => $company->email,
            'phone' => '0773334445',
            'password' => Hash::make('password'),
            'user_type' => UserType::OWNER->value,
            'status' => UserStatus::SUSPENDED->value,
            'phone_verified_at' => now(),
        ]);

        $company->forceFill(['owner_user_id' => $user->id])->save();

        return $user->fresh('company');
    }
}

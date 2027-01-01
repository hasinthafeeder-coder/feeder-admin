<?php

namespace Tests\Feature\Supplier;

use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Enums\UserType;
use Feeder\Core\Models\User;
use Feeder\Core\Services\Supplier\SupplierRegistrationInvitationService;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Support\SetsUpMarketData;
use Tests\Support\UsesMysqlTestDatabase;
use Tests\TestCase;

class AdminSupplierRegistrationUrlTest extends TestCase
{
    use SetsUpMarketData;
    use UsesMysqlTestDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpMysqlTestDatabase();
        $this->seedMarketLookups();
    }

    protected function tearDown(): void
    {
        $this->tearDownMysqlTestDatabase();

        parent::tearDown();
    }

    public function test_supplier_list_displays_path_based_registration_url(): void
    {
        config([
            'feeder.supplier_registration.portal_public_url' => 'https://supplier.feederglobal.tech',
            'feeder.supplier_registration.invitation_code' => '4821',
        ]);

        $expectedUrl = 'https://supplier.feederglobal.tech/auth/register/4821';

        $this->assertSame(
            $expectedUrl,
            app(SupplierRegistrationInvitationService::class)->registrationUrl()
        );

        $response = $this->actingAs($this->makeAdmin())
            ->get(route('suppliers.index'));

        $response->assertOk();
        $response->assertSee($expectedUrl, false);
        $response->assertDontSee('/auth/register?code=', false);
    }

    public function test_supplier_list_hides_registration_url_when_invitation_key_is_not_four_digits(): void
    {
        config([
            'feeder.supplier_registration.portal_public_url' => 'https://supplier.feederglobal.tech',
            'feeder.supplier_registration.invitation_code' => 'FEEDER_SUPP',
        ]);

        $this->assertNull(app(SupplierRegistrationInvitationService::class)->registrationUrl());

        $response = $this->actingAs($this->makeAdmin())
            ->get(route('suppliers.index'));

        $response->assertOk();
        $response->assertSee('SUPPLIER_REGISTRATION_INVITATION_CODE', false);
        $response->assertDontSee('/auth/register/', false);
    }

    private function makeAdmin(): User
    {
        return User::query()->create([
            'uuid' => (string) Str::uuid(),
            'email' => 'admin-supplier-invite-'.Str::uuid().'@feeder.local',
            'phone' => '070'.random_int(1000000, 9999999),
            'password' => Hash::make('password'),
            'user_type' => UserType::SUPER_ADMIN->value,
            'status' => UserStatus::ACTIVE->value,
            'phone_verified_at' => now(),
        ]);
    }
}

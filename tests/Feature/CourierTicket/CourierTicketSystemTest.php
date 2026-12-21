<?php

namespace Tests\Feature\CourierTicket;

use Feeder\Core\Enums\CourierTicketIssueType;
use Feeder\Core\Enums\CourierTicketStatus;
use Feeder\Core\Enums\OrderStatus;
use Feeder\Core\Enums\PortalCode;
use Feeder\Core\Enums\ShipmentStatus;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Enums\UserType;
use Feeder\Core\Models\Company;
use Feeder\Core\Models\Courier;
use Feeder\Core\Models\CourierService;
use Feeder\Core\Models\CourierTicket;
use Feeder\Core\Models\CourierUserAssignment;
use Feeder\Core\Models\Currency;
use Feeder\Core\Models\Customer;
use Feeder\Core\Models\Market;
use Feeder\Core\Models\Order;
use Feeder\Core\Models\Portal;
use Feeder\Core\Models\Role;
use Feeder\Core\Models\Shipment;
use Feeder\Core\Models\User;
use Feeder\Core\Models\UserProfile;
use Feeder\Core\Services\CourierTicket\CourierTicketService;
use Feeder\Core\Services\UuidService;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\UsesMysqlTestDatabase;
use Tests\TestCase;

class CourierTicketSystemTest extends TestCase
{
    use UsesMysqlTestDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMysqlTestDatabase();
        config(['cache.default' => 'array']);
        Storage::fake('local');
        $this->fakeFeederFilesApi();
    }

    private function fakeFeederFilesApi(): void
    {
        Http::fake(function (Request $request) {
            $url = $request->url();

            if (str_contains($url, '/api/files/upload')) {
                return Http::response([
                    'message' => 'File uploaded successfully.',
                    'file' => [
                        'uuid' => strtoupper(Str::random(10)),
                        'original_name' => 'evidence.jpg',
                        'mime_type' => 'image/jpeg',
                        'size' => 1024,
                    ],
                ], 201);
            }

            if (str_contains($url, '/api/files/') && (str_contains($url, '/view') || str_contains($url, '/download'))) {
                return Http::response('fake-ticket-image', 200, [
                    'Content-Type' => 'image/jpeg',
                ]);
            }

            return Http::response(['status' => 'ok'], 200);
        });
    }

    protected function tearDown(): void
    {
        $this->tearDownMysqlTestDatabase();
        parent::tearDown();
    }

    public function test_admin_can_create_edit_deactivate_and_reset_password_for_courier_user(): void
    {
        $admin = $this->createSuperAdmin();
        [$courier, $service] = $this->createCourierAndService('PromptX');
        $email = 'courier-'.Str::lower(Str::random(6)).'@feeder.local';

        $createRes = $this->actingAs($admin)->post(route('ui.courier-users.store'), [
            'first_name' => 'Kamal',
            'last_name' => 'Courier',
            'email' => $email,
            'password' => 'SecretPass123!',
            'password_confirmation' => 'SecretPass123!',
            'courier_service_id' => $service->id,
            'is_active' => '1',
        ]);

        $createRes->assertRedirect(route('ui.courier-users.index'));

        $this->actingAs($admin)
            ->get(route('ui.courier-users.index'))
            ->assertOk()
            ->assertSee('courier-badge-service', false)
            ->assertDontSee('bg-primary bg-opacity-10 text-primary', false);

        $courierUser = User::query()->where('email', $email)->first();
        $this->assertNotNull($courierUser);
        $this->assertTrue($courierUser->isCourierUser());
        $this->assertSame($service->id, $courierUser->assignedCourierServiceId());

        // Deactivate
        $this->actingAs($admin)
            ->post(route('ui.courier-users.deactivate', $courierUser->uuid))
            ->assertRedirect(route('ui.courier-users.index'));
        $this->assertSame(UserStatus::SUSPENDED, $courierUser->fresh()->status);

        // Activate
        $this->actingAs($admin)
            ->post(route('ui.courier-users.activate', $courierUser->uuid))
            ->assertRedirect(route('ui.courier-users.index'));
        $this->assertSame(UserStatus::ACTIVE, $courierUser->fresh()->status);

        // Reset password
        $this->actingAs($admin)
            ->post(route('ui.courier-users.reset-password', $courierUser->uuid), [
                'password' => 'NewSecret456!',
                'password_confirmation' => 'NewSecret456!',
            ])
            ->assertRedirect(route('ui.courier-users.edit', $courierUser->uuid));
        $this->assertTrue(Hash::check('NewSecret456!', $courierUser->fresh()->password));
    }

    public function test_courier_user_redirects_to_courier_tickets_on_login_and_cannot_access_admin_routes(): void
    {
        [, $service] = $this->createCourierAndService('FastTrack');
        $courierUser = $this->createCourierUser($service, 'CourierPass123!');

        $loginRes = $this->post(route('login'), [
            'email' => $courierUser->email,
            'password' => 'CourierPass123!',
        ]);

        $loginRes->assertRedirect(route('courier-tickets.index'));

        // Restricted from admin routes
        $this->actingAs($courierUser)->get(route('dashboard'))->assertForbidden();
        $this->actingAs($courierUser)->get(route('ui.courier-users.index'))->assertForbidden();
        $this->actingAs($courierUser)->get(route('resellers.index'))->assertForbidden();
    }

    public function test_courier_isolation_between_different_courier_services(): void
    {
        [$courierA, $serviceA] = $this->createCourierAndService('CourierA');
        [$courierB, $serviceB] = $this->createCourierAndService('CourierB');

        $userA = $this->createCourierUser($serviceA);
        $userB = $this->createCourierUser($serviceB);

        $reseller = $this->createResellerUser();
        $orderA = $this->createDispatchedOrder($reseller, $courierA, $serviceA, 'TRK-AAA-001');
        $orderB = $this->createDispatchedOrder($reseller, $courierB, $serviceB, 'TRK-BBB-002');

        /** @var CourierTicketService $service */
        $service = app(CourierTicketService::class);
        $fileA = UploadedFile::fake()->image('evidence-a.jpg');
        $ticketA = $service->createTicket($reseller, $orderA, CourierTicketIssueType::MISSING_ORDER, 'Missing parcel A', [$fileA]);
        $ticketB = $service->createTicket($reseller, $orderB, CourierTicketIssueType::DAMAGED_ITEM, 'Damaged parcel B');

        // Courier A sees Ticket A on dashboard, NOT Ticket B
        $this->actingAs($userA)
            ->get(route('courier-tickets.index'))
            ->assertOk()
            ->assertSee($ticketA->reference)
            ->assertSee('courier-status-open', false)
            ->assertDontSee('bg-primary bg-opacity-10 text-primary', false)
            ->assertDontSee($ticketB->reference);

        // Courier B gets 403 on Ticket A detail, comments, resolution, and attachment
        $this->actingAs($userB)->get(route('courier-tickets.show', $ticketA->uuid))->assertForbidden();
        $this->actingAs($userB)->post(route('courier-tickets.comments.store', $ticketA->uuid), ['body' => 'Sneaky'])->assertForbidden();
        $this->actingAs($userB)->post(route('courier-tickets.propose-resolution', $ticketA->uuid), ['resolution_summary' => 'Sneaky'])->assertForbidden();

        $attachmentA = $ticketA->initialAttachments()->firstOrFail();
        $this->assertNotEmpty($attachmentA->file_uuid);
        $this->assertSame('feeder-files', $attachmentA->storage_disk);
        $this->actingAs($userB)->get(route('courier-tickets.attachments.show', [$ticketA->uuid, $attachmentA->uuid]))->assertForbidden();
        $this->actingAs($userA)
            ->get(route('courier-tickets.attachments.show', [$ticketA->uuid, $attachmentA->uuid]))
            ->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg')
            ->assertSee('fake-ticket-image', false);
    }

    public function test_full_ticket_lifecycle_reopen_history_preservation_and_invalid_transitions(): void
    {
        [$courier, $service] = $this->createCourierAndService('LifecycleCourier');
        $courierUser = $this->createCourierUser($service);
        $reseller = $this->createResellerUser();
        $order = $this->createDispatchedOrder($reseller, $courier, $service, 'TRK-LIFE-100');

        /** @var CourierTicketService $ticketService */
        $ticketService = app(CourierTicketService::class);

        // 1. Creation -> OPEN
        $ticket = $ticketService->createTicket($reseller, $order, CourierTicketIssueType::WRONG_ITEM, 'Wrong color delivered');
        $this->assertSame(CourierTicketStatus::OPEN, $ticket->status);

        // 2. Courier starts investigation -> IN_PROGRESS
        $this->actingAs($courierUser)
            ->post(route('courier-tickets.start-investigation', $ticket->uuid))
            ->assertRedirect(route('courier-tickets.show', $ticket->uuid));
        $this->assertSame(CourierTicketStatus::IN_PROGRESS, $ticket->fresh()->status);

        // 3. Courier posts comment with evidence
        $this->actingAs($courierUser)
            ->post(route('courier-tickets.comments.store', $ticket->uuid), [
                'body' => 'Checking hub scan logs.',
                'attachments' => [UploadedFile::fake()->image('scan.png')],
            ])
            ->assertRedirect(route('courier-tickets.show', $ticket->uuid));

        // 4. Courier proposes resolution #1 -> AWAITING_RESELLER (NOT RESOLVED)
        $this->actingAs($courierUser)
            ->post(route('courier-tickets.propose-resolution', $ticket->uuid), [
                'resolution_summary' => 'Driver confirmed replacement parcel dispatched.',
            ])
            ->assertRedirect(route('courier-tickets.show', $ticket->uuid));
        $ticket->refresh();
        $this->assertSame(CourierTicketStatus::AWAITING_RESELLER, $ticket->status);
        $this->assertNull($ticket->resolved_at);

        // 5. Courier cannot accept resolution on behalf of reseller
        try {
            $ticketService->acceptResolution($courierUser, $ticket);
            $this->fail('Courier must not be able to accept a resolution.');
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
            $this->assertTrue(true);
        }

        // 6. Reseller reopens -> REOPENED, preserving resolution attempt #1
        $ticketService->reopenTicket($reseller, $ticket, 'Customer still received wrong item.');
        $ticket->refresh();
        $this->assertSame(CourierTicketStatus::REOPENED, $ticket->status);
        $this->assertSame(1, $ticket->reopened_count);

        // 7. Courier investigates again & proposes resolution #2
        $ticketService->startInvestigation($courierUser, $ticket);
        $this->assertSame(CourierTicketStatus::IN_PROGRESS, $ticket->fresh()->status);

        $ticketService->proposeResolution($courierUser, $ticket->fresh(), 'Full refund processed and verified.');
        $this->assertSame(CourierTicketStatus::AWAITING_RESELLER, $ticket->fresh()->status);

        // 8. Reseller accepts -> RESOLVED
        $ticketService->acceptResolution($reseller, $ticket->fresh(), 'Confirmed refund received.');
        $ticket->refresh();
        $this->assertSame(CourierTicketStatus::RESOLVED, $ticket->status);
        $this->assertNotNull($ticket->resolved_at);
        $this->assertSame($reseller->id, $ticket->resolved_by);
        $this->assertFalse($ticket->resolved_by_admin);

        // Both resolution attempts preserved
        $this->assertCount(2, $ticket->resolutions()->get());

        // Resolved ticket cannot be modified
        $this->actingAs($courierUser)
            ->post(route('courier-tickets.comments.store', $ticket->uuid), ['body' => 'Late comment'])
            ->assertForbidden();
    }

    public function test_admin_exceptional_closure_is_audited_and_marked_distinct_from_reseller_resolution(): void
    {
        $admin = $this->createSuperAdmin();
        [$courier, $service] = $this->createCourierAndService('AdminCloseCourier');
        $reseller = $this->createResellerUser();
        $order = $this->createDispatchedOrder($reseller, $courier, $service, 'TRK-ADM-999');

        /** @var CourierTicketService $ticketService */
        $ticketService = app(CourierTicketService::class);
        $ticket = $ticketService->createTicket($reseller, $order, CourierTicketIssueType::OTHER, 'Dispute escalated');

        $this->actingAs($admin)
            ->post(route('courier-tickets.admin-close', $ticket->uuid), [
                'reason' => 'Closed by operations after offline settlement.',
            ])
            ->assertRedirect(route('courier-tickets.show', $ticket->uuid));

        $ticket->refresh();
        $this->assertSame(CourierTicketStatus::RESOLVED, $ticket->status);
        $this->assertTrue($ticket->resolved_by_admin);
        $this->assertSame($admin->id, $ticket->resolved_by);
        $this->assertSame('Closed by operations after offline settlement.', $ticket->admin_closure_reason);
    }

    private function createSuperAdmin(): User
    {
        $role = Role::query()
            ->where('slug', 'super-admin')
            ->whereHas('portal', fn ($q) => $q->where('code', PortalCode::ADMIN->value))
            ->firstOrFail();

        $user = User::query()->create([
            'uuid' => UuidService::generate(),
            'company_id' => null,
            'role_id' => $role->id,
            'email' => 'admin-'.Str::lower(Str::random(6)).'@feeder.local',
            'password' => Hash::make('AdminPass123!'),
            'user_type' => UserType::SUPER_ADMIN->value,
            'status' => UserStatus::ACTIVE->value,
            'is_master_reseller' => false,
        ]);

        UserProfile::query()->create([
            'uuid' => UuidService::generate(),
            'user_id' => $user->id,
            'first_name' => 'Super',
            'last_name' => 'Admin',
        ]);

        return $user->fresh(['role.portal', 'profile']);
    }

    /**
     * @return array{0: Courier, 1: CourierService}
     */
    private function createCourierAndService(string $prefix): array
    {
        $code = strtoupper($prefix).'_'.strtoupper(Str::random(4));
        $courier = Courier::query()->create([
            'uuid' => (string) Str::uuid(),
            'code' => $code,
            'name' => $prefix.' Logistics',
            'is_active' => true,
        ]);

        $service = CourierService::query()->create([
            'uuid' => (string) Str::uuid(),
            'courier_id' => $courier->id,
            'code' => $code.'_STD',
            'name' => $prefix.' Standard',
            'is_active' => true,
        ]);

        return [$courier, $service];
    }

    private function createCourierUser(CourierService $service, string $password = 'Secret123!'): User
    {
        $role = Role::query()
            ->where('slug', 'courier')
            ->whereHas('portal', fn ($q) => $q->where('code', PortalCode::ADMIN->value))
            ->firstOrFail();

        $user = User::query()->create([
            'uuid' => UuidService::generate(),
            'company_id' => null,
            'role_id' => $role->id,
            'email' => 'courier-'.Str::lower(Str::random(6)).'@feeder.local',
            'password' => Hash::make($password),
            'user_type' => UserType::EMPLOYEE->value,
            'status' => UserStatus::ACTIVE->value,
            'is_master_reseller' => false,
        ]);

        UserProfile::query()->create([
            'uuid' => UuidService::generate(),
            'user_id' => $user->id,
            'first_name' => 'Courier',
            'last_name' => 'Agent',
        ]);

        CourierUserAssignment::query()->create([
            'user_id' => $user->id,
            'courier_service_id' => $service->id,
        ]);

        return $user->fresh(['role.portal', 'profile', 'courierAssignment']);
    }

    private function createResellerUser(): User
    {
        $portal = Portal::query()->where('code', PortalCode::RESELLER->value)->firstOrFail();
        $role = Role::query()->where('portal_id', $portal->id)->where('slug', 'owner')->firstOrFail();

        $company = Company::query()->create([
            'uuid' => UuidService::generate(),
            'portal_id' => $portal->id,
            'name' => 'Reseller Co '.Str::random(5),
            'phone' => '077'.random_int(1000000, 9999999),
            'status' => 'ACTIVE',
        ]);

        $user = User::query()->create([
            'uuid' => UuidService::generate(),
            'company_id' => $company->id,
            'role_id' => $role->id,
            'email' => 'reseller-'.Str::lower(Str::random(6)).'@feeder.local',
            'password' => Hash::make('ResellerPass123!'),
            'user_type' => UserType::OWNER->value,
            'status' => UserStatus::ACTIVE->value,
            'is_master_reseller' => false,
        ]);

        UserProfile::query()->create([
            'uuid' => UuidService::generate(),
            'user_id' => $user->id,
            'first_name' => 'Reseller',
            'last_name' => 'Owner',
        ]);

        return $user->fresh(['company.portal', 'role.portal', 'profile']);
    }

    private function createDispatchedOrder(User $reseller, Courier $courier, CourierService $service, string $tracking): Order
    {
        $market = Market::query()->firstOrFail();
        $currency = Currency::query()->firstOrFail();
        $customer = Customer::query()->firstOrFail();
        $countryId = \Feeder\Core\Models\Country::query()->value('id') ?? 1;

        $order = Order::query()->create([
            'uuid' => (string) Str::uuid(),
            'order_number' => 'ORD-'.strtoupper(Str::random(8)),
            'source' => \Feeder\Core\Enums\OrderSource::MANUAL,
            'status' => OrderStatus::DISPATCHED,
            'market_id' => $market->id,
            'currency_id' => $currency->id,
            'market_code_snapshot' => $market->code ?? 'LK',
            'currency_code_snapshot' => $currency->code ?? 'LKR',
            'reseller_id' => $reseller->id,
            'reseller_company_id' => $reseller->company_id,
            'supplier_id' => $reseller->id,
            'customer_id' => $customer->id,
            'customer_name_snapshot' => 'Test Customer',
            'primary_phone_snapshot' => '0771234567',
            'primary_phone_country_id' => $countryId,
            'created_by' => $reseller->id,
        ]);

        $cityId = \Feeder\Core\Models\CourierCity::query()->value('id') ?? 1;

        Shipment::query()->create([
            'uuid' => (string) Str::uuid(),
            'order_id' => $order->id,
            'supplier_id' => $reseller->id,
            'courier_id' => $courier->id,
            'courier_service_id' => $service->id,
            'courier_city_id' => $cityId,
            'currency_id' => $currency->id,
            'tracking_number' => $tracking,
            'status' => ShipmentStatus::IN_TRANSIT,
            'booked_at' => now(),
            'booked_by' => $reseller->id,
        ]);

        return $order->fresh('shipment');
    }
}

<?php

namespace Tests\Feature\Notification;

use App\Models\User;
use App\Services\Notification\AdminNotificationListService;
use Feeder\Core\Authorization\Menu\AdminMenu;
use Feeder\Core\Authorization\Menu\Menu;
use Feeder\Core\Authorization\Services\MenuService;
use Feeder\Core\Authorization\Services\PermissionService;
use Feeder\Core\Enums\CompanyStatus;
use Feeder\Core\Enums\FileCategory;
use Feeder\Core\Enums\NotificationAudienceType;
use Feeder\Core\Enums\NotificationType;
use Feeder\Core\Enums\PortalCode;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Enums\UserType;
use Feeder\Core\Models\Company;
use Feeder\Core\Models\File;
use Feeder\Core\Models\Notification;
use Feeder\Core\Models\NotificationRecipient;
use Feeder\Core\Models\Portal;
use Feeder\Core\Services\FileService;
use Feeder\Core\Services\Notification\NotificationPublicationService;
use Feeder\Core\Services\Notification\PublishNotificationData;
use Feeder\Core\Services\UuidService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Mockery;
use PDO;
use RuntimeException;
use Tests\TestCase;

/**
 * Admin notification management on an isolated MySQL database.
 *
 * Never opens the shared dropshipping database and never runs migrations.
 */
class AdminNotificationManagementTest extends TestCase
{
    private const ISOLATED_MYSQL_DATABASE = 'dropshipping_admin_notification_test';

    /** @var list<string> */
    private array $allowedPermissions = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->useIsolatedMysqlDatabase();
        config(['cache.default' => 'array']);
        $this->createSchema();
        $this->allowPermissions([]);
        Carbon::setTestNow('2026-11-10 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_isolated_database_is_not_dropshipping(): void
    {
        $active = (string) DB::select('select database() as name')[0]->name;

        $this->assertSame(self::ISOLATED_MYSQL_DATABASE, $active);
        $this->assertNotSame('dropshipping', $active);
    }

    public function test_routes_and_menu_expose_view_create_edit_only(): void
    {
        $this->assertTrue(Route::has('notifications.index'));
        $this->assertTrue(Route::has('notifications.create'));
        $this->assertTrue(Route::has('notifications.store'));
        $this->assertTrue(Route::has('notifications.show'));
        $this->assertTrue(Route::has('notifications.edit'));
        $this->assertTrue(Route::has('notifications.update'));
        $this->assertFalse(Route::has('notifications.destroy'));

        $item = null;
        foreach (AdminMenu::build()->getSections() as $section) {
            foreach ($section->getItems() as $candidate) {
                if ($candidate->getTitle() === 'Notifications') {
                    $item = $candidate;
                }
            }
        }

        $this->assertNotNull($item);
        $this->assertSame('notifications.index', $item->getRoute());
        $this->assertSame('notifications.view', $item->getPermission());

        $admin = $this->makeAdmin();
        $this->allowPermissions(['dashboard.view']);
        $this->assertNotContains('Notifications', $this->menuTitles(app(MenuService::class)->getForUser($admin)));

        $this->allowPermissions(['notifications.view']);
        $this->assertContains('Notifications', $this->menuTitles(app(MenuService::class)->getForUser($admin)));
    }

    public function test_authorization_blocks_guests_and_missing_permissions(): void
    {
        $admin = $this->makeAdmin();
        $supplier = $this->makeSupplierUser();
        $notification = $this->publishViaService($admin, $supplier, [
            'title' => 'Visible notice',
            'body' => 'Body',
        ]);

        $this->get(route('notifications.index'))->assertRedirect(route('login'));
        $this->post(route('notifications.store'), $this->payload())->assertRedirect(route('login'));

        $this->allowPermissions([]);
        $this->actingAs($admin)->get(route('notifications.index'))->assertForbidden();
        $this->actingAs($admin)->get(route('notifications.create'))->assertForbidden();
        $this->actingAs($admin)->get(route('notifications.show', $notification))->assertForbidden();
        $this->actingAs($admin)->get(route('notifications.edit', $notification))->assertForbidden();
        $this->actingAs($admin)
            ->post(route('notifications.store'), $this->payload(['title' => 'Denied']))
            ->assertForbidden();
        $this->actingAs($admin)
            ->put(route('notifications.update', $notification), [
                'title' => 'Denied update',
                'body' => 'Denied',
                'publish_at' => '2026-11-10T10:00',
            ])
            ->assertForbidden();

        $this->allowPermissions(['notifications.view']);
        $this->actingAs($admin)
            ->get(route('notifications.index'))
            ->assertOk()
            ->assertSee('Notifications')
            ->assertDontSee('Create notification');
        $this->actingAs($admin)
            ->post(route('notifications.store'), $this->payload(['title' => 'Should not save']))
            ->assertForbidden();
        $this->actingAs($admin)
            ->get(route('notifications.show', $notification))
            ->assertOk()
            ->assertDontSee(route('notifications.edit', $notification), false);
        $this->assertSame(1, Notification::query()->count());
    }

    public function test_validation_rejects_invalid_audience_and_dates(): void
    {
        $admin = $this->makeAdmin();
        $this->makeSupplierUser();
        $this->allowPermissions(['notifications.view', 'notifications.create']);

        $cases = [
            ['title' => '   ', 'error' => 'title'],
            ['body' => '   ', 'error' => 'body'],
            ['audience_type' => 'EVERYONE', 'error' => 'audience_type'],
            [
                'publish_at' => '2026-11-10T12:00',
                'expires_at' => '2026-11-10T11:00',
                'error' => 'expires_at',
            ],
            [
                'expires_at' => '2026-11-10T12:00',
                'error' => 'publish_at',
            ],
        ];

        foreach ($cases as $case) {
            $error = $case['error'];
            unset($case['error']);

            $this->actingAs($admin)
                ->from(route('notifications.create'))
                ->post(route('notifications.store'), $this->payload($case))
                ->assertRedirect(route('notifications.create'))
                ->assertSessionHasErrors($error);
        }

        $this->assertSame(0, Notification::query()->count());
    }

    public function test_create_list_show_edit_respect_publication_and_expiry(): void
    {
        $admin = $this->makeAdmin();
        $supplier = $this->makeSupplierUser();
        $this->allowPermissions(['notifications.view', 'notifications.create']);

        $this->actingAs($admin)
            ->post(route('notifications.store'), $this->payload([
                'title' => 'Scheduled notice',
                'body' => 'Goes live later',
                'audience_type' => NotificationAudienceType::ALL_ELIGIBLE_SUPPLIERS->value,
                'publish_at' => '2026-11-10T12:00',
                'expires_at' => '2026-11-10T18:00',
            ]))
            ->assertRedirect();

        $notification = Notification::query()->firstOrFail();
        $this->assertSame(NotificationType::ANNOUNCEMENT, $notification->type);
        $this->assertSame(NotificationAudienceType::ALL_ELIGIBLE_SUPPLIERS, $notification->audience_type);
        $this->assertSame('2026-11-10 12:00:00', $notification->publish_at?->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-10 18:00:00', $notification->expires_at?->format('Y-m-d H:i:s'));
        $this->assertSame(1, NotificationRecipient::query()->where('notification_id', $notification->id)->count());

        $this->actingAs($admin)
            ->get(route('notifications.index', ['schedule' => 'scheduled']))
            ->assertOk()
            ->assertSee('Scheduled notice');

        $this->actingAs($admin)
            ->get(route('notifications.show', $notification))
            ->assertOk()
            ->assertSee('Scheduled notice')
            ->assertSee('Scheduled')
            ->assertSee($supplier->email);

        $this->actingAs($admin)
            ->put(route('notifications.update', $notification), [
                'title' => 'Updated notice',
                'body' => 'Still scheduled',
                'publish_at' => '2026-11-10T13:00',
                'expires_at' => '2026-11-10T19:00',
            ])
            ->assertRedirect(route('notifications.show', $notification));

        $notification->refresh();
        $this->assertSame('Updated notice', $notification->title);
        $this->assertSame('2026-11-10 13:00:00', $notification->publish_at?->format('Y-m-d H:i:s'));
        $this->assertSame(NotificationAudienceType::ALL_ELIGIBLE_SUPPLIERS, $notification->audience_type);

        Carbon::setTestNow('2026-11-10 14:00:00');
        $this->actingAs($admin)
            ->get(route('notifications.index', ['schedule' => 'active']))
            ->assertOk()
            ->assertSee('Updated notice');

        Carbon::setTestNow('2026-11-10 19:00:00');
        $this->actingAs($admin)
            ->get(route('notifications.index', ['schedule' => 'expired']))
            ->assertOk()
            ->assertSee('Updated notice');

        $this->assertSame(15, AdminNotificationListService::PER_PAGE);
    }

    public function test_banner_upload_uses_notification_banner_category(): void
    {
        $admin = $this->makeAdmin();
        $supplier = $this->makeSupplierUser();
        $this->allowPermissions(['notifications.view', 'notifications.create']);

        $files = Mockery::mock(FileService::class);
        $files->shouldReceive('upload')->once()->andReturnUsing(function () {
            File::query()->create([
                'uuid' => 'BANNER0001',
                'application' => 'ADMIN',
                'entity_type' => 'NOTIFICATION',
                'entity_uuid' => UuidService::generate(),
                'category' => FileCategory::NOTIFICATION_BANNER->value,
                'disk' => 'feeder',
                'path' => 'notification-banners/banner.jpg',
                'original_name' => 'banner.jpg',
                'extension' => 'jpg',
                'mime_type' => 'image/jpeg',
                'size' => 20,
                'visibility' => 'PRIVATE',
                'status' => 'ACTIVE',
            ]);

            return [
                'file' => [
                    'uuid' => 'BANNER0001',
                    'original_name' => 'banner.jpg',
                ],
            ];
        });
        $this->app->instance(FileService::class, $files);

        $this->actingAs($admin)
            ->post(route('notifications.store'), $this->payload([
                'title' => 'Bannered notice',
                'body' => 'Has image',
                'audience_type' => NotificationAudienceType::ALL_ELIGIBLE_SUPPLIERS->value,
                'banner' => UploadedFile::fake()->image('banner.jpg', 100, 40),
            ]))
            ->assertRedirect();

        $notification = Notification::query()->firstOrFail();
        $this->assertSame('BANNER0001', $notification->banner_file_uuid);

        $file = File::query()->where('uuid', 'BANNER0001')->firstOrFail();
        $this->assertSame(FileCategory::NOTIFICATION_BANNER->value, $file->category);
        $this->assertFalse($file->delete());
    }

    public function test_all_users_audience_deduplicates_active_portal_users(): void
    {
        $admin = $this->makeAdmin();
        $supplier = $this->makeSupplierUser();
        $reseller = $this->makeResellerUser();
        $this->allowPermissions(['notifications.view', 'notifications.create']);

        $this->actingAs($admin)
            ->post(route('notifications.store'), $this->payload([
                'title' => 'All users notice',
                'body' => 'Everyone active',
                'audience_type' => NotificationAudienceType::ALL_USERS->value,
            ]))
            ->assertRedirect();

        $notification = Notification::query()->where('title', 'All users notice')->firstOrFail();
        $recipientIds = NotificationRecipient::query()
            ->where('notification_id', $notification->id)
            ->pluck('recipient_user_id')
            ->map(static fn ($id): int => (int) $id)
            ->sort()
            ->values()
            ->all();

        $expected = collect([(int) $admin->id, (int) $supplier->id, (int) $reseller->id])
            ->unique()
            ->sort()
            ->values()
            ->all();

        $this->assertSame($expected, $recipientIds);
        $this->assertSame($recipientIds, array_values(array_unique($recipientIds)));
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'title' => 'Platform notice',
            'body' => 'Message body',
            'audience_type' => NotificationAudienceType::ALL_ELIGIBLE_SUPPLIERS->value,
            'publish_at' => null,
            'expires_at' => null,
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function publishViaService(User $admin, User $supplier, array $overrides = []): Notification
    {
        return app(NotificationPublicationService::class)->publishAnnouncement(
            $admin,
            new PublishNotificationData(
                type: NotificationType::ANNOUNCEMENT,
                title: (string) ($overrides['title'] ?? 'Platform notice'),
                body: (string) ($overrides['body'] ?? 'Message body'),
                audienceType: NotificationAudienceType::SELECTED_SUPPLIER_USERS,
                recipientUserIds: [(int) $supplier->id],
                publishAt: $overrides['publish_at'] ?? null,
                expiresAt: $overrides['expires_at'] ?? null,
            ),
        );
    }

    private function useIsolatedMysqlDatabase(): void
    {
        $pdo = new PDO(
            sprintf(
                'mysql:host=%s;port=%s',
                env('DB_HOST', '127.0.0.1'),
                env('DB_PORT', '3306')
            ),
            env('DB_USERNAME', 'root'),
            env('DB_PASSWORD', 'admin'),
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

        Schema::create('portals', function (Blueprint $table): void {
            $table->id();
            $table->string('uuid', 10)->unique();
            $table->string('code', 20)->unique();
            $table->string('name', 100);
            $table->string('subdomain', 100)->nullable();
            $table->string('description', 255)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('companies', function (Blueprint $table): void {
            $table->id();
            $table->string('uuid', 10)->unique();
            $table->unsignedBigInteger('portal_id');
            $table->unsignedBigInteger('owner_user_id')->nullable();
            $table->string('name', 150);
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->string('status', 30)->default('PENDING');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('uuid', 10)->nullable();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->string('password')->nullable();
            $table->string('user_type')->nullable();
            $table->string('status')->nullable();
            $table->timestamp('phone_verified_at')->nullable();
            $table->rememberToken();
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

        Schema::create('notifications', function (Blueprint $table): void {
            $table->id();
            $table->string('uuid', 10)->unique();
            $table->string('type', 40);
            $table->string('title', 200);
            $table->text('body');
            $table->string('banner_file_uuid', 10)->nullable();
            $table->string('audience_type', 40);
            $table->timestamp('publish_at');
            $table->timestamp('expires_at')->nullable();
            $table->unsignedBigInteger('created_by');
            $table->unsignedBigInteger('product_id')->nullable();
            $table->unsignedBigInteger('publisher_company_id')->nullable();
            $table->unsignedBigInteger('meeting_id')->nullable();
            $table->string('source_event_type', 80)->nullable();
            $table->string('source_event_key', 80)->nullable()->unique();
            $table->timestamps();

            $table->foreign('created_by')->references('id')->on('users')->restrictOnDelete()->cascadeOnUpdate();
            $table->foreign('banner_file_uuid')->references('uuid')->on('files')->restrictOnDelete()->cascadeOnUpdate();
            $table->foreign('publisher_company_id')->references('id')->on('companies')->restrictOnDelete()->cascadeOnUpdate();
        });

        Schema::create('notification_recipients', function (Blueprint $table): void {
            $table->id();
            $table->string('uuid', 10)->unique();
            $table->unsignedBigInteger('notification_id');
            $table->unsignedBigInteger('recipient_user_id');
            $table->unsignedBigInteger('recipient_company_id');
            $table->timestamp('read_at')->nullable();
            $table->timestamp('opened_at')->nullable();
            $table->timestamps();

            $table->unique(['notification_id', 'recipient_user_id']);
            $table->foreign('notification_id')->references('id')->on('notifications')->cascadeOnDelete()->cascadeOnUpdate();
            $table->foreign('recipient_user_id')->references('id')->on('users')->restrictOnDelete()->cascadeOnUpdate();
            $table->foreign('recipient_company_id')->references('id')->on('companies')->restrictOnDelete()->cascadeOnUpdate();
        });

        Schema::create('notification_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->string('uuid', 10)->unique();
            $table->unsignedBigInteger('notification_recipient_id');
            $table->string('channel', 20);
            $table->string('status', 20);
            $table->timestamp('delivered_at')->nullable();
            $table->string('failure_reason', 500)->nullable();
            $table->timestamps();

            $table->unique(['notification_recipient_id', 'channel']);
            $table->foreign('notification_recipient_id')->references('id')->on('notification_recipients')->cascadeOnDelete()->cascadeOnUpdate();
        });

        foreach ([PortalCode::ADMIN, PortalCode::SUPPLIER, PortalCode::RESELLER] as $code) {
            Portal::query()->create([
                'uuid' => UuidService::generate(),
                'code' => $code->value,
                'name' => $code->value.' Portal',
                'subdomain' => Str::lower($code->value),
                'description' => $code->value,
                'is_active' => true,
            ]);
        }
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
        $company = $this->makeCompany(PortalCode::ADMIN);

        $user = User::query()->create([
            'uuid' => UuidService::generate(),
            'company_id' => $company->id,
            'email' => 'admin-'.UuidService::generate().'@feeder.local',
            'phone' => '070'.random_int(1000000, 9999999),
            'password' => Hash::make('password'),
            'user_type' => UserType::SUPER_ADMIN->value,
            'status' => UserStatus::ACTIVE->value,
            'phone_verified_at' => now(),
        ]);

        $company->forceFill(['owner_user_id' => $user->id])->save();

        return $user;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makeCompany(PortalCode $portalCode, array $attributes = []): Company
    {
        $portal = Portal::query()->where('code', $portalCode->value)->firstOrFail();

        return Company::query()->create(array_merge([
            'uuid' => UuidService::generate(),
            'portal_id' => $portal->id,
            'name' => $portalCode->value.' Company '.Str::upper(Str::random(4)),
            'email' => Str::lower($portalCode->value).'-'.Str::lower(Str::random(6)).'@feeder.local',
            'phone' => '077'.random_int(1000000, 9999999),
            'status' => CompanyStatus::ACTIVE->value,
        ], $attributes));
    }

    private function makeSupplierUser(?Company $company = null): User
    {
        $company ??= $this->makeCompany(PortalCode::SUPPLIER);

        $user = User::query()->create([
            'uuid' => UuidService::generate(),
            'company_id' => $company->id,
            'email' => 'supplier-'.Str::lower(Str::random(6)).'@feeder.local',
            'phone' => '077'.random_int(1000000, 9999999),
            'password' => Hash::make('password'),
            'user_type' => UserType::OWNER->value,
            'status' => UserStatus::ACTIVE->value,
            'phone_verified_at' => now(),
        ]);

        $company->forceFill(['owner_user_id' => $user->id])->save();

        return $user;
    }

    private function makeResellerUser(?Company $company = null): User
    {
        $company ??= $this->makeCompany(PortalCode::RESELLER);

        $user = User::query()->create([
            'uuid' => UuidService::generate(),
            'company_id' => $company->id,
            'email' => 'reseller-'.Str::lower(Str::random(6)).'@feeder.local',
            'phone' => '076'.random_int(1000000, 9999999),
            'password' => Hash::make('password'),
            'user_type' => UserType::OWNER->value,
            'status' => UserStatus::ACTIVE->value,
            'phone_verified_at' => now(),
        ]);

        $company->forceFill(['owner_user_id' => $user->id])->save();

        return $user;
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

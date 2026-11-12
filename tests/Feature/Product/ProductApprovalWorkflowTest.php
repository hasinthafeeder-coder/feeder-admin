<?php

namespace Tests\Feature\Product;

use App\Models\User;
use Feeder\Core\Authorization\Services\PermissionService;
use Feeder\Core\Enums\CompanyStatus;
use Feeder\Core\Enums\PortalCode;
use Feeder\Core\Enums\ProductApprovalStatus;
use Feeder\Core\Enums\ProductStatus;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Enums\UserType;
use Feeder\Core\Models\Company;
use Feeder\Core\Models\Portal;
use Feeder\Core\Models\Product;
use Feeder\Core\Models\ProductApprovalLog;
use Feeder\Core\Models\ProductCategory;
use Feeder\Core\Models\ProductVariant;
use Feeder\Core\Services\ProductApprovalService;
use Feeder\Core\Services\ProductEligibilityService;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Mockery;
use Tests\Support\SetsUpMarketData;
use Tests\Support\UsesMysqlTestDatabase;
use Tests\TestCase;

class ProductApprovalWorkflowTest extends TestCase
{
    use SetsUpMarketData;
    use UsesMysqlTestDatabase;

    /** @var list<string> */
    private array $allowedPermissions = [];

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

    public function test_pending_products_appear_in_review_queue_and_are_not_sellable(): void
    {
        $this->allowPermissions(['products.review', 'products.approve', 'products.reject']);

        $product = $this->makePendingProduct('Pending Widget');

        $this->actingAs($this->makeAdmin())
            ->get(route('products.approvals.index'))
            ->assertOk()
            ->assertSee('Pending Widget');

        $this->assertFalse(app(ProductEligibilityService::class)->isProductSellable($product));
    }

    public function test_admin_can_approve_pending_product(): void
    {
        $this->allowPermissions(['products.review', 'products.approve', 'products.reject']);

        $admin = $this->makeAdmin();
        $product = $this->makePendingProduct('Approve Me');

        $this->actingAs($admin)
            ->post(route('products.approvals.approve', $product))
            ->assertRedirect(route('products.approvals.show', $product));

        $product->refresh();
        $this->assertSame(ProductApprovalStatus::APPROVED, $product->approval_status);
        $this->assertSame(ProductStatus::ACTIVE, $product->status);
        $this->assertSame($admin->id, (int) $product->approved_by);
        $this->assertTrue(app(ProductEligibilityService::class)->isProductSellable($product));
        $this->assertDatabaseHas('product_approval_logs', [
            'product_id' => $product->id,
            'action' => ProductApprovalLog::ACTION_APPROVED,
            'acted_by' => $admin->id,
        ]);
    }

    public function test_admin_rejection_requires_reason_and_blocks_sellability(): void
    {
        $this->allowPermissions(['products.review', 'products.approve', 'products.reject']);

        $admin = $this->makeAdmin();
        $product = $this->makePendingProduct('Reject Me');

        $this->actingAs($admin)
            ->post(route('products.approvals.reject', $product), [])
            ->assertSessionHasErrors('rejection_reason');

        $this->actingAs($admin)
            ->post(route('products.approvals.reject', $product), [
                'rejection_reason' => 'Nope',
            ])
            ->assertSessionHasErrors('rejection_reason');

        $this->actingAs($admin)
            ->post(route('products.approvals.reject', $product), [
                'rejection_reason' => 'Missing product images.',
            ])
            ->assertRedirect(route('products.approvals.show', $product));

        $product->refresh();
        $this->assertSame(ProductApprovalStatus::REJECTED, $product->approval_status);
        $this->assertSame(ProductStatus::DRAFT, $product->status);
        $this->assertSame('Missing product images.', $product->rejection_reason);
        $this->assertFalse(app(ProductEligibilityService::class)->isProductSellable($product));
    }

    public function test_admin_can_approve_and_reject_pending_product_edits(): void
    {
        $this->allowPermissions(['products.review', 'products.approve', 'products.reject']);

        $admin = $this->makeAdmin();
        $product = $this->makeProduct([
            'name' => 'Live Approved',
            'status' => ProductStatus::ACTIVE,
            'approval_status' => ProductApprovalStatus::APPROVED,
            'approved_at' => now(),
            'published_at' => now(),
            'pending_changes' => [
                'attributes' => [
                    'name' => 'Edited Approved Name',
                    'category_id' => null,
                    'system_visible' => true,
                    'web_visible' => true,
                    'price_locked' => false,
                    'youtube_url' => null,
                    'warranty_available' => false,
                    'warranty_period' => null,
                    'updated_by' => 1,
                ],
                'descriptions' => [
                    ['language_code' => 'en', 'description' => 'Edited description'],
                ],
                'variants' => [],
                'images' => [],
                'guideline' => null,
            ],
        ]);

        // Keep category in pending payload.
        $pending = $product->pending_changes;
        $pending['attributes']['category_id'] = $product->category_id;
        $variant = $product->variants()->first();
        $pending['variants'] = [[
            'id' => $variant->id,
            'name' => $variant->name,
            'barcode' => $variant->barcode,
            'cost' => $variant->cost,
            'selling_price' => $variant->selling_price,
            'weight' => $variant->weight,
            'suggested_price_min' => $variant->suggested_price_min,
            'suggested_price_max' => $variant->suggested_price_max,
            'reorder_level' => 0,
            'sort_order' => 0,
            'is_active' => true,
        ]];
        $product->forceFill([
            'approval_status' => ProductApprovalStatus::PENDING_REVIEW,
            'submitted_for_review_at' => now(),
            'pending_changes' => $pending,
        ])->save();

        $this->assertTrue(app(ProductEligibilityService::class)->isProductSellable($product->fresh()));

        $this->actingAs($admin)
            ->get(route('products.approvals.show', $product))
            ->assertOk()
            ->assertSee('Proposed Changes', false)
            ->assertSee('Edited Approved Name', false);

        $this->actingAs($admin)
            ->post(route('products.approvals.reject', $product), [
                'rejection_reason' => 'Title needs clarification for resellers.',
            ])
            ->assertRedirect(route('products.approvals.show', $product));

        $product->refresh();
        $this->assertSame('Live Approved', $product->name);
        $this->assertSame(ProductApprovalStatus::APPROVED, $product->approval_status);
        $this->assertSame(ProductStatus::ACTIVE, $product->status);
        $this->assertFalse($product->hasPendingEditChanges());
        $this->assertSame('Title needs clarification for resellers.', $product->rejection_reason);
        $this->assertTrue(app(ProductEligibilityService::class)->isProductSellable($product));

        // Resubmit pending edits and approve them.
        $product->forceFill([
            'approval_status' => ProductApprovalStatus::PENDING_REVIEW,
            'submitted_for_review_at' => now(),
            'rejection_reason' => null,
            'rejected_at' => null,
            'rejected_by' => null,
            'pending_changes' => $pending,
        ])->save();

        $this->actingAs($admin)
            ->post(route('products.approvals.approve', $product))
            ->assertRedirect(route('products.approvals.show', $product));

        $product->refresh();
        $this->assertSame('Edited Approved Name', $product->name);
        $this->assertSame(ProductApprovalStatus::APPROVED, $product->approval_status);
        $this->assertFalse($product->hasPendingEditChanges());
        $this->assertTrue(app(ProductEligibilityService::class)->isProductSellable($product));
    }

    public function test_unauthorized_admin_cannot_approve_or_reject(): void
    {
        $this->allowPermissions(['products.review']);

        $product = $this->makePendingProduct('Locked Product');

        $this->actingAs($this->makeAdmin())
            ->post(route('products.approvals.approve', $product))
            ->assertForbidden();

        $this->actingAs($this->makeAdmin())
            ->post(route('products.approvals.reject', $product), [
                'rejection_reason' => 'Not authorized to reject this product.',
            ])
            ->assertForbidden();
    }

    public function test_duplicate_approve_is_rejected(): void
    {
        $this->allowPermissions(['products.review', 'products.approve', 'products.reject']);

        $admin = $this->makeAdmin();
        $product = $this->makePendingProduct('Once Only');

        app(ProductApprovalService::class)->approve($product, $admin);

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(ProductApprovalService::class)->approve($product->fresh(), $admin);
    }

    public function test_existing_active_products_remain_sellable_without_rewrite(): void
    {
        $product = $this->makeProduct([
            'name' => 'Legacy Active',
            'status' => ProductStatus::ACTIVE,
            'approval_status' => ProductApprovalStatus::APPROVED,
        ]);

        $this->assertTrue(app(ProductEligibilityService::class)->isProductSellable($product));
    }

    public function test_historical_active_null_approval_remains_sellable_and_untouched_on_ordinary_save(): void
    {
        $this->allowPermissions(['products.view', 'products.update']);

        $admin = $this->makeAdmin();
        $product = $this->makeProduct([
            'name' => 'Legacy Null Approval',
            'status' => ProductStatus::ACTIVE,
            'approval_status' => null,
            'published_at' => now(),
        ])->load('variants');
        $variant = $product->variants->first();

        $this->assertTrue(app(ProductEligibilityService::class)->isProductSellable($product));

        $this->actingAs($admin)
            ->put(route('products.update', $product), [
                'name' => 'Legacy Null Approval Updated',
                'category_id' => $product->category_id,
                'save_action' => 'save',
                'system_visible' => 1,
                'web_visible' => 1,
                'descriptions' => [
                    'en' => 'Updated English description',
                    'si' => 'Updated Sinhala description',
                    'ta' => 'Updated Tamil description',
                ],
                'variants' => [[
                    'id' => $variant->id,
                    'name' => $variant->name,
                    'barcode' => $variant->barcode,
                    'cost' => $variant->cost,
                    'selling_price' => $variant->selling_price,
                    'weight' => $variant->weight,
                    'suggested_price' => $variant->suggested_price,
                    'company_commission' => $variant->company_commission,
                ]],
            ])
            ->assertRedirect(route('products.index'));

        $product->refresh();
        $this->assertNull($product->approval_status);
        $this->assertSame(ProductStatus::ACTIVE, $product->status);
        $this->assertSame('Legacy Null Approval Updated', $product->name);
        $this->assertTrue(app(ProductEligibilityService::class)->isProductSellable($product));
    }

    public function test_admin_activate_requires_approve_permission_and_writes_log(): void
    {
        $this->allowPermissions(['products.view', 'products.update']);

        $admin = $this->makeAdmin();
        $product = $this->makePendingProduct('Needs Approve Perm');

        $this->actingAs($admin)
            ->post(route('products.activate', $product))
            ->assertForbidden();

        $this->allowPermissions(['products.view', 'products.update', 'products.approve']);

        $this->actingAs($admin)
            ->post(route('products.activate', $product))
            ->assertRedirect(route('products.show', $product));

        $product->refresh();
        $this->assertSame(ProductApprovalStatus::APPROVED, $product->approval_status);
        $this->assertSame(ProductStatus::ACTIVE, $product->status);
        $this->assertDatabaseHas('product_approval_logs', [
            'product_id' => $product->id,
            'action' => ProductApprovalLog::ACTION_APPROVED,
            'acted_by' => $admin->id,
        ]);
    }

    public function test_pending_product_is_not_sellable_until_approved(): void
    {
        $pending = $this->makePendingProduct('Not Sellable Yet');
        $rejected = $this->makeProduct([
            'name' => 'Rejected Not Sellable',
            'status' => ProductStatus::DRAFT,
            'approval_status' => ProductApprovalStatus::REJECTED,
            'rejection_reason' => 'Incomplete',
        ]);

        $eligibility = app(ProductEligibilityService::class);
        $this->assertFalse($eligibility->isProductSellable($pending));
        $this->assertFalse($eligibility->isProductSellable($rejected));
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
            'uuid' => (string) Str::uuid(),
            'email' => 'admin-approval-'.Str::uuid().'@feeder.local',
            'phone' => '070'.random_int(1000000, 9999999),
            'password' => Hash::make('password'),
            'user_type' => UserType::SUPER_ADMIN->value,
            'status' => UserStatus::ACTIVE->value,
            'phone_verified_at' => now(),
        ]);
    }

    private function makePendingProduct(string $name): Product
    {
        return $this->makeProduct([
            'name' => $name,
            'status' => ProductStatus::DRAFT,
            'approval_status' => ProductApprovalStatus::PENDING_REVIEW,
            'submitted_for_review_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeProduct(array $overrides = []): Product
    {
        $portal = Portal::query()->firstOrCreate(
            ['code' => PortalCode::SUPPLIER->value],
            [
                'uuid' => (string) Str::uuid(),
                'name' => 'Supplier Portal',
                'subdomain' => 'supplier-'.Str::lower(Str::random(4)),
                'description' => 'Supplier Portal',
                'is_active' => true,
            ]
        );

        $company = Company::query()->create([
            'uuid' => (string) Str::uuid(),
            'portal_id' => $portal->id,
            'name' => 'Approval Co '.Str::random(4),
            'email' => 'approval-'.Str::uuid().'@feeder.local',
            'phone' => '077'.random_int(1000000, 9999999),
            'registration_number' => 'REG-'.Str::random(6),
            'status' => CompanyStatus::ACTIVE->value,
        ]);

        $supplier = User::query()->create([
            'uuid' => (string) Str::uuid(),
            'company_id' => $company->id,
            'email' => 'supplier-approval-'.Str::uuid().'@feeder.local',
            'phone' => '077'.random_int(1000000, 9999999),
            'password' => Hash::make('password'),
            'user_type' => UserType::OWNER->value,
            'status' => UserStatus::ACTIVE->value,
            'phone_verified_at' => now(),
        ]);

        $company->forceFill(['owner_user_id' => $supplier->id])->save();
        $this->configureSupplierCompany($company, 'lk');

        $category = ProductCategory::query()->create([
            'id' => (string) Str::uuid(),
            'name' => 'Approval Cat',
            'slug' => 'approval-cat-'.Str::lower(Str::random(6)),
            'sort_order' => 1,
            'is_active' => true,
        ]);

        $product = Product::query()->create(array_merge([
            'uuid' => (string) Str::uuid(),
            'supplier_id' => $supplier->id,
            'category_id' => $category->id,
            'market_id' => $this->marketByCode('lk')->id,
            'name' => 'Approval Product',
            'slug' => 'approval-product-'.Str::lower(Str::random(6)),
            'status' => ProductStatus::DRAFT,
            'system_visible' => true,
            'web_visible' => true,
            'price_locked' => false,
            'created_by' => $supplier->id,
            'updated_by' => $supplier->id,
        ], $overrides));

        ProductVariant::query()->create([
            'uuid' => (string) Str::uuid(),
            'product_id' => $product->id,
            'name' => 'Default',
            'barcode' => '',
            'cost' => 10,
            'selling_price' => 20,
            'weight' => 0.5,
            'company_commission' => 1,
            'sort_order' => 0,
            'is_active' => true,
            'created_by' => $supplier->id,
            'updated_by' => $supplier->id,
        ]);

        return $product->fresh();
    }
}

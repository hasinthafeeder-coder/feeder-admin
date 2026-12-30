<?php

namespace Tests\Feature\Dashboard;

use App\Models\User;
use App\Services\Dashboard\AdminDashboardBestSellerService;
use App\Services\Dashboard\AdminDashboardPendingSellersService;
use App\Services\Dashboard\AdminDashboardPeriod;
use App\Services\Dashboard\AdminDashboardSellerRankingService;
use App\Services\Dashboard\AdminDashboardSupplierDetailsService;
use App\Services\Dashboard\AdminDashboardTopProductsService;
use Feeder\Core\Enums\OrderStatus;
use Feeder\Core\Enums\PortalCode;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Enums\UserType;
use Feeder\Core\Models\Company;
use Feeder\Core\Models\Portal;
use Feeder\Core\Services\UuidService;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsAdminDashboardFixtures;
use Tests\TestCase;

/**
 * Admin dashboard Pending Sellers, Top Selling Products, seller rankings and
 * Supplier Details against an isolated database.
 *
 * Test time is Wednesday 2026-06-17 15:30 UTC, so this week starts on 15 June.
 */
class AdminDashboardTablesTest extends TestCase
{
    use BuildsAdminDashboardFixtures;

    // Best Seller

    public function test_best_seller_card_keeps_its_height_class_when_empty_and_populated(): void
    {
        $admin = $this->makeAdmin(['dashboard.view']);
        $class = 'best-seller-card dashboard-seller-card';

        $this->actingAs($admin)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('No completed sales in the last 30 days.')
            ->assertSee($class, false);

        $this->sale($this->account('Nimal'), '10.00');

        $this->actingAs($admin)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Top Performer')
            ->assertSee($class, false);
        $this->assertStringContainsString(
            ".dashboard-seller-card {\n    min-height:",
            str_replace("\r\n", "\n", file_get_contents(public_path('assets/css/style.css'))),
        );
    }

    public function test_unapproved_resellers_are_never_ranked(): void
    {
        foreach ([UserStatus::PENDING, UserStatus::REJECTED] as $status) {
            $this->sale($this->account($status->value, status: $status), '900.00');
        }
        $this->sale($this->account('Suspended', status: UserStatus::SUSPENDED), '50.00');

        $this->assertSame('Suspended', $this->app->make(AdminDashboardBestSellerService::class)->bestSeller()['name']);
        $this->assertSame(['Suspended'], $this->sellerNames('top'));
    }

    // Pending Sellers

    public function test_pending_sellers_contains_only_resellers_awaiting_approval(): void
    {
        foreach ([UserStatus::ACTIVE, UserStatus::REJECTED, UserStatus::SUSPENDED] as $status) {
            $this->account($status->value, status: $status);
        }
        $this->account('Supplier', PortalCode::SUPPLIER, UserStatus::PENDING);
        $this->account('Employee', status: UserStatus::PENDING, type: UserType::EMPLOYEE);
        $this->account('Removed', status: UserStatus::PENDING)->delete();
        $this->account('Waiting', status: UserStatus::PENDING);

        $summary = $this->app->make(AdminDashboardPendingSellersService::class)->summary();

        $this->assertSame(1, $summary['total']);
        $this->assertSame(['Waiting'], array_column($summary['sellers'], 'name'));
        $this->assertSame('Waiting Co', $summary['sellers'][0]['company_name']);
    }

    public function test_pending_sellers_card_previews_the_newest_five_and_counts_the_rest(): void
    {
        foreach (range(1, 7) as $number) {
            $seller = $this->account('Seller '.$number, status: UserStatus::PENDING);
            // Sellers 1 to 4 joined before this week.
            $seller->forceFill(['created_at' => '2026-06-'.($number <= 4 ? 10 : 15).' 0'.$number.':00:00'])->save();
        }

        $summary = $this->app->make(AdminDashboardPendingSellersService::class)->summary();
        $this->assertSame(
            ['Seller 7', 'Seller 6', 'Seller 5', 'Seller 4', 'Seller 3'],
            array_column($summary['sellers'], 'name'),
        );

        $this->actingAs($this->makeAdmin(['dashboard.view', 'resellers.view']))
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('3 new this week')
            ->assertSee('>+2</span>', false)
            ->assertSee('title="Seller 7 - Seller 7 Co"', false)
            ->assertDontSee('2,537');
    }

    public function test_review_requests_opens_manage_resellers_with_the_reseller_permission(): void
    {
        $this->actingAs($this->makeAdmin(['dashboard.view', 'resellers.view']))
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('No sellers are waiting for approval.')
            ->assertSee('<a href="'.route('resellers.index').'"><span class="fs-16 text-body d-block mb-10">Review', false);

        $this->actingAs($this->makeAdmin(['dashboard.view']))
            ->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee('<span class="fs-16 text-body d-block mb-10">Review', false);
    }

    // Top Selling Products

    public function test_products_rank_by_delivered_units_with_their_supplier_company(): void
    {
        $north = $this->account('North', PortalCode::SUPPLIER);
        $south = $this->account('South', PortalCode::SUPPLIER);
        $lamp = $this->product($north, 'Lamp');
        $phone = $this->product($south, 'Phone');
        $fileId = DB::table('files')->insertGetId(['uuid' => 'IMAGE12345']);
        DB::table('product_images')->insert(['product_id' => $lamp, 'file_id' => $fileId, 'is_primary' => true]);

        $this->order($north, [[$lamp, 3, '10.00', '4.00'], [$lamp, 2, '10.00', '4.00']]);
        $this->order($south, [[$phone, 1, '999.00', '500.00']]);

        $products = $this->app->make(AdminDashboardTopProductsService::class)->products()->items();

        $this->assertSame(['Lamp', 'Phone'], array_column($products, 'name'));
        $this->assertSame(['North Co', 'South Co'], array_column($products, 'supplier_company'));
        $this->assertSame([5, 1], array_column($products, 'units_sold'));
        $this->assertSame(['LKR 50.00', 'LKR 999.00'], array_column($products, 'revenue_label'));
        $this->assertSame(['IMAGE12345', null], array_column($products, 'image_uuid'));
    }

    /**
     * @return array<string, array{OrderStatus}>
     */
    public static function statusesThatAreNotSales(): array
    {
        $cases = [];

        foreach (OrderStatus::cases() as $status) {
            if ($status !== OrderStatus::DELIVERED) {
                $cases[$status->value] = [$status];
            }
        }

        return $cases;
    }

    #[DataProvider('statusesThatAreNotSales')]
    public function test_only_delivered_orders_count_for_products_sellers_and_suppliers(OrderStatus $status): void
    {
        $supplier = $this->account('Supplier', PortalCode::SUPPLIER);
        $this->order(
            $supplier,
            [[$this->product($supplier, 'Lamp'), 1, '10.00', '4.00']],
            ['status' => $status, 'reseller_id' => $this->account('Reseller')->id],
        );

        $this->assertSame(0, $this->app->make(AdminDashboardTopProductsService::class)->products()->total());
        $this->assertSame([], $this->sellerNames('top'));
        $this->assertSame('0.00', $this->suppliers()[0]['revenue_label']);
    }

    public function test_product_date_filter_includes_both_days_and_pages_the_filtered_products(): void
    {
        $supplier = $this->account('Supplier', PortalCode::SUPPLIER);
        $times = [
            '2026-05-31 23:59:59' => false,
            '2026-06-01 00:00:00' => true,
            '2026-06-02 23:59:59' => true,
            '2026-06-03 00:00:00' => false,
        ];
        foreach (array_keys($times) as $time) {
            $this->order($supplier, [[$this->product($supplier, 'At '.$time), 1, '10.00', '4.00']], ['delivered_at' => $time]);
        }
        foreach (range(1, 6) as $number) {
            $this->order($supplier, [[$this->product($supplier, 'More '.$number), 2, '10.00', '4.00']], ['delivered_at' => '2026-06-01 12:00:00']);
        }

        $admin = $this->makeAdmin(['dashboard.view']);
        $query = ['date_from' => '2026-06-01', 'date_to' => '2026-06-02'];
        $first = $this->actingAs($admin)->getJson(route('dashboard.top-products', $query))->assertOk()->json('html');
        $second = $this->actingAs($admin)->getJson(route('dashboard.top-products', $query + ['page' => 2]))->assertOk()->json('html');

        $this->assertStringContainsString('Showing 1 to 6 of 8 entries', $first);
        $this->assertStringContainsString('Showing 7 to 8 of 8 entries', $second);
        foreach ($times as $time => $included) {
            $this->assertSame($included, str_contains($second, 'At '.$time), $time);
        }
    }

    public function test_deleted_supplier_does_not_break_the_product_row(): void
    {
        $supplier = $this->account('Supplier', PortalCode::SUPPLIER);
        $this->order($supplier, [[$this->product($supplier, 'Lamp'), 1, '10.00', '4.00']]);
        $supplier->delete();

        $this->actingAs($this->makeAdmin(['dashboard.view']))
            ->getJson(route('dashboard.top-products'))
            ->assertOk();
        $this->assertSame(
            '—',
            $this->app->make(AdminDashboardTopProductsService::class)->products()->items()[0]['supplier_company'],
        );
    }

    // Top and Bottom Sellers

    public function test_top_and_bottom_sellers_rank_in_opposite_order_with_stable_ties(): void
    {
        $low = $this->account('Low');
        $tieFirst = $this->account('Tie First');
        $tieSecond = $this->account('Tie Second');
        $high = $this->account('High');
        $this->account('No Sales');
        $this->sale($tieSecond, '50.00');
        $this->sale($tieFirst, '50.00');
        $this->sale($high, '60.00');
        $this->sale($high, '40.50');
        $this->sale($low, '5.00');

        $this->assertSame(['High', 'Tie First', 'Tie Second', 'Low'], $this->sellerNames('top'));
        $this->assertSame(['Low', 'Tie First', 'Tie Second', 'High'], $this->sellerNames('bottom'));

        $top = $this->rankings()->ranking('top', AdminDashboardPeriod::THIS_WEEK)->items()[0];
        $this->assertSame('LKR 100.50', $top['sales_label']);
        $this->assertSame(2, $top['completed_orders']);
        $this->assertSame('High Co', $top['company_name']);
    }

    public function test_each_ranking_is_limited_to_twenty_four_sellers(): void
    {
        foreach (range(1, 26) as $number) {
            $this->sale($this->account('Seller '.$number), $number.'.00');
        }

        $names = [];
        foreach (['top', 'bottom'] as $ranking) {
            foreach (range(1, 5) as $page) {
                $names[$ranking][] = array_column(
                    $this->rankings()->ranking($ranking, AdminDashboardPeriod::THIS_WEEK, $page)->items(),
                    'name',
                );
            }
            $names[$ranking] = array_merge(...$names[$ranking]);
        }

        $this->assertSame(array_map(fn (int $n): string => 'Seller '.$n, range(26, 3)), $names['top']);
        $this->assertSame(array_map(fn (int $n): string => 'Seller '.$n, range(1, 24)), $names['bottom']);
    }

    /**
     * @return array<string, array{AdminDashboardPeriod, string, string, string, string}>
     */
    public static function periods(): array
    {
        return [
            'day' => [AdminDashboardPeriod::THIS_DAY, '2026-06-16 23:59:59', '2026-06-17 00:00:00', '2026-06-17 23:59:59', '2026-06-18 00:00:00'],
            'week' => [AdminDashboardPeriod::THIS_WEEK, '2026-06-14 23:59:59', '2026-06-15 00:00:00', '2026-06-21 23:59:59', '2026-06-22 00:00:00'],
            'month' => [AdminDashboardPeriod::THIS_MONTH, '2026-05-31 23:59:59', '2026-06-01 00:00:00', '2026-06-30 23:59:59', '2026-07-01 00:00:00'],
            'year' => [AdminDashboardPeriod::THIS_YEAR, '2025-12-31 23:59:59', '2026-01-01 00:00:00', '2026-12-31 23:59:59', '2027-01-01 00:00:00'],
        ];
    }

    #[DataProvider('periods')]
    public function test_period_filter_recalculates_sellers_and_suppliers(
        AdminDashboardPeriod $period,
        string $before,
        string $first,
        string $last,
        string $after,
    ): void {
        $reseller = $this->account('Reseller');
        $supplier = $this->account('Supplier', PortalCode::SUPPLIER);
        $lamp = $this->product($supplier, 'Lamp');
        foreach ([$before, $first, $last, $after] as $index => $time) {
            $amount = (10 ** $index).'.00';
            $this->order($supplier, [[$lamp, 1, $amount, $amount]], [
                'reseller_id' => $reseller->id,
                'customer_payable_amount' => $amount,
                'delivered_at' => $time,
                'created_at' => $time,
            ]);
        }

        $admin = $this->makeAdmin(['dashboard.view']);
        foreach ([
            route('dashboard.seller-ranking', ['ranking' => 'top', 'period' => $period->value]),
            route('dashboard.seller-ranking', ['ranking' => 'bottom', 'period' => $period->value]),
            route('dashboard.supplier-details', ['period' => $period->value]),
        ] as $url) {
            $response = $this->actingAs($admin)->getJson($url)->assertOk()->assertJsonPath('period_label', $period->label());
            $this->assertStringContainsString('LKR 110.00', $response->json('html'));
        }
        $this->assertSame(2, $this->suppliers($period)[0]['orders']);
    }

    public function test_return_rate_uses_returned_orders_in_the_period(): void
    {
        $reseller = $this->account('Reseller');
        foreach (range(1, 3) as $ignored) {
            $this->sale($reseller, '10.00');
        }
        foreach (['2026-06-16 10:00:00', '2026-06-01 10:00:00'] as $returnedAt) {
            $this->makeOrder(OrderStatus::RETURNED, '2026-06-01 09:00:00', [
                'reseller_id' => $reseller->id,
                'returned_at' => $returnedAt,
            ]);
        }

        $this->assertSame(25.0, $this->rankings()->ranking('top', AdminDashboardPeriod::THIS_WEEK)->items()[0]['return_rate']);
    }

    // Supplier Details

    public function test_every_approved_supplier_is_reachable_and_ordered_by_revenue(): void
    {
        foreach (range(1, 7) as $number) {
            $supplier = $this->account('Supplier '.$number, PortalCode::SUPPLIER);
            $this->order($supplier, [[$this->product($supplier, 'P'.$number), 1, '999.00', $number.'.00']]);
        }
        $this->account('Idle', PortalCode::SUPPLIER);
        $this->account('Paused', PortalCode::SUPPLIER, UserStatus::SUSPENDED);
        $this->account('Waiting', PortalCode::SUPPLIER, UserStatus::PENDING);
        $this->account('Refused', PortalCode::SUPPLIER, UserStatus::REJECTED);
        $this->account('Reseller');

        $this->assertSame(
            ['Supplier 7 Co', 'Supplier 6 Co', 'Supplier 5 Co', 'Supplier 4 Co', 'Supplier 3 Co', 'Supplier 2 Co'],
            array_column($this->suppliers(), 'name'),
        );
        $this->assertSame(['Supplier 1 Co', 'Idle Co', 'Paused Co'], array_column($this->suppliers(page: 2), 'name'));
        $this->assertSame('LKR 0.00', $this->suppliers(page: 2)[1]['revenue_label']);
    }

    public function test_supplier_figures_use_cost_and_do_not_double_count(): void
    {
        $supplier = $this->account('Supplier', PortalCode::SUPPLIER);
        $lamp = $this->product($supplier, 'Lamp');
        $phone = $this->product($supplier, 'Phone');
        $orderId = $this->order($supplier, [[$lamp, 2, '100.00', '30.00'], [$phone, 1, '500.00', '200.25']]);
        foreach (['50.00', '25.00'] as $amount) {
            DB::table('order_payment_submissions')->insert([
                'order_id' => $orderId, 'method' => 'BANK_TRANSFER', 'review_status' => 'APPROVED', 'amount' => $amount,
            ]);
        }
        foreach ([OrderStatus::PENDING, OrderStatus::HOLD, OrderStatus::CONFIRMED, OrderStatus::DISPATCHED] as $status) {
            $this->order($supplier, [[$lamp, 1, '100.00', '30.00'], [$phone, 1, '500.00', '200.25']], ['status' => $status]);
        }

        $row = $this->suppliers()[0];

        $this->assertSame('LKR 260.25', $row['revenue_label']);
        $this->assertSame([5, 2, 1], [$row['orders'], $row['pending'], $row['dispatched']]);
    }

    public function test_supplier_revenue_in_another_currency_is_shown_but_not_added(): void
    {
        $lanka = $this->account('Lanka', PortalCode::SUPPLIER);
        $malaysia = $this->account('Malaysia', PortalCode::SUPPLIER);
        $lamp = $this->product($lanka, 'Lamp');
        $this->order($lanka, [[$lamp, 1, '10.00', '4.00']]);
        $this->order($lanka, [[$lamp, 1, '10.00', '4.00']]);
        $this->order($malaysia, [[$this->product($malaysia, 'Phone'), 1, '900.00', '800.00']], ['currency_code_snapshot' => 'MYR']);

        $this->assertSame(['LKR 8.00', 'MYR 800.00'], array_column($this->suppliers(), 'revenue_label'));
    }

    // Page and endpoints

    public function test_dashboard_renders_live_tables_with_links_the_admin_may_open(): void
    {
        $supplier = $this->account('Supplier', PortalCode::SUPPLIER);
        $product = $this->product($supplier, 'Lamp <b>');
        $this->order($supplier, [[$product, 1, '10.00', '4.00']], ['reseller_id' => $this->account('Reseller')->id]);
        $productUrl = route('products.show', DB::table('products')->where('id', $product)->value('uuid'));

        $this->actingAs($this->makeAdmin(['dashboard.view', 'products.view', 'suppliers.view']))
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Lamp <b>')
            ->assertSee('href="'.$productUrl.'"', false)
            ->assertSee('href="'.route('suppliers.show', $supplier->uuid).'"', false)
            ->assertDontSee('Smart Watch')
            ->assertDontSee('Mark Stjohn')
            ->assertDontSee('Nova Supply Co.');

        $this->actingAs($this->makeAdmin(['dashboard.view']))
            ->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee($productUrl, false)
            ->assertDontSee(route('suppliers.show', $supplier->uuid), false);
    }

    public function test_empty_tables_show_messages(): void
    {
        $response = $this->actingAs($this->makeAdmin(['dashboard.view']))->get(route('dashboard'))->assertOk()
            ->assertSee('No completed product sales for these dates.')
            ->assertSee('No suppliers found.');

        $this->assertSame(2, substr_count($response->getContent(), 'No completed sales in this period.'));
    }

    public function test_endpoints_validate_filters_and_require_dashboard_permission(): void
    {
        $admin = $this->makeAdmin(['dashboard.view']);
        foreach ([
            [route('dashboard.top-products', ['date_from' => '2026-06-02', 'date_to' => '2026-06-01']), 'date_to'],
            [route('dashboard.top-products', ['date_from' => 'yesterday']), 'date_from'],
            [route('dashboard.seller-ranking', ['ranking' => 'top', 'period' => 'last_decade']), 'period'],
            [route('dashboard.seller-ranking', ['ranking' => 'middle']), 'ranking'],
            [route('dashboard.seller-ranking'), 'ranking'],
            [route('dashboard.supplier-details', ['page' => 0]), 'page'],
        ] as [$url, $field]) {
            $this->actingAs($admin)->getJson($url)->assertUnprocessable()->assertJsonValidationErrors($field);
        }

        $other = $this->makeAdmin(['orders.view']);
        foreach (['dashboard.top-products', 'dashboard.seller-ranking', 'dashboard.supplier-details'] as $route) {
            $this->actingAs($other)->getJson(route($route, ['ranking' => 'top']))->assertForbidden();
        }
    }

    private function rankings(): AdminDashboardSellerRankingService
    {
        return $this->app->make(AdminDashboardSellerRankingService::class);
    }

    /**
     * @return list<string>
     */
    private function sellerNames(string $ranking): array
    {
        return array_column($this->rankings()->ranking($ranking, AdminDashboardPeriod::THIS_WEEK)->items(), 'name');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function suppliers(AdminDashboardPeriod $period = AdminDashboardPeriod::THIS_WEEK, int $page = 1): array
    {
        return $this->app->make(AdminDashboardSupplierDetailsService::class)->suppliers($period, $page)->items();
    }

    private function account(
        string $name,
        PortalCode $portalCode = PortalCode::RESELLER,
        UserStatus $status = UserStatus::ACTIVE,
        UserType $type = UserType::OWNER,
    ): User {
        $portal = Portal::query()->firstOrCreate(
            ['code' => $portalCode->value],
            ['uuid' => UuidService::generate(), 'name' => $portalCode->value],
        );
        $company = Company::query()->create([
            'uuid' => UuidService::generate(),
            'portal_id' => $portal->id,
            'name' => $name.' Co',
            'status' => 'ACTIVE',
        ]);
        $user = User::query()->create([
            'uuid' => UuidService::generate(),
            'company_id' => $company->id,
            'user_type' => $type->value,
            'status' => $status->value,
        ]);
        DB::table('user_profiles')->insert(['user_id' => $user->id, 'first_name' => $name]);

        return $user;
    }

    private function product(User $supplier, string $name): int
    {
        return DB::table('products')->insertGetId([
            'uuid' => UuidService::generate(),
            'supplier_id' => $supplier->id,
            'name' => $name,
        ]);
    }

    private function sale(User $reseller, string $amount): void
    {
        $this->makeOrder(OrderStatus::DELIVERED, '2026-06-16 09:00:00', [
            'reseller_id' => $reseller->id,
            'reseller_company_id' => $reseller->company_id,
            'customer_payable_amount' => $amount,
            'delivered_at' => '2026-06-16 10:00:00',
        ]);
    }

    /**
     * @param  list<array{0: int, 1: int, 2: string, 3: string}>  $items  Product, quantity, unit price, unit cost.
     * @param  array<string, mixed>  $overrides
     */
    private function order(User $supplier, array $items, array $overrides = []): int
    {
        $status = $overrides['status'] ?? OrderStatus::DELIVERED;
        $createdAt = $overrides['created_at'] ?? '2026-06-16 09:00:00';
        unset($overrides['status'], $overrides['created_at']);

        $order = $this->makeOrder($status, $createdAt, $overrides + [
            'supplier_id' => $supplier->id,
            'delivered_at' => '2026-06-16 10:00:00',
        ]);
        foreach ($items as [$productId, $quantity, $price, $cost]) {
            DB::table('order_items')->insert([
                'order_id' => $order->id,
                'product_id' => $productId,
                'quantity' => $quantity,
                'unit_selling_price' => $price,
                'unit_cost_snapshot' => $cost,
                'line_selling_total' => bcmul($price, (string) $quantity, 2),
            ]);
        }

        return $order->id;
    }
}

<?php

namespace Tests\Feature\Dashboard;

use App\Models\User;
use App\Services\Dashboard\AdminDashboardBestSellerService;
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
 * Admin dashboard Best Seller card against an isolated database.
 *
 * Test time is 2026-06-17 15:30 UTC, so the 30-day window is 19 May to 17 Jun.
 */
class AdminDashboardBestSellerTest extends TestCase
{
    use BuildsAdminDashboardFixtures;

    public function test_highest_completed_sales_amount_wins_across_companies(): void
    {
        $many = $this->makeReseller('Many', 'Orders', 'North Co');
        $best = $this->makeReseller('Best', 'Seller', 'South Co');
        $this->deliver($many, '100.00');
        $this->deliver($many, '100.00');
        $this->deliver($many, '100.00');
        $this->deliver($best, '1000.25');
        $this->deliver($best, '500.50');

        $this->assertSame([
            'uuid' => $best->uuid,
            'name' => 'Best Seller',
            'company_name' => 'South Co',
            'photo_uuid' => null,
            'sales_label' => 'LKR 1,500.75',
            'completed_orders' => 2,
        ], $this->bestSeller());
    }

    public function test_window_is_thirty_whole_days_by_delivery_date(): void
    {
        $reseller = $this->makeReseller('Window', 'Seller');
        $this->deliver($reseller, '1.00', '2026-05-18 23:59:59');
        $this->deliver($reseller, '2.00', '2026-05-19 00:00:00');
        $this->deliver($reseller, '4.00', '2026-06-17 23:59:59');
        $this->deliver($reseller, '8.00', '2026-06-18 00:00:00');
        // Created long ago but delivered in the window still counts.
        $this->deliver($reseller, '16.00', '2026-06-01 10:00:00', ['created' => '2026-01-01 10:00:00']);

        $best = $this->bestSeller();

        $this->assertSame('LKR 22.00', $best['sales_label']);
        $this->assertSame(3, $best['completed_orders']);
    }

    /**
     * @return array<string, array{OrderStatus}>
     */
    public static function otherStatuses(): array
    {
        $cases = [];

        foreach (OrderStatus::cases() as $status) {
            if ($status !== OrderStatus::DELIVERED) {
                $cases[$status->value] = [$status];
            }
        }

        return $cases;
    }

    #[DataProvider('otherStatuses')]
    public function test_only_delivered_orders_are_completed_sales(OrderStatus $status): void
    {
        // A delivered_at left on the order must not make it a sale.
        $this->deliver($this->makeReseller('Other', 'Status'), '999.00', '2026-06-10 10:00:00', ['status' => $status]);

        $this->assertNull($this->bestSeller());
    }

    public function test_ties_use_order_count_then_the_lowest_reseller_id(): void
    {
        $first = $this->makeReseller('First', 'Reseller');
        $second = $this->makeReseller('Second', 'Reseller');
        $third = $this->makeReseller('Third', 'Reseller');
        $this->deliver($first, '100.00');
        $this->deliver($third, '50.00');
        $this->deliver($third, '50.00');
        $this->deliver($second, '50.00');
        $this->deliver($second, '50.00');

        $this->assertSame('Second Reseller', $this->bestSeller()['name']);
    }

    public function test_related_rows_do_not_multiply_orders(): void
    {
        $order = $this->deliver($this->makeReseller('Single', 'Order'), '75.00');

        foreach (['50.00', '25.00'] as $amount) {
            DB::table('order_payment_submissions')->insert([
                'order_id' => $order,
                'method' => 'BANK_TRANSFER',
                'review_status' => 'APPROVED',
                'amount' => $amount,
            ]);
        }

        $best = $this->bestSeller();

        $this->assertSame('LKR 75.00', $best['sales_label']);
        $this->assertSame(1, $best['completed_orders']);
    }

    public function test_only_existing_reseller_accounts_are_eligible(): void
    {
        $deleted = $this->makeReseller('Deleted', 'Reseller');
        $this->deliver($deleted, '900.00');
        $deleted->delete();
        $this->deliver($this->makeReseller('Not', 'Reseller', 'Supplier Co', PortalCode::SUPPLIER), '800.00');
        $this->deliver($this->makeReseller('Real', 'Reseller'), '10.00');

        $this->assertSame('Real Reseller', $this->bestSeller()['name']);
    }

    public function test_currencies_are_not_ranked_against_each_other(): void
    {
        $lk = $this->makeReseller('Lanka', 'Reseller');
        $my = $this->makeReseller('Malaysia', 'Reseller');
        $this->deliver($lk, '100.00');
        $this->deliver($lk, '100.00');
        $this->deliver($my, '500.00', '2026-06-10 10:00:00', ['currency_code_snapshot' => 'MYR']);

        $best = $this->bestSeller();

        $this->assertSame('Lanka Reseller', $best['name']);
        $this->assertSame('LKR 200.00', $best['sales_label']);
    }

    public function test_card_shows_the_reseller_photo_company_figures_and_profile_link(): void
    {
        $reseller = $this->makeReseller('Nimal', 'Perera', 'Alpha & Sons', PortalCode::RESELLER, 'PHOTO12345');
        $this->deliver($reseller, '1234.50');

        $this->actingAs($this->makeAdmin(['dashboard.view', 'resellers.view']))
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Best Seller Of The Month')
            ->assertSee('Top Performer')
            ->assertSee('Nimal Perera')
            ->assertSee('Alpha & Sons')
            ->assertSee('LKR 1,234.50')
            ->assertSee('1 successful order in the last 30 days')
            ->assertSee(route('files.thumbnail', ['uuid' => 'PHOTO12345', 'size' => 'md']), false)
            ->assertSee('href="'.route('resellers.show', $reseller->uuid).'"', false)
            ->assertDontSee('Michael Marquez')
            ->assertDontSee('$3.5K');
    }

    public function test_missing_photo_uses_the_default_and_link_needs_reseller_permission(): void
    {
        $reseller = $this->makeReseller('Nimal', 'Perera');
        $this->deliver($reseller, '10.00');

        $html = $this->actingAs($this->makeAdmin(['dashboard.view']))
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Nimal Perera')
            ->assertDontSee('Details View')
            ->assertDontSee(route('resellers.show', $reseller->uuid), false)
            ->getContent();

        $this->assertMatchesRegularExpression(
            '/src="'.preg_quote(asset('assets/images/profile.jpg'), '/').'"\s+class="best-seller-avatar"/',
            $html,
        );
    }

    public function test_missing_profile_does_not_break_the_card(): void
    {
        $reseller = $this->makeReseller('Gone', 'Profile');
        DB::table('user_profiles')->where('user_id', $reseller->id)->delete();
        $this->deliver($reseller, '10.00');

        $best = $this->bestSeller();

        $this->assertSame('Reseller unavailable', $best['name']);
        $this->assertNull($best['photo_uuid']);
    }

    public function test_empty_state_shows_no_figures(): void
    {
        $this->actingAs($this->makeAdmin(['dashboard.view', 'resellers.view']))
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Best Seller Of The Month')
            ->assertSee('No completed sales in the last 30 days.')
            ->assertDontSee('Top Performer')
            ->assertDontSee('successful order')
            ->assertDontSee('Details View');
    }

    /**
     * @return array<string, mixed>|null
     */
    private function bestSeller(): ?array
    {
        return $this->app->make(AdminDashboardBestSellerService::class)->bestSeller();
    }

    private function makeReseller(
        string $firstName,
        string $lastName,
        string $companyName = 'Reseller Co',
        PortalCode $portalCode = PortalCode::RESELLER,
        ?string $photo = null,
    ): User {
        $portal = Portal::query()->firstOrCreate(
            ['code' => $portalCode->value],
            ['uuid' => UuidService::generate(), 'name' => $portalCode->value],
        );
        $company = Company::query()->create([
            'uuid' => UuidService::generate(),
            'portal_id' => $portal->id,
            'name' => $companyName,
            'status' => 'ACTIVE',
        ]);
        $user = User::query()->create([
            'uuid' => UuidService::generate(),
            'company_id' => $company->id,
            'user_type' => UserType::OWNER->value,
            'status' => UserStatus::ACTIVE->value,
        ]);
        DB::table('user_profiles')->insert([
            'user_id' => $user->id,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'profile_photo' => $photo,
        ]);

        return $user;
    }

    /**
     * @param  array{status?: OrderStatus, created?: string, currency_code_snapshot?: string}  $options
     */
    private function deliver(
        User $reseller,
        string $amount,
        string $deliveredAt = '2026-06-10 10:00:00',
        array $options = [],
    ): int {
        return $this->makeOrder(
            $options['status'] ?? OrderStatus::DELIVERED,
            $options['created'] ?? '2026-05-10 10:00:00',
            [
                'reseller_id' => $reseller->id,
                'reseller_company_id' => $reseller->company_id,
                'customer_payable_amount' => $amount,
                'currency_code_snapshot' => $options['currency_code_snapshot'] ?? 'LKR',
                'delivered_at' => $deliveredAt,
            ],
        )->id;
    }
}

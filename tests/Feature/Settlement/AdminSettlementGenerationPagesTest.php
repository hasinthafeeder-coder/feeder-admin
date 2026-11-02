<?php

namespace Tests\Feature\Settlement;

use App\Models\User;
use App\Services\Settlement\AdminIntroducerBonusMonthlyGenerationService;
use App\Services\Settlement\AdminResellerDailySettlementGenerationService;
use App\Services\Settlement\AdminSupplierDailySettlementGenerationService;
use Feeder\Core\Authorization\Services\PermissionService;
use Feeder\Core\Contracts\PermissionServiceInterface;
use Feeder\Core\Enums\UserType;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Mockery;
use Tests\TestCase;

/**
 * Admin generation pages. Generation services are mocked, so these tests do not
 * write settlement or bonus rows and do not open the shared dropshipping database.
 */
class AdminSettlementGenerationPagesTest extends TestCase
{
    /** @var list<string> */
    private array $allowedPermissions = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->isolateFromSharedDatabase();
        config(['cache.default' => 'array']);
        $this->bindGenerationServices();
    }

    public function test_generation_routes_are_separate_and_csrf_protected(): void
    {
        $expected = [
            'settlements.suppliers.daily-generation' => ['GET', 'permission:settlements.suppliers.generate'],
            'settlements.suppliers.daily-generation.run' => ['POST', 'permission:settlements.suppliers.generate'],
            'settlements.resellers.daily-generation' => ['GET', 'permission:settlements.resellers.generate'],
            'settlements.resellers.daily-generation.run' => ['POST', 'permission:settlements.resellers.generate'],
            'settlements.introducer-bonus.monthly-generation' => ['GET', 'permission:settlements.introducer_bonus.generate'],
            'settlements.introducer-bonus.monthly-generation.run' => ['POST', 'permission:settlements.introducer_bonus.generate'],
        ];

        foreach ($expected as $name => [$method, $permission]) {
            $route = Route::getRoutes()->getByName($name);

            $this->assertNotNull($route, $name);
            $this->assertContains($method, $route->methods());
            $this->assertContains($permission, $route->gatherMiddleware());
            $this->assertTrue(
                collect($route->gatherMiddleware())->contains(
                    fn (string $middleware): bool => $middleware === PreventRequestForgery::class
                        || $middleware === 'web'
                        || str_contains($middleware, 'PreventRequestForgery')
                ),
                $name.' must run inside the web middleware group.'
            );
        }

        $this->assertNotSame(
            route('settlements.suppliers.daily-generation'),
            route('settlements.resellers.daily-generation')
        );
        $this->assertNotSame(
            route('settlements.resellers.daily-generation'),
            route('settlements.introducer-bonus.monthly-generation')
        );
    }

    public function test_post_without_csrf_token_is_rejected_outside_the_test_bypass(): void
    {
        $middleware = new class(app(), app('encrypter')) extends PreventRequestForgery
        {
            protected function runningUnitTests()
            {
                return false;
            }
        };

        $request = Request::create('/settlements/suppliers/daily-generation', 'POST');
        $request->setLaravelSession($this->app['session']->driver());
        $request->session()->start();

        try {
            $middleware->handle($request, fn () => response('generated'));
            $this->fail('A POST without a CSRF token must be rejected.');
        } catch (TokenMismatchException) {
            $this->assertTrue(true);
        }

        $request->merge(['_token' => $request->session()->token()]);
        $response = $middleware->handle($request, fn () => response('generated'));

        $this->assertSame(200, $response->getStatusCode());
    }

    public function test_guest_cannot_open_or_post_generation_pages(): void
    {
        foreach ($this->pages() as $page) {
            $this->get(route($page['show']))->assertRedirect(route('login'));
            $this->post(route($page['run']), ['confirm_generate' => '1'])->assertRedirect(route('login'));
        }
    }

    public function test_view_permission_alone_cannot_open_or_post_generation(): void
    {
        $this->allowPermissions([
            'settlements.suppliers.view',
            'settlements.resellers.view',
            'settlements.introducer_bonus.view',
            'dashboard.view',
        ]);

        foreach ($this->pages() as $page) {
            $this->actingAs($this->admin())
                ->get(route($page['show']))
                ->assertForbidden();

            $this->actingAs($this->admin())
                ->post(route($page['run']), ['confirm_generate' => '1'])
                ->assertForbidden();
        }
    }

    public function test_each_generation_permission_cannot_open_the_other_pages(): void
    {
        $pages = $this->pages();

        foreach ($pages as $page) {
            $this->allowPermissions([$page['view'], $page['generate'], 'dashboard.view']);
            $this->service($page['service'])
                ->shouldReceive('describe')
                ->andReturn($this->pagePayload($page['type']));

            $this->actingAs($this->admin())
                ->get(route($page['show']))
                ->assertOk();

            foreach ($pages as $other) {
                if ($other['show'] === $page['show']) {
                    continue;
                }

                $this->actingAs($this->admin())
                    ->get(route($other['show']))
                    ->assertForbidden();

                $this->actingAs($this->admin())
                    ->post(route($other['run']), ['confirm_generate' => '1'])
                    ->assertForbidden();
            }
        }
    }

    public function test_get_shows_the_generation_page_and_does_not_generate(): void
    {
        foreach ($this->pages() as $page) {
            $this->allowPermissions([$page['view'], $page['generate'], 'dashboard.view']);
            $service = $this->service($page['service']);
            $service->shouldReceive('describe')->once()->andReturn($this->pagePayload($page['type']));
            $service->shouldReceive('generate')->never();

            $this->actingAs($this->admin())
                ->get(route($page['show']))
                ->assertOk()
                ->assertSee($page['type'])
                ->assertSee('2026-10-24')
                ->assertSee($page['button'])
                ->assertSee('name="_token"', false)
                ->assertSee(route($page['run']), false)
                ->assertDontSee($page['other_type']);
        }
    }

    public function test_post_requires_confirmation_before_generation(): void
    {
        foreach ($this->pages() as $page) {
            $this->allowPermissions([$page['view'], $page['generate'], 'dashboard.view']);
            $service = $this->service($page['service']);
            $service->shouldReceive('generate')->never();

            $this->actingAs($this->admin())
                ->from(route($page['show']))
                ->post(route($page['run']), [])
                ->assertRedirect(route($page['show']))
                ->assertSessionHasErrors('confirm_generate');
        }
    }

    public function test_confirmed_post_returns_success_counts_from_the_generation_service(): void
    {
        foreach ($this->pages() as $page) {
            $this->allowPermissions([$page['view'], $page['generate'], 'dashboard.view']);
            $service = $this->service($page['service']);
            $service->shouldReceive('generate')->once()->andReturn([
                'outcome' => 'success',
                'message' => 'Markets: success=1, skipped=0, failed=0.',
                'success_market_count' => 1,
                'failed_market_count' => 0,
                'skipped_market_count' => 0,
                'markets' => [[
                    'market_code' => 'LK',
                    'period' => '2026-10-24',
                    'status' => 'success',
                    'detail' => 'batch SB-1, invoices 2',
                    'exceptions' => [],
                    'error_code' => '',
                    'error_message' => '',
                ]],
            ]);

            $this->actingAs($this->admin())
                ->post(route($page['run']), [
                    'confirm_generate' => '1',
                    'market_id' => 99,
                    'settlement_date' => '2020-01-01',
                ])
                ->assertRedirect(route($page['show']))
                ->assertSessionHas($page['session'], fn (array $result): bool => $result['outcome'] === 'success'
                    && $result['success_market_count'] === 1);
        }
    }

    public function test_failed_generation_result_is_visible_with_the_error_detail(): void
    {
        foreach ($this->pages() as $page) {
            $this->allowPermissions([$page['view'], $page['generate'], 'dashboard.view']);
            $service = $this->service($page['service']);
            $service->shouldReceive('describe')->once()->andReturn($this->pagePayload($page['type']));
            $service->shouldReceive('generate')->never();

            $this->actingAs($this->admin())
                ->withSession([
                    $page['session'] => [
                        'outcome' => 'failed',
                        'message' => 'Markets: success=0, skipped=0, failed=1.',
                        'success_market_count' => 0,
                        'failed_market_count' => 1,
                        'skipped_market_count' => 0,
                        'markets' => [[
                            'market_code' => 'LK',
                            'period' => '2026-10-24',
                            'status' => 'failed',
                            'detail' => 'SETTLEMENT_FAILED courier row is inconsistent',
                            'exceptions' => ['INVALID_UNIT_COST_SNAPSHOT: cost snapshot is missing'],
                            'error_code' => 'SETTLEMENT_FAILED',
                            'error_message' => 'courier row is inconsistent',
                        ]],
                    ],
                ])
                ->get(route($page['show']))
                ->assertOk()
                ->assertSee('SETTLEMENT_FAILED')
                ->assertSee('courier row is inconsistent')
                ->assertSee('INVALID_UNIT_COST_SNAPSHOT: cost snapshot is missing')
                ->assertSee('failed 1');
        }
    }

    public function test_repeated_post_can_report_that_generation_is_already_running(): void
    {
        foreach ($this->pages() as $page) {
            $this->allowPermissions([$page['view'], $page['generate'], 'dashboard.view']);
            $service = $this->service($page['service']);
            $service->shouldReceive('generate')->twice()->andReturn(
                [
                    'outcome' => 'success',
                    'message' => 'Markets: success=1, skipped=0, failed=0.',
                    'success_market_count' => 1,
                    'failed_market_count' => 0,
                    'skipped_market_count' => 0,
                    'markets' => [],
                ],
                [
                    'outcome' => 'busy',
                    'message' => 'This generation is already running. Wait for it to finish before trying again.',
                    'success_market_count' => 0,
                    'failed_market_count' => 0,
                    'skipped_market_count' => 0,
                    'markets' => [],
                ],
            );

            $admin = $this->admin();

            $this->actingAs($admin)
                ->post(route($page['run']), ['confirm_generate' => '1'])
                ->assertSessionHas($page['session'], fn (array $result): bool => $result['outcome'] === 'success');

            $this->actingAs($admin)
                ->post(route($page['run']), ['confirm_generate' => '1'])
                ->assertSessionHas($page['session'], fn (array $result): bool => $result['outcome'] === 'busy'
                    && str_contains($result['message'], 'already running'));
        }
    }

    private function isolateFromSharedDatabase(): void
    {
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.url' => null,
        ]);

        foreach (array_keys(config('database.connections')) as $name) {
            DB::purge($name);
        }

        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->assertNotSame('dropshipping', config('database.connections.sqlite.database'));
    }

    /**
     * @param  class-string  $service
     */
    private function service(string $service): Mockery\MockInterface
    {
        $bound = $this->app->make($service);

        $this->assertInstanceOf(Mockery\MockInterface::class, $bound);

        return $bound;
    }

    private function bindGenerationServices(): void
    {
        foreach ([
            AdminSupplierDailySettlementGenerationService::class,
            AdminResellerDailySettlementGenerationService::class,
            AdminIntroducerBonusMonthlyGenerationService::class,
        ] as $service) {
            $this->app->instance($service, Mockery::mock($service));
        }
    }

    /**
     * @return list<array<string, string>>
     */
    private function pages(): array
    {
        return [
            [
                'view' => 'settlements.suppliers.view',
                'generate' => 'settlements.suppliers.generate',
                'show' => 'settlements.suppliers.daily-generation',
                'run' => 'settlements.suppliers.daily-generation.run',
                'session' => 'supplier_daily_generation_result',
                'type' => 'Supplier daily settlement',
                'other_type' => 'Reseller daily settlement',
                'button' => 'Generate Now',
                'service' => AdminSupplierDailySettlementGenerationService::class,
            ],
            [
                'view' => 'settlements.resellers.view',
                'generate' => 'settlements.resellers.generate',
                'show' => 'settlements.resellers.daily-generation',
                'run' => 'settlements.resellers.daily-generation.run',
                'session' => 'reseller_daily_generation_result',
                'type' => 'Reseller daily settlement',
                'other_type' => 'Monthly introducer bonus',
                'button' => 'Generate Now',
                'service' => AdminResellerDailySettlementGenerationService::class,
            ],
            [
                'view' => 'settlements.introducer_bonus.view',
                'generate' => 'settlements.introducer_bonus.generate',
                'show' => 'settlements.introducer-bonus.monthly-generation',
                'run' => 'settlements.introducer-bonus.monthly-generation.run',
                'session' => 'introducer_bonus_monthly_generation_result',
                'type' => 'Monthly introducer bonus',
                'other_type' => 'Supplier daily settlement',
                'button' => 'Generate Monthly Bonuses',
                'service' => AdminIntroducerBonusMonthlyGenerationService::class,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function pagePayload(string $type): array
    {
        return [
            'generation_type' => $type,
            'invocation' => 'existing-generation',
            'schedule' => 'Scheduled by the existing command when cron is configured.',
            'warning' => 'Opening this page does not generate settlements.',
            'markets' => [[
                'market_code' => 'LK',
                'timezone' => 'Asia/Colombo',
                'period' => '2026-10-24',
                'summary' => '2 payable items',
                'existing' => 'None',
                'error' => null,
            ]],
        ];
    }

    /**
     * @param  list<string>  $permissions
     */
    private function allowPermissions(array $permissions): void
    {
        $this->allowedPermissions = $permissions;

        $mock = Mockery::mock(PermissionService::class);
        $mock->shouldReceive('hasPermission')
            ->andReturnUsing(fn ($user, string $permission): bool => in_array($permission, $this->allowedPermissions, true));
        $mock->shouldReceive('hasAnyPermission')
            ->andReturnUsing(fn ($user, array $permissions): bool => collect($permissions)->intersect($this->allowedPermissions)->isNotEmpty());
        $mock->shouldReceive('hasAllPermissions')
            ->andReturnUsing(fn ($user, array $permissions): bool => collect($permissions)->diff($this->allowedPermissions)->isEmpty());
        $mock->shouldReceive('getEffectivePermissions')->andReturn(collect());

        $this->app->instance(PermissionService::class, $mock);
        $this->app->instance(PermissionServiceInterface::class, $mock);
    }

    private function admin(): User
    {
        $admin = new User;
        $admin->forceFill([
            'id' => 42,
            'email' => 'generation-admin@example.test',
            'user_type' => UserType::SUPER_ADMIN->value,
            'status' => 'ACTIVE',
        ]);
        $admin->exists = true;

        return $admin;
    }
}

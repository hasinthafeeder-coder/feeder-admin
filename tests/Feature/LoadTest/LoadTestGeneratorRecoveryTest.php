<?php

namespace Tests\Feature\LoadTest;

use App\Services\LoadTest\LoadTestClock;
use App\Services\LoadTest\LoadTestCourierCsv;
use App\Services\LoadTest\LoadTestOrderPlan;
use App\Services\LoadTest\LoadTestOrdersGenerator;
use App\Services\LoadTest\LoadTestReceiptConfirmer;
use Feeder\Core\Models\Courier;
use Feeder\Core\Models\CourierService;
use Feeder\Core\Models\Currency;
use Feeder\Core\Models\Market;
use Feeder\Core\Models\Order;
use Feeder\Core\Models\OrderItem;
use Feeder\Core\Models\Shipment;
use Feeder\Core\Models\User;
use Feeder\Core\Services\Courier\ReceiptImport\CourierReceiptImportService;
use Feeder\Core\Services\Courier\ReceiptImport\RoyalExpressInvoiceParser;
use Feeder\Core\Support\MarketBusinessDateResolver;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Mockery;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

/**
 * Resume and receipt regressions for the load-test generator.
 *
 * These tests do not connect to the shared dropshipping database.
 */
class LoadTestGeneratorRecoveryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.driver' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.url' => null,
            'database.connections.mysql.database' => ':memory:',
            'database.connections.mysql.url' => null,
        ]);

        foreach (array_keys(config('database.connections')) as $name) {
            DB::purge($name);
        }

        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->assertNotSame('dropshipping', config('database.connections.sqlite.database'));
        $this->assertNotSame('dropshipping', config('database.connections.mysql.database'));
    }

    public function test_completed_manifest_is_refused_before_receipts_or_database_work(): void
    {
        $manifest = [
            'run_id' => 'oct2026a',
            'completed' => true,
            'bindings' => ['9921' => ['supplier_id' => 35, 'variant_ids' => [1], 'courier' => 'ROYAL']],
            'imports' => [],
        ];
        $directory = $this->manifestDirectory($manifest);
        $path = $directory.DIRECTORY_SEPARATOR.'oct2026a.json';
        $before = file_get_contents($path);

        $generator = app(LoadTestOrdersGenerator::class);

        try {
            $generator->execute('oct2026a', $directory, 'dropshipping');
            $this->fail('A completed load-test run was processed again.');
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'Load-test run oct2026a is already completed. Refusing to process it again under the same run ID.',
                $exception->getMessage()
            );
        }

        try {
            $generator->execute('oct2026a', $directory, 'dropshipping');
            $this->fail('A second attempt started a new run under the completed run ID.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('already completed', $exception->getMessage());
        }

        $this->assertSame($before, file_get_contents($path));
        $this->removeDirectory($directory);
    }

    public function test_incomplete_manifest_is_not_treated_as_completed(): void
    {
        $directory = $this->manifestDirectory([
            'run_id' => 'oct2026a',
            'completed' => false,
            'bindings' => [],
        ]);
        $path = $directory.DIRECTORY_SEPARATOR.'oct2026a.json';
        $before = file_get_contents($path);

        try {
            app(LoadTestOrdersGenerator::class)->execute('oct2026a', $directory, 'dropshipping');
            $this->fail('An incomplete run bypassed the execution guard.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('APP_ENV', $exception->getMessage());
            $this->assertStringNotContainsString('already completed', $exception->getMessage());
            $this->assertStringNotContainsString('could not find driver', $exception->getMessage());
        }

        $this->assertSame($before, file_get_contents($path));
        $this->removeDirectory($directory);
    }

    public function test_missing_binding_recovers_a_royal_retarget_from_the_shipment(): void
    {
        $plan = new LoadTestOrderPlan;
        $planned = $this->sequence($plan->specs('oct2026a'), 9921);
        $retargeted = $plan->retargetCourier($planned, 'ROYAL');

        $this->assertSame('FARDAR', $planned['courier']);
        $this->assertSame('LTAPI2ACB468009921', $planned['tracking_number']);
        $this->assertSame('ROYAL', $retargeted['courier']);
        $this->assertSame('LTRA2ACB468009921', $retargeted['tracking_number']);

        $saved = [
            'sequence' => 1,
            'marker' => 'LOADTEST:oct2026a:00001',
            'courier' => 'TRANSEXPRESS',
            'tracking_number' => 'LTKEEP00001',
        ];
        $recovered = $this->bindRecoveredSpecs(
            [$planned, $saved],
            [
                '1' => [
                    'supplier_id' => 39,
                    'variant_ids' => [4],
                    'courier' => 'TRANSEXPRESS',
                    'tracking_number' => 'LTKEEP00001',
                ],
            ],
            [
                $planned['marker'] => $this->persistedOrder(
                    (string) $planned['marker'],
                    9921,
                    35,
                    [2, 1],
                    'ROYAL',
                    'LTRA2ACB468009921',
                    'FARDAR',
                ),
            ],
        );

        $this->assertSame(35, $recovered[0]['supplier_id']);
        $this->assertSame([2, 1], $recovered[0]['variant_ids']);
        $this->assertSame('ROYAL', $recovered[0]['courier']);
        $this->assertSame('LTRA2ACB468009921', $recovered[0]['tracking_number']);
        $this->assertNotSame($planned['courier'], $recovered[0]['courier']);
        $this->assertNotSame($planned['tracking_number'], $recovered[0]['tracking_number']);
        $this->assertSame('TRANSEXPRESS', $recovered[1]['courier']);
        $this->assertSame('LTKEEP00001', $recovered[1]['tracking_number']);
        $this->assertSame(39, $recovered[1]['supplier_id']);
        $this->assertSame([4], $recovered[1]['variant_ids']);
    }

    public function test_pending_order_without_shipment_recovers_when_booking_is_not_required(): void
    {
        $plan = new LoadTestOrderPlan;
        $planned = $this->specWhere('oct2026a', fn (array $spec): bool => $spec['status'] === 'PENDING' && $spec['payment'] === 'bank_pending');
        $this->assertFalse($plan->needsBooking($planned));
        $this->assertNotSame('', (string) ($planned['courier'] ?? ''));

        $order = $this->unsavedOrder((string) $planned['marker'], (int) $planned['sequence'], 35, [2, 1]);
        $recovered = $this->bindRecoveredSpecs(
            [$planned],
            [
                (string) $planned['sequence'] => [
                    'supplier_id' => 35,
                    'variant_ids' => [2, 1],
                    'courier' => 'FARDAR',
                    'tracking_number' => 'LTSTALE',
                ],
            ],
            [$planned['marker'] => $order],
        );

        $this->assertSame($planned['marker'], $recovered[0]['marker']);
        $this->assertSame(35, $recovered[0]['supplier_id']);
        $this->assertSame([2, 1], $recovered[0]['variant_ids']);
        $this->assertSame('', $recovered[0]['courier']);
        $this->assertSame('', $recovered[0]['tracking_number']);
        $this->assertNotSame('FARDAR', $recovered[0]['courier']);
        $this->assertNotSame('LTSTALE', $recovered[0]['tracking_number']);
        $this->assertOrderUntouched($order, 35, [2, 1]);
        $this->assertNull($order->shipment);
    }

    public function test_missing_shipment_is_refused_when_booking_is_required(): void
    {
        $plan = new LoadTestOrderPlan;
        $planned = $this->sequence($plan->specs('oct2026a'), 9921);
        $this->assertTrue($plan->needsBooking($planned));

        $order = $this->unsavedOrder((string) $planned['marker'], 9921, 35, [1]);

        try {
            $this->bindRecoveredSpecs([$planned], [], [$planned['marker'] => $order]);
            $this->fail('A planned booking without a shipment was recovered.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString((string) $planned['marker'], $exception->getMessage());
            $this->assertStringContainsString('no matching shipment', $exception->getMessage());
            $this->assertStringContainsString('planned courier', $exception->getMessage());
        }

        $this->assertOrderUntouched($order, 35, [1]);
        $this->assertNull($order->shipment);
    }

    public function test_checkpoint_behind_database_resume_does_not_duplicate_or_modify_existing_orders(): void
    {
        $plan = new LoadTestOrderPlan;
        $specs = $plan->specs('oct2026a');
        $pending = null;
        $unpersisted = null;
        foreach ($specs as $spec) {
            if ($spec['status'] !== 'PENDING' || $spec['payment'] !== 'cod' || $spec['market'] !== 'lk') {
                continue;
            }
            if ($pending === null) {
                $pending = $spec;
                continue;
            }
            $unpersisted = $spec;
            break;
        }
        $this->assertIsArray($pending);
        $this->assertIsArray($unpersisted);
        $this->assertFalse($plan->needsBooking($pending));

        $booked = $this->sequence($specs, 9921);
        $this->assertTrue($plan->needsBooking($booked));

        $pendingOrder = $this->unsavedOrder((string) $pending['marker'], (int) $pending['sequence'], 41, [9, 8]);
        $bookedOrder = $this->persistedOrder(
            (string) $booked['marker'],
            9921,
            35,
            [2, 1],
            'ROYAL',
            'LTRAKEEP009921',
            'FARDAR',
        );
        $bookedOrder->syncOriginal();
        $bookedOrder->shipment->syncOriginal();

        $recovered = $this->bindRecoveredSpecs(
            [$pending, $booked, $unpersisted],
            [
                '1' => [
                    'supplier_id' => 99,
                    'variant_ids' => [3],
                    'courier' => 'FARDAR',
                    'tracking_number' => 'LTOLD',
                ],
            ],
            [
                $pending['marker'] => $pendingOrder,
                $booked['marker'] => $bookedOrder,
            ],
        );

        $this->assertCount(3, $recovered);
        $this->assertSame(
            [$pending['marker'], $booked['marker'], $unpersisted['marker']],
            array_column($recovered, 'marker'),
        );
        $this->assertSame(array_unique(array_column($recovered, 'marker')), array_column($recovered, 'marker'));

        $this->assertSame(41, $recovered[0]['supplier_id']);
        $this->assertSame([9, 8], $recovered[0]['variant_ids']);
        $this->assertSame('', $recovered[0]['courier']);
        $this->assertSame('', $recovered[0]['tracking_number']);
        $this->assertOrderUntouched($pendingOrder, 41, [9, 8]);
        $this->assertNull($pendingOrder->shipment);

        $this->assertSame(35, $recovered[1]['supplier_id']);
        $this->assertSame([2, 1], $recovered[1]['variant_ids']);
        $this->assertSame('ROYAL', $recovered[1]['courier']);
        $this->assertSame('LTRAKEEP009921', $recovered[1]['tracking_number']);
        $this->assertNotSame($booked['courier'], $recovered[1]['courier']);
        $this->assertOrderUntouched($bookedOrder, 35, [2, 1]);
        $this->assertSame('LTRAKEEP009921', $bookedOrder->shipment->tracking_number);
        $this->assertSame(35, (int) $bookedOrder->shipment->supplier_id);
        $this->assertFalse($bookedOrder->shipment->isDirty());

        $this->assertSame($unpersisted, $recovered[2]);
        $this->assertArrayNotHasKey('supplier_id', $recovered[2]);
    }

    public function test_missing_binding_without_a_shipment_does_not_keep_the_planned_courier(): void
    {
        $planned = $this->sequence((new LoadTestOrderPlan)->specs('oct2026a'), 9921);
        $order = new Order;
        $order->id = 9921;
        $order->supplier_id = 35;
        $order->legacy_order_number = $planned['marker'];
        $order->setRelation('items', new Collection([$this->item(9921, 1)]));
        $order->setRelation('shipment', null);

        try {
            $this->bindRecoveredSpecs([$planned], [], [$planned['marker'] => $order]);
            $this->fail('An existing order without a shipment was rebound to its planned courier.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString((string) $planned['marker'], $exception->getMessage());
            $this->assertStringContainsString('no matching shipment', $exception->getMessage());
            $this->assertStringContainsString('planned courier', $exception->getMessage());
        }
    }

    public function test_missing_binding_rejects_an_inconsistent_shipment(): void
    {
        $planned = $this->sequence((new LoadTestOrderPlan)->specs('oct2026a'), 9921);
        $order = $this->persistedOrder(
            (string) $planned['marker'],
            9921,
            35,
            [1],
            'ROYAL',
            'LTRA2ACB468009921',
            'ROYAL',
        );
        $order->shipment->supplier_id = 39;

        try {
            $this->bindRecoveredSpecs([$planned], [], [$planned['marker'] => $order]);
            $this->fail('A shipment supplier mismatch was rebound.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('supplier does not match its shipment', $exception->getMessage());
        }

        $order = $this->persistedOrder(
            (string) $planned['marker'],
            9921,
            35,
            [1],
            'ROYAL',
            'LTRA2ACB468009921',
            'ROYAL',
        );
        $order->shipment->service->courier_id = 99;

        try {
            $this->bindRecoveredSpecs([$planned], [], [$planned['marker'] => $order]);
            $this->fail('An inconsistent courier was rebound to the planned courier.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('shipment courier is incomplete or inconsistent', $exception->getMessage());
            $this->assertStringContainsString('planned courier', $exception->getMessage());
        }
    }

    public function test_partial_binding_without_a_courier_recovers_the_royal_shipment(): void
    {
        $planned = $this->sequence((new LoadTestOrderPlan)->specs('oct2026a'), 9921);
        $recovered = $this->bindRecoveredSpecs(
            [$planned],
            [
                '9921' => [
                    'supplier_id' => 35,
                    'variant_ids' => [2, 1],
                ],
            ],
            [
                $planned['marker'] => $this->persistedOrder(
                    (string) $planned['marker'],
                    9921,
                    35,
                    [2, 1],
                    'ROYAL',
                    'LTRA2ACB468009921',
                    'FARDAR',
                ),
            ],
        );

        $this->assertSame(35, $recovered[0]['supplier_id']);
        $this->assertSame([2, 1], $recovered[0]['variant_ids']);
        $this->assertSame('ROYAL', $recovered[0]['courier']);
        $this->assertSame('LTRA2ACB468009921', $recovered[0]['tracking_number']);
        $this->assertNotSame('FARDAR', $recovered[0]['courier']);
        $this->assertNotSame('LTAPI2ACB468009921', $recovered[0]['tracking_number']);
    }

    public function test_stale_binding_courier_is_reconstructed_or_rejected(): void
    {
        $planned = $this->sequence((new LoadTestOrderPlan)->specs('oct2026a'), 9921);
        $stale = [
            '9921' => [
                'supplier_id' => 35,
                'variant_ids' => [2, 1],
                'courier' => 'FARDAR',
                'tracking_number' => 'LTAPI2ACB468009921',
            ],
        ];
        $recovered = $this->bindRecoveredSpecs(
            [$planned],
            $stale,
            [
                $planned['marker'] => $this->persistedOrder(
                    (string) $planned['marker'],
                    9921,
                    35,
                    [2, 1],
                    'ROYAL',
                    'LTRA2ACB468009921',
                    'FARDAR',
                ),
            ],
        );

        $this->assertSame('ROYAL', $recovered[0]['courier']);
        $this->assertSame('LTRA2ACB468009921', $recovered[0]['tracking_number']);
        $this->assertSame(35, $recovered[0]['supplier_id']);
        $this->assertSame([2, 1], $recovered[0]['variant_ids']);

        $inconsistent = $this->persistedOrder(
            (string) $planned['marker'],
            9921,
            35,
            [2, 1],
            'ROYAL',
            'LTRA2ACB468009921',
            'FARDAR',
        );
        $inconsistent->shipment->service->courier_id = 99;

        try {
            $this->bindRecoveredSpecs([$planned], $stale, [$planned['marker'] => $inconsistent]);
            $this->fail('A stale courier binding was kept despite an inconsistent shipment.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('shipment courier is incomplete or inconsistent', $exception->getMessage());
            $this->assertStringContainsString('planned courier', $exception->getMessage());
        }
    }

    public function test_partial_binding_rejects_missing_or_inconsistent_shipment_data(): void
    {
        $planned = $this->sequence((new LoadTestOrderPlan)->specs('oct2026a'), 9921);
        $partial = [
            '9921' => [
                'supplier_id' => 35,
                'variant_ids' => [1],
                'courier' => 'FARDAR',
                'tracking_number' => 'LTAPI2ACB468009921',
            ],
        ];
        $order = new Order;
        $order->id = 9921;
        $order->supplier_id = 35;
        $order->legacy_order_number = $planned['marker'];
        $order->setRelation('items', new Collection([$this->item(9921, 1)]));
        $order->setRelation('shipment', null);

        try {
            $this->bindRecoveredSpecs([$planned], $partial, [$planned['marker'] => $order]);
            $this->fail('A partial binding without a shipment kept the planned courier.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('no matching shipment', $exception->getMessage());
            $this->assertStringContainsString('planned courier', $exception->getMessage());
        }

        $mismatched = $this->persistedOrder(
            (string) $planned['marker'],
            9921,
            35,
            [1],
            'ROYAL',
            '   ',
            'ROYAL',
        );

        try {
            $this->bindRecoveredSpecs([$planned], $partial, [$planned['marker'] => $mismatched]);
            $this->fail('A shipment without a tracking number was repaired from the planned courier.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('no tracking number', $exception->getMessage());
            $this->assertStringContainsString('planned courier', $exception->getMessage());
        }

        $supplierMismatch = $this->persistedOrder(
            (string) $planned['marker'],
            9921,
            35,
            [1],
            'ROYAL',
            'LTRA2ACB468009921',
            'ROYAL',
        );
        $supplierMismatch->shipment->supplier_id = 39;

        try {
            $this->bindRecoveredSpecs([$planned], $partial, [$planned['marker'] => $supplierMismatch]);
            $this->fail('An inconsistent shipment supplier was repaired from the partial binding.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('supplier does not match its shipment', $exception->getMessage());
        }
    }

    public function test_delivered_receipt_rows_use_currency_iso_code(): void
    {
        $captured = null;
        $imports = Mockery::mock(CourierReceiptImportService::class);
        $imports->shouldReceive('uploadAndPreview')->once()->andReturnUsing(
            function ($admin, $service, UploadedFile $file) use (&$captured): array {
                $captured = $file->getContent();

                return [
                    'import' => [
                        'id' => 'currency-observation',
                        'reconciliation' => [
                            'confirmation_blocked_reasons' => ['currency-observation'],
                        ],
                    ],
                ];
            }
        );
        $imports->shouldReceive('confirm')->never();

        $currency = new Currency;
        $currency->iso_code = 'myr';
        $currency->code = 'XXX';
        $market = new Market;
        $market->code = 'my';
        $market->setRelation('currency', $currency);

        $service = new CourierService;
        $service->id = 11;
        $confirmer = new LoadTestReceiptConfirmer(
            new LoadTestCourierCsv,
            new LoadTestClock,
            $imports,
            new MarketBusinessDateResolver,
        );

        try {
            (new ReflectionMethod(LoadTestReceiptConfirmer::class, 'confirmChunk'))->invoke(
                $confirmer,
                'my|ROYAL|2026-10-23',
                0,
                [[
                    'spec' => [
                        'tracking_number' => 'LTRA2ACB468009921',
                        'market' => 'my',
                        'courier' => 'ROYAL',
                        'business_date' => '2026-10-23',
                    ],
                    'order' => new Order,
                ]],
                ['ROYAL' => ['service' => $service]],
                ['my' => $market],
                new User,
            );
            $this->fail('The delivered receipt was confirmed.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('currency-observation', $exception->getMessage());
        }

        $this->assertIsString($captured);
        $parsed = app(RoyalExpressInvoiceParser::class)->parse(
            UploadedFile::fake()->createWithContent('royal.csv', $captured)
        );

        $this->assertSame('LTRA2ACB468009921', $parsed['rows'][0]['tracking_number']);
        $this->assertSame('DELIVERED', $parsed['rows'][0]['report_outcome']);
        $this->assertSame('MYR', $parsed['rows'][0]['remittance_currency']);
        $this->assertNotSame('XXX', $parsed['rows'][0]['remittance_currency']);
    }

    public function test_confirmation_rows_keep_only_the_fields_receipts_consume(): void
    {
        $spec = $this->sequence((new LoadTestOrderPlan)->specs('oct2026a'), 9921);
        $spec['selling_price'] = 1.0;
        $spec['variant_ids'] = [1, 2];
        $generator = app(LoadTestOrdersGenerator::class);
        $confirmation = (new ReflectionMethod(LoadTestOrdersGenerator::class, 'confirmationSpec'))
            ->invoke($generator, $spec);

        $this->assertSame([
            'market' => 'lk',
            'courier' => 'FARDAR',
            'business_date' => (string) $spec['business_date'],
            'tracking_number' => 'LTAPI2ACB468009921',
        ], $confirmation);
        $this->assertArrayNotHasKey('order', ['spec' => $confirmation]);
        $this->assertArrayNotHasKey('status', $confirmation);
        $this->assertArrayNotHasKey('variant_ids', $confirmation);

        $captured = null;
        $imports = Mockery::mock(CourierReceiptImportService::class);
        $imports->shouldReceive('uploadAndPreview')->once()->andReturnUsing(
            function ($admin, $service, UploadedFile $file) use (&$captured): array {
                $captured = $file->getContent();

                return [
                    'import' => [
                        'id' => 'memory-observation',
                        'reconciliation' => ['confirmation_blocked_reasons' => ['memory-observation']],
                    ],
                ];
            }
        );
        $imports->shouldReceive('confirm')->never();

        $currency = new Currency;
        $currency->iso_code = 'lkr';
        $market = new Market;
        $market->code = 'lk';
        $market->setRelation('currency', $currency);
        $service = new CourierService;
        $service->id = 11;
        $confirmer = new LoadTestReceiptConfirmer(
            new LoadTestCourierCsv,
            new LoadTestClock,
            $imports,
            new MarketBusinessDateResolver,
        );

        try {
            (new ReflectionMethod(LoadTestReceiptConfirmer::class, 'confirmChunk'))->invoke(
                $confirmer,
                'lk|FARDAR|'.$confirmation['business_date'],
                0,
                [['spec' => $confirmation]],
                ['FARDAR' => ['service' => $service]],
                ['lk' => $market],
                new User,
            );
            $this->fail('The reduced confirmation row was confirmed.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('memory-observation', $exception->getMessage());
        }

        $this->assertIsString($captured);
        $this->assertStringContainsString('LTAPI2ACB468009921', $captured);
    }

    public function test_manifest_replacement_keeps_a_complete_checkpoint(): void
    {
        $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'feeder-loadtest-'.bin2hex(random_bytes(4));
        mkdir($directory);
        $path = $directory.DIRECTORY_SEPARATOR.'oct2026a.json';
        file_put_contents($path, '{"run_id":"oct2026a","completed":false}'.PHP_EOL);
        $manifest = [
            'run_id' => 'oct2026a',
            'completed' => false,
            'orders' => ['1' => ['order_id' => 10, 'order_number' => 'LT-1', 'status' => 'DISPATCHED']],
        ];

        (new ReflectionMethod(LoadTestOrdersGenerator::class, 'writeManifest'))
            ->invoke(app(LoadTestOrdersGenerator::class), $path, $manifest);

        $encoded = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        $this->assertIsString($encoded);
        $this->assertSame($encoded.PHP_EOL, file_get_contents($path));
        $this->assertFalse(is_file($path.'.tmp'));
        $this->assertFalse(is_file($path.'.bak'));
        $this->removeDirectory($directory);
    }

    public function test_failed_manifest_write_preserves_the_existing_checkpoint(): void
    {
        $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'feeder-loadtest-'.bin2hex(random_bytes(4));
        mkdir($directory);
        $path = $directory.DIRECTORY_SEPARATOR.'oct2026a.json';
        $original = '{"run_id":"oct2026a","completed":false,"orders":{"1":{"order_id":1}}}'.PHP_EOL;
        file_put_contents($path, $original);
        mkdir($path.'.tmp');

        try {
            (new ReflectionMethod(LoadTestOrdersGenerator::class, 'writeManifest'))
                ->invoke(app(LoadTestOrdersGenerator::class), $path, [
                    'run_id' => 'oct2026a',
                    'completed' => false,
                    'orders' => ['2' => ['order_id' => 2]],
                ]);
            $this->fail('A blocked manifest write replaced the checkpoint.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('temporary load-test manifest', $exception->getMessage());
        }

        $this->assertSame($original, file_get_contents($path));
        $this->assertDirectoryExists($path.'.tmp');
        rmdir($path.'.tmp');
        $this->removeDirectory($directory);
    }

    /**
     * @param  list<array<string, mixed>>  $specs
     * @param  array<string, mixed>  $bindings
     * @param  array<string, Order>  $existing
     * @return list<array<string, mixed>>
     */
    private function bindRecoveredSpecs(array $specs, array $bindings, array $existing): array
    {
        $generator = app(LoadTestOrdersGenerator::class);
        $recovered = (new ReflectionMethod(LoadTestOrdersGenerator::class, 'bindRecoveredSpecs'))
            ->invoke($generator, $specs, $bindings, $existing);

        $this->assertIsArray($recovered);

        return $recovered;
    }

    /**
     * @param  list<int>  $variantIds
     */
    private function persistedOrder(
        string $marker,
        int $orderId,
        int $supplierId,
        array $variantIds,
        string $courierCode,
        string $trackingNumber,
        string $serviceCode,
    ): Order {
        $courier = new Courier;
        $courier->id = 7;
        $courier->code = $courierCode;

        $service = new CourierService;
        $service->id = 11;
        $service->courier_id = 7;
        $service->code = $serviceCode;

        $shipment = new Shipment;
        $shipment->id = 3;
        $shipment->order_id = $orderId;
        $shipment->supplier_id = $supplierId;
        $shipment->courier_id = 7;
        $shipment->courier_service_id = 11;
        $shipment->tracking_number = $trackingNumber;
        $shipment->setRelation('courier', $courier);
        $shipment->setRelation('service', $service);

        $items = [];
        foreach ($variantIds as $variantId) {
            $items[] = $this->item($orderId, $variantId);
        }

        $order = new Order;
        $order->id = $orderId;
        $order->supplier_id = $supplierId;
        $order->legacy_order_number = $marker;
        $order->setRelation('items', new Collection($items));
        $order->setRelation('shipment', $shipment);

        return $order;
    }

    private function item(int $orderId, int $variantId): OrderItem
    {
        $item = new OrderItem;
        $item->order_id = $orderId;
        $item->product_variant_id = $variantId;

        return $item;
    }

    /**
     * @param  list<int>  $variantIds
     */
    private function unsavedOrder(string $marker, int $orderId, int $supplierId, array $variantIds): Order
    {
        $items = [];
        foreach ($variantIds as $variantId) {
            $items[] = $this->item($orderId, $variantId);
        }

        $order = new Order;
        $order->id = $orderId;
        $order->supplier_id = $supplierId;
        $order->legacy_order_number = $marker;
        $order->setRelation('items', new Collection($items));
        $order->setRelation('shipment', null);
        $order->syncOriginal();

        return $order;
    }

    /**
     * @param  list<int>  $variantIds
     */
    private function assertOrderUntouched(Order $order, int $supplierId, array $variantIds): void
    {
        $this->assertFalse($order->isDirty());
        $this->assertFalse($order->exists);
        $this->assertSame($supplierId, (int) $order->supplier_id);
        $this->assertSame(
            $variantIds,
            $order->items->map(fn (OrderItem $item): int => (int) $item->product_variant_id)->all(),
        );
    }

    /**
     * @param  callable(array<string, mixed>): bool  $predicate
     * @return array<string, mixed>
     */
    private function specWhere(string $runId, callable $predicate): array
    {
        foreach ((new LoadTestOrderPlan)->specs($runId) as $spec) {
            if ($predicate($spec)) {
                return $spec;
            }
        }

        $this->fail('No matching load-test spec was found.');
    }

    /**
     * @param  list<array<string, mixed>>  $specs
     * @return array<string, mixed>
     */
    private function sequence(array $specs, int $sequence): array
    {
        foreach ($specs as $spec) {
            if ((int) $spec['sequence'] === $sequence) {
                return $spec;
            }
        }

        $this->fail('Sequence '.$sequence.' was not in the load-test plan.');
    }

    /**
     * @param  array<string, mixed>  $manifest
     */
    private function manifestDirectory(array $manifest): string
    {
        $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'feeder-loadtest-'.bin2hex(random_bytes(4));
        mkdir($directory);
        $encoded = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        $this->assertIsString($encoded);
        file_put_contents($directory.DIRECTORY_SEPARATOR.'oct2026a.json', $encoded.PHP_EOL);

        return $directory;
    }

    private function removeDirectory(string $directory): void
    {
        $path = $directory.DIRECTORY_SEPARATOR.'oct2026a.json';
        if (is_file($path)) {
            unlink($path);
        }
        if (is_dir($directory)) {
            rmdir($directory);
        }
    }
}

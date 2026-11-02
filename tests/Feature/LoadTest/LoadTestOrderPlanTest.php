<?php

namespace Tests\Feature\LoadTest;

use App\Console\Commands\GenerateLoadTestOrdersCommand;
use App\Services\LoadTest\LoadTestClock;
use App\Services\LoadTest\LoadTestCourierCsv;
use App\Services\LoadTest\LoadTestEnvironmentGuard;
use App\Services\LoadTest\LoadTestOrderPlan;
use App\Services\LoadTest\LoadTestStockLedger;
use Carbon\Carbon;
use Feeder\Core\Services\Courier\ReceiptImport\RoyalExpressInvoiceParser;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

/**
 * Isolated checks for the load-test plan.
 *
 * These tests do not connect to the shared dropshipping database.
 */
class LoadTestOrderPlanTest extends TestCase
{
    public function test_plan_matches_the_requested_distribution_and_dates(): void
    {
        $plan = new LoadTestOrderPlan;
        $specs = $plan->specs('oct2026a');
        $summary = $plan->summary($specs);

        $this->assertSame(10000, $summary['orders']);
        $this->assertSame([
            '1ST_ATTEMPT' => 200,
            '2ND_ATTEMPT' => 120,
            '3RD_ATTEMPT' => 80,
            'CANCELLED' => 500,
            'CONFIRMED' => 250,
            'DELIVERED' => 6400,
            'DISPATCHED' => 950,
            'HOLD' => 150,
            'PACKING' => 150,
            'PENDING' => 700,
            'PRINT' => 150,
            'PRINTED' => 150,
            'RETURNED' => 200,
        ], $summary['by_status']);

        foreach (['lk', 'my'] as $market) {
            foreach (['2026-08', '2026-09', '2026-10'] as $month) {
                $this->assertGreaterThan(0, $summary['by_month'][$market][$month]);
            }
        }

        $protected = array_filter(
            $specs,
            fn (array $spec): bool => $spec['market'] === 'lk'
                && $spec['business_date'] === '2026-10-14'
                && in_array($spec['status'], ['DELIVERED', 'RETURNED'], true)
        );
        $this->assertSame([], array_values($protected));

        $myCouriers = array_unique(array_filter(array_map(
            fn (array $spec): ?string => $spec['market'] === 'my' ? $spec['courier'] : null,
            $specs
        )));
        $this->assertSame(['ROYAL'], array_values($myCouriers));
    }

    public function test_sequence_9921_is_the_first_fardar_cancellation_after_print(): void
    {
        $plan = new LoadTestOrderPlan;
        $specs = $plan->specs('oct2026a');
        $spec = null;
        foreach ($specs as $row) {
            if ((int) $row['sequence'] === 9921) {
                $spec = $row;
                break;
            }
        }

        $this->assertNotNull($spec);
        $this->assertSame('CANCELLED', $spec['status']);
        $this->assertSame('PRINTED', $spec['cancel_from']);
        $this->assertSame('lk', $spec['market']);
        $this->assertSame('2026-08', $spec['month']);
        $this->assertSame('cod', $spec['payment']);
        $this->assertSame(1, $spec['quantity']);
        $this->assertSame(1, $spec['lines']);
        $this->assertSame('FARDAR', $spec['courier']);
        $this->assertSame('LTAPI2ACB468009921', $spec['tracking_number']);
        $this->assertTrue($plan->consumesStock($spec));
        $this->assertTrue($plan->needsBooking($spec));
    }

    public function test_retarget_keeps_the_tracking_suffix_when_the_prefix_length_changes(): void
    {
        $plan = new LoadTestOrderPlan;
        $retargeted = $plan->retargetCourier([
            'courier' => 'FARDAR',
            'tracking_number' => 'LTAPI2ACB468009921',
        ], 'ROYAL');

        $this->assertSame('ROYAL', $retargeted['courier']);
        $this->assertSame('LTRA2ACB468009921', $retargeted['tracking_number']);
    }

    public function test_same_run_id_is_stable_and_another_run_id_changes_tracking(): void
    {
        $plan = new LoadTestOrderPlan;
        $first = $plan->specs('oct2026a');
        $second = $plan->specs('oct2026a');
        $other = $plan->specs('oct2026b');

        $this->assertSame($first[0]['marker'], $second[0]['marker']);
        $this->assertSame($first[0]['tracking_number'], $second[0]['tracking_number']);
        $this->assertNotSame($first[0]['marker'], $other[0]['marker']);
        $this->assertNotSame($first[0]['tracking_number'], $other[0]['tracking_number']);
    }

    public function test_historical_steps_keep_delivery_confirmation_separate(): void
    {
        $plan = new LoadTestOrderPlan;
        $specs = $plan->specs('oct2026a');
        $byStatus = [];
        foreach ($specs as $spec) {
            $byStatus[$spec['status']] ??= $spec;
        }

        $pendingCancel = null;
        foreach ($specs as $spec) {
            if ($spec['status'] === 'CANCELLED' && $spec['cancel_from'] === 'PENDING') {
                $pendingCancel = $spec;
                break;
            }
        }

        $this->assertSame([], $plan->stepsFor($byStatus['PENDING']));
        $this->assertSame(['book_confirm', 'print', 'printed', 'packing', 'dispatch'], $plan->stepsFor($byStatus['DELIVERED']));
        $this->assertSame(['book_confirm', 'print', 'printed', 'packing', 'dispatch', 'return'], $plan->stepsFor($byStatus['RETURNED']));
        $bankApproved = null;
        $bankPending = null;
        foreach ($specs as $spec) {
            if ($bankApproved === null && $spec['payment'] === 'bank_approved') {
                $bankApproved = $spec;
            }
            if ($bankPending === null && $spec['payment'] === 'bank_pending') {
                $bankPending = $spec;
            }
        }

        $this->assertSame(
            ['bank_submit', 'bank_approve', 'print', 'printed', 'packing', 'dispatch'],
            $plan->stepsFor($bankApproved)
        );
        $this->assertSame(['bank_submit'], $plan->stepsFor($bankPending));
        $this->assertSame(['cancel'], $plan->stepsFor($pendingCancel));
    }

    public function test_clock_restores_the_previous_instant_after_failure(): void
    {
        $previous = Carbon::parse('2026-01-01 00:00:00', 'UTC');
        Carbon::setTestNow($previous);

        try {
            (new LoadTestClock)->at('Asia/Colombo', '2026-08-02', '09:00:00', function (): void {
                throw new RuntimeException('stop');
            });
            $this->fail('The clock callback was expected to throw.');
        } catch (RuntimeException $exception) {
            $this->assertSame('stop', $exception->getMessage());
        }

        $this->assertTrue($previous->equalTo(Carbon::getTestNow()));
        Carbon::setTestNow();
    }

    public function test_stock_ledger_refuses_to_oversell_and_ignores_non_consuming_orders(): void
    {
        $ledger = new LoadTestStockLedger([10 => 1]);
        $this->assertTrue($ledger->accepts(10, 1, false));
        $ledger->take(10, 1, false);
        $this->assertTrue($ledger->accepts(10, 1, true));
        $ledger->take(10, 1, true);
        $this->assertFalse($ledger->accepts(10, 1, true));

        $this->expectException(RuntimeException::class);
        $ledger->take(10, 1, true);
    }

    public function test_environment_guard_refuses_before_opening_a_connection(): void
    {
        $guard = new LoadTestEnvironmentGuard;

        try {
            $guard->assertCanExecute('other');
            $this->fail('A non-target database flag was accepted.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('--database=dropshipping', $exception->getMessage());
        }

        try {
            $guard->assertCanExecute('dropshipping');
            $this->fail('The testing environment was accepted for writes.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('APP_ENV', $exception->getMessage());
        }
    }

    public function test_command_refuses_to_write_without_confirmation(): void
    {
        $exit = Artisan::call('loadtest:generate-orders', [
            '--execute' => true,
            '--run-id' => 'oct2026a',
            '--database' => 'dropshipping',
        ]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('--confirm-test-data', Artisan::output());
    }

    public function test_command_raises_only_a_low_cli_memory_limit_to_512m(): void
    {
        $previous = ini_get('memory_limit');
        $this->assertIsString($previous);
        $command = new GenerateLoadTestOrdersCommand;
        $raise = new ReflectionMethod(GenerateLoadTestOrdersCommand::class, 'raiseCommandMemoryLimit');

        try {
            ini_set('memory_limit', '128M');
            $raise->invoke($command);
            $this->assertSame('512M', ini_get('memory_limit'));

            ini_set('memory_limit', '-1');
            $raise->invoke($command);
            $this->assertSame('-1', ini_get('memory_limit'));

            ini_set('memory_limit', '1G');
            $raise->invoke($command);
            $this->assertSame('1G', ini_get('memory_limit'));
        } finally {
            ini_set('memory_limit', $previous);
        }
    }

    public function test_royal_delivery_csv_keeps_remittance_columns_and_skips_failed_rows(): void
    {
        $csv = (new LoadTestCourierCsv)->render('ROYAL', [
            [
                'tracking' => 'LTRAEXAMPLE00001',
                'business_date' => '2026-08-01',
                'currency' => 'LKR',
                'gross' => '100.00',
                'charge' => '10.00',
                'delivered' => true,
            ],
            [
                'tracking' => 'LTRAEXAMPLE00002',
                'business_date' => '2026-08-01',
                'currency' => 'LKR',
                'gross' => '100.00',
                'charge' => '10.00',
                'delivered' => false,
            ],
        ]);

        $parsed = app(RoyalExpressInvoiceParser::class)->parse(
            UploadedFile::fake()->createWithContent('royal.csv', $csv)
        );

        $this->assertTrue($parsed['rows'][0]['eligible_for_matching']);
        $this->assertSame('DELIVERED', $parsed['rows'][0]['report_outcome']);
        $this->assertSame('2026-08-01', $parsed['rows'][0]['remittance_business_date']);
        $this->assertSame('100.00', $parsed['rows'][0]['remittance_gross']);
        $this->assertTrue($parsed['rows'][1]['eligible_for_matching']);
        $this->assertSame('RETURNED', $parsed['rows'][1]['report_outcome']);
        $this->assertFalse($parsed['rows'][1]['status_ambiguous']);
        $this->assertFalse($parsed['file_has_cod_amounts']);
    }
}

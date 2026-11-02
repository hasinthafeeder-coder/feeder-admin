<?php

namespace App\Console\Commands;

use App\Services\Payment\CourierPaymentUpdateTestDataGenerator;
use Illuminate\Console\Command;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Local/testing-only helper: seed DISPATCHED COURIERTEST orders + matching invoices
 * for Admin Courier Payment Update preview exercises.
 */
class GenerateCourierPaymentUpdateTestDataCommand extends Command
{
    protected $signature = 'courier-payment:generate-local-test-data
                            {--per-courier=75 : Unique DISPATCHED test orders (and invoice waybills) per courier}
                            {--output-dir=storage/app/testing/courier-update : Directory for invoice files + manifest}
                            {--confirm-local-test-data : Required explicit opt-in for local/testing databases only}';

    protected $description = 'Generate local-only COURIERTEST orders/shipments and native courier invoices for Courier Payment Update preview';

    public function handle(CourierPaymentUpdateTestDataGenerator $generator): int
    {
        if (! $this->option('confirm-local-test-data')) {
            $this->error('Refusing to run: pass --confirm-local-test-data to opt in.');
            $this->line('This command writes identifiable COURIERTEST fixture rows to the configured database.');

            return self::FAILURE;
        }

        try {
            $generator->assertSafeToRun();
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $env = (string) config('app.env');
        $database = (string) config('database.connections.'.config('database.default').'.database');
        $host = (string) config('database.connections.'.config('database.default').'.host');

        $this->warn('Active environment: '.$env);
        $this->warn('Database connection: '.config('database.default').' @ '.$host.' / '.$database);
        $this->line('Marker: '.CourierPaymentUpdateTestDataGenerator::MARKER);
        $this->newLine();

        $perCourier = (int) $this->option('per-courier');
        $outputDir = (string) $this->option('output-dir');

        try {
            $result = $generator->generate($perCourier, $outputDir);
        } catch (InvalidArgumentException|RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } catch (Throwable $e) {
            $this->error('Failed to generate courier payment test data: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info('Courier Payment Update local test data ready.');
        $this->line('Orders created this run: '.$result['orders_created']);
        $this->line('Orders reused (repeat-safe): '.$result['orders_reused']);
        $this->newLine();

        foreach ($result['couriers'] as $code => $courier) {
            $this->line(sprintf(
                '%s — orders: %d | invoice rows (incl. edge cases): %d | delivered rows: %d | skipped non-delivered: %d',
                $code,
                $courier['orders'],
                $courier['invoice_rows'],
                $courier['delivered_rows'],
                $courier['non_delivered_rows'],
            ));
            $this->line('  Invoice: '.$courier['invoice_path']);
        }

        $this->newLine();
        $this->line('Manifest: '.$result['manifest_path']);
        $this->line('Validation report: '.$result['validation_path']);

        $validation = $result['validation'];
        if (($validation['ok'] ?? false) === true) {
            $this->info('Validation: PASS');
        } else {
            $this->error('Validation: FAIL');
            foreach ($validation['failures'] ?? [] as $failure) {
                $this->line('  - '.$failure);
            }

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}

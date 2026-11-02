<?php

namespace App\Console\Commands;

use App\Services\Settlement\SettlementDispatchedTestOrdersGenerator;
use Illuminate\Console\Command;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Local/testing-only: create DISPATCHED settlement-test orders via the real
 * order workflow and emit three native courier invoice files for Admin upload.
 */
class GenerateSettlementDispatchedTestOrdersCommand extends Command
{
    protected $signature = 'settlement:generate-dispatched-test-orders
                            {--count=1000 : Number of new DISPATCHED test orders to create}
                            {--reseller-phone=0799000001 : Existing reseller owner phone}
                            {--supplier-phone=0770000005 : Existing supplier owner phone}
                            {--run-id= : Unique test-run identifier (auto-generated when omitted)}
                            {--output-dir=storage/app/testing/settlement-dispatched-orders : Invoice + manifest directory}
                            {--confirm-test-data : Required explicit opt-in for safe local/testing databases only}';

    protected $description = 'Generate local settlement-test DISPATCHED orders (workflow path, no live courier APIs) and three native courier invoice files';

    public function handle(SettlementDispatchedTestOrdersGenerator $generator): int
    {
        if (! $this->option('confirm-test-data')) {
            $this->error('Refusing to run: pass --confirm-test-data to opt in.');
            $this->line('This command creates identifiable SETTLETEST orders through the domain workflow.');

            return self::FAILURE;
        }

        try {
            $generator->assertSafeToRun();
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $env = (string) config('app.env');
        $connection = (string) config('database.default');
        $database = (string) config("database.connections.{$connection}.database");
        $host = (string) config("database.connections.{$connection}.host");

        $this->warn('Active environment: '.$env);
        $this->warn('Database connection: '.$connection.' @ '.$host.' / '.$database);
        $this->line('Marker: '.SettlementDispatchedTestOrdersGenerator::MARKER);
        $this->newLine();

        $count = (int) $this->option('count');
        $runId = trim((string) $this->option('run-id'));
        $outputDir = (string) $this->option('output-dir');

        try {
            $result = $generator->generate(
                count: $count,
                resellerPhone: (string) $this->option('reseller-phone'),
                supplierPhone: (string) $this->option('supplier-phone'),
                outputDir: $outputDir,
                runId: $runId !== '' ? $runId : null,
            );
        } catch (InvalidArgumentException|RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } catch (Throwable $e) {
            $this->error('Failed to generate settlement dispatched test orders: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info('Settlement DISPATCHED test data ready.');
        $this->line('Run id: '.$result['run_id']);
        $this->line('Orders created: '.$result['orders_created']);
        $this->line('Orders failed: '.$result['orders_failed']);
        $this->newLine();

        $this->line('By reseller phone: '.json_encode($result['counts']['by_reseller_phone']));
        $this->line('By supplier phone: '.json_encode($result['counts']['by_supplier_phone']));
        $this->line('By courier: '.json_encode($result['counts']['by_courier']));
        $this->newLine();

        foreach ($result['couriers'] as $code => $courier) {
            $this->line(sprintf(
                '%s — rows: %d | order_total: %s | invoice: %s',
                $code,
                $courier['row_count'],
                $courier['order_amount_total'],
                $courier['invoice_path'],
            ));
        }

        $this->newLine();
        $this->line('Manifest: '.$result['manifest_path']);
        $this->line('Validation report: '.$result['validation_path']);
        $this->line('Output directory: '.$result['output_dir']);

        $validation = $result['validation'];
        if (($validation['ok'] ?? false) === true) {
            $this->info('Validation: PASS');

            return self::SUCCESS;
        }

        $this->error('Validation: FAIL');
        foreach ($validation['failures'] ?? [] as $failure) {
            $this->line('  - '.$failure);
        }

        return self::FAILURE;
    }
}

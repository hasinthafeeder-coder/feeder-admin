<?php

namespace App\Console\Commands;

use App\Services\Settlement\SettlementDispatchedTestOrdersGenerator;
use Illuminate\Console\Command;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Local/testing-only: rewrite SETTLETEST courier invoice files from persisted
 * order COD and delivery-charge amounts. Does not create or mutate orders.
 */
class RegenerateSettlementDispatchedTestInvoicesCommand extends Command
{
    protected $signature = 'settlement:regenerate-dispatched-test-invoices
                            {--run-id=run-20261014-111351 : Existing SETTLETEST run id}
                            {--output-dir=storage/app/testing/settlement-dispatched-orders : Invoice directory}
                            {--confirm-regenerate : Required explicit opt-in}';

    protected $description = 'Rewrite SETTLETEST courier invoice files from existing DISPATCHED orders (COD + delivery charge; no DB writes)';

    public function handle(SettlementDispatchedTestOrdersGenerator $generator): int
    {
        if (! $this->option('confirm-regenerate')) {
            $this->error('Refusing to run: pass --confirm-regenerate to opt in.');
            $this->line('This command only rewrites invoice files; it does not create or update orders.');

            return self::FAILURE;
        }

        $env = (string) config('app.env');
        $connection = (string) config('database.default');
        $database = (string) config("database.connections.{$connection}.database");
        $host = (string) config("database.connections.{$connection}.host");

        $this->warn('Active environment: '.$env);
        $this->warn('Database connection (read-only use): '.$connection.' @ '.$host.' / '.$database);
        $this->line('Marker: '.SettlementDispatchedTestOrdersGenerator::MARKER);
        $this->newLine();

        try {
            $result = $generator->regenerateInvoicesForExistingRun(
                runId: (string) $this->option('run-id'),
                outputDir: (string) $this->option('output-dir'),
            );
        } catch (InvalidArgumentException|RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } catch (Throwable $e) {
            $this->error('Invoice regeneration failed: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info('Settlement DISPATCHED test invoices regenerated.');
        $this->line('Run id: '.$result['run_id']);
        $this->line('Marker: '.$result['marker']);
        $this->line('Output directory: '.$result['output_dir']);
        $this->newLine();

        foreach ($result['couriers'] as $code => $courier) {
            $this->line(sprintf(
                '%s — rows: %d | COD total: %s | delivery total: %s | in-place: %s | file: %s',
                $code,
                $courier['row_count'],
                $courier['order_amount_total'],
                $courier['delivery_charge_total'],
                $courier['rewritten_in_place'] ? 'yes' : 'no',
                $courier['invoice_path'],
            ));
        }

        $this->newLine();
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

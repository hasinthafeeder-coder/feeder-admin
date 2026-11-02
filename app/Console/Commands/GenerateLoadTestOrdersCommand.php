<?php

namespace App\Console\Commands;

use App\Services\LoadTest\LoadTestOrdersGenerator;
use Illuminate\Console\Command;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Local development load-test orders.
 *
 * Writes nothing unless --execute, --confirm-test-data, --run-id, and
 * --database=dropshipping are present and the environment guard accepts
 * the live connection. This command does not generate settlement batches.
 */
class GenerateLoadTestOrdersCommand extends Command
{
    protected $signature = 'loadtest:generate-orders
                            {--run-id= : Required when --execute is used}
                            {--output-dir=storage/app/testing/loadtest : Manifest directory}
                            {--execute : Write the planned orders and receipts}
                            {--confirm-test-data : Required with --execute}
                            {--database= : Required with --execute; must be dropshipping}';

    protected $description = 'Preview or create 10,000 relational LOADTEST orders for local development';

    public function handle(LoadTestOrdersGenerator $generator): int
    {
        try {
            $this->raiseCommandMemoryLimit();
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $runId = trim((string) $this->option('run-id'));

        if (! $this->option('execute')) {
            try {
                $preview = $generator->preview(
                    $runId !== '' ? $runId : null,
                    (string) $this->option('output-dir'),
                );
            } catch (InvalidArgumentException|RuntimeException $exception) {
                $this->error($exception->getMessage());

                return self::FAILURE;
            }

            $this->warn('Dry run. No orders, users, receipts, or files were written.');
            $this->line('Orders: '.$preview['orders']['orders']);
            $this->line('By status: '.json_encode($preview['orders']['by_status']));
            $this->line('By market: '.json_encode($preview['orders']['by_market']));
            $this->line('By month: '.json_encode($preview['orders']['by_month']));
            $this->line('Stock units: '.json_encode($preview['orders']['stock_units']));
            $this->line('Courier retargets: '.$preview['courier_retargets']);
            $this->line('Database: '.json_encode($preview['database']));
            $this->line('Protected supplier batch: '.$preview['protected']['batch_id'].' '.$preview['protected']['payment_status'].' lines '.$preview['protected']['line_count']);
            if ($preview['run_id'] !== null) {
                $this->line('Existing markers for '.$preview['run_id'].': '.$preview['existing_markers']);
            }
            $this->info('Pass --execute --confirm-test-data --database=dropshipping --run-id= to write this plan.');

            return self::SUCCESS;
        }

        if (! $this->option('confirm-test-data') || trim((string) $this->option('database')) === '' || $runId === '') {
            $this->error('Refusing to write. Pass --execute, --confirm-test-data, --database=dropshipping, and --run-id.');

            return self::FAILURE;
        }

        try {
            $manifest = $generator->execute($runId, (string) $this->option('output-dir'), trim((string) $this->option('database')));
        } catch (InvalidArgumentException|RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        } catch (Throwable $exception) {
            $this->error('Load-test generation failed: '.$exception->getMessage());

            return self::FAILURE;
        }

        $validation = $manifest['validation'] ?? [];
        $this->info('Load-test orders written for '.$manifest['run_id'].'.');
        $this->line('Orders: '.($validation['orders'] ?? 0));
        $this->line('By status: '.json_encode($validation['by_status'] ?? []));
        $this->line('By market and month: '.json_encode($validation['by_market_month'] ?? []));
        $this->line('Remittance applications: '.($validation['remittance_applications'] ?? 0));
        $this->line('Earning obligations: '.($validation['earning_obligations'] ?? 0));

        return self::SUCCESS;
    }

    /**
     * Raises a low CLI memory ceiling for this command only.
     * An unlimited or already sufficient limit is left unchanged.
     */
    private function raiseCommandMemoryLimit(): void
    {
        if (! in_array(PHP_SAPI, ['cli', 'phpdbg'], true)) {
            return;
        }

        $current = ini_get('memory_limit');
        if (! is_string($current) || trim($current) === '' || trim($current) === '-1') {
            return;
        }

        if ($this->memoryLimitInBytes($current) >= 512 * 1024 * 1024) {
            return;
        }

        if (ini_set('memory_limit', '512M') === false) {
            throw new RuntimeException('Unable to raise the load-test command memory limit to 512M.');
        }
    }

    private function memoryLimitInBytes(string $limit): int
    {
        $limit = trim($limit);
        if ($limit === '-1') {
            return PHP_INT_MAX;
        }

        $unit = strtoupper(substr($limit, -1));
        $number = $limit;
        $multiplier = 1;
        if (in_array($unit, ['G', 'M', 'K'], true)) {
            $number = substr($limit, 0, -1);
            $multiplier = match ($unit) {
                'G' => 1024 * 1024 * 1024,
                'M' => 1024 * 1024,
                'K' => 1024,
            };
        }

        return (int) $number * $multiplier;
    }
}

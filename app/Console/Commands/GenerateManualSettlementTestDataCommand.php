<?php

namespace App\Console\Commands;

use App\Services\Settlement\ManualSettlement\ManualSettlementTestDataGenerator;
use Illuminate\Console\Command;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Local-only manual settlement fixtures.
 *
 * Writes nothing unless --execute, --confirm-test-data, and --database=dropshipping
 * are all present and the environment guard accepts the live connection.
 */
class GenerateManualSettlementTestDataCommand extends Command
{
    protected $signature = 'settlement:generate-manual-test-data
                            {--scenario=default : default, or own-order-target for the separate 1,000-order case}
                            {--run-id= : Required when --execute is used}
                            {--output-dir=storage/app/testing/manual-settlement : Manifest and courier-file directory}
                            {--execute : Write orders and courier files}
                            {--confirm-test-data : Required with --execute}
                            {--database= : Required with --execute; must be dropshipping}';

    protected $description = 'Preview or create manual settlement test orders, courier files, and a run manifest';

    public function handle(ManualSettlementTestDataGenerator $generator): int
    {
        $scenario = (string) $this->option('scenario');
        $runId = trim((string) $this->option('run-id'));

        if (! $this->option('execute')) {
            try {
                $preview = $generator->preview($scenario, $runId !== '' ? $runId : null);
            } catch (InvalidArgumentException|RuntimeException $exception) {
                $this->error($exception->getMessage());

                return self::FAILURE;
            }

            $this->warn('Dry run. No orders, files, payments, or imports were written.');
            $this->line('Scenario: '.$preview['scenario']);
            $this->line('Orders: '.$preview['order_count']);
            $this->line('By market: '.json_encode($preview['by_market']));
            $this->line('By currency: '.json_encode($preview['by_currency']));
            $this->line('By outcome: '.json_encode($preview['by_outcome']));
            $this->line('Database: '.json_encode($preview['database']));
            foreach ($preview['limitations'] as $limitation) {
                $this->line('- '.$limitation);
            }

            $failures = $preview['collision_check']['failures'] ?? [];
            if ($failures !== []) {
                $this->error('This run id collides with existing data.');
                foreach ($failures as $failure) {
                    $this->line('- '.$failure);
                }

                return self::FAILURE;
            }

            $this->info('Pass --execute --confirm-test-data --database=dropshipping to write this preview.');

            return self::SUCCESS;
        }

        if (! $this->option('confirm-test-data') || trim((string) $this->option('database')) === '') {
            $this->error('Refusing to write. Pass --execute, --confirm-test-data, and --database=dropshipping.');

            return self::FAILURE;
        }

        if ($runId === '') {
            $this->error('Refusing to write. Pass --run-id.');

            return self::FAILURE;
        }

        try {
            $manifest = $generator->execute(
                $scenario,
                $runId,
                (string) $this->option('output-dir'),
                trim((string) $this->option('database')),
            );
        } catch (InvalidArgumentException|RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        } catch (Throwable $exception) {
            $this->error('Manual settlement generation failed: '.$exception->getMessage());

            return self::FAILURE;
        }

        $this->info('Manual settlement test data written.');
        $this->line('Run id: '.$manifest['run_id']);
        $this->line('Orders: '.count($manifest['orders']));
        foreach ($manifest['files'] as $file) {
            $this->line($file['role'].' '.$file['courier'].' '.$file['csv_path']);
        }

        return self::SUCCESS;
    }
}

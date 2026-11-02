<?php

namespace App\Console\Commands;

use App\Services\Settlement\ManualSettlement\ManualSettlementTestDataCleaner;
use Illuminate\Console\Command;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Deletes one manual settlement run from its manifest.
 *
 * Dry-run is the default. Deletion requires the same local dropshipping opt-in
 * as generation and stops when any listed row is protected.
 */
class CleanupManualSettlementTestDataCommand extends Command
{
    protected $signature = 'settlement:cleanup-manual-test-data
                            {--run-id= : Run id recorded in the manifest}
                            {--manifest= : Absolute or project-relative manifest.json path}
                            {--execute : Delete the manifest rows}
                            {--confirm-test-data : Required with --execute}
                            {--database= : Required with --execute; must be dropshipping}';

    protected $description = 'Preview or delete a manual settlement test run using its manifest and run marker';

    public function handle(ManualSettlementTestDataCleaner $cleaner): int
    {
        $runId = trim((string) $this->option('run-id'));
        $manifest = trim((string) $this->option('manifest'));
        if ($runId === '' || $manifest === '') {
            $this->error('Pass --run-id and --manifest. Nothing was deleted.');

            return self::FAILURE;
        }

        if (! str_starts_with($manifest, DIRECTORY_SEPARATOR) && preg_match('/^[A-Za-z]:[\\\\\\/]/', $manifest) !== 1) {
            $manifest = base_path($manifest);
        }

        if (! $this->option('execute')) {
            try {
                $plan = $cleaner->inspect($manifest, $runId);
            } catch (InvalidArgumentException|RuntimeException $exception) {
                $this->error($exception->getMessage());

                return self::FAILURE;
            }

            $this->warn('Dry run. No rows were deleted.');
            $this->reportPlan($plan);

            return $plan['blocked'] ? self::FAILURE : self::SUCCESS;
        }

        if (! $this->option('confirm-test-data') || trim((string) $this->option('database')) === '') {
            $this->error('Refusing to delete. Pass --execute, --confirm-test-data, and --database=dropshipping.');

            return self::FAILURE;
        }

        try {
            $plan = $cleaner->execute($manifest, $runId, trim((string) $this->option('database')));
        } catch (InvalidArgumentException|RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        } catch (Throwable $exception) {
            $this->error('Manual settlement cleanup failed: '.$exception->getMessage());

            return self::FAILURE;
        }

        $this->info('Deleted manifest rows for '.$plan['run_id'].'.');
        $this->line('Orders deleted: '.count($plan['deletable_order_ids']));

        return self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $plan
     */
    private function reportPlan(array $plan): void
    {
        $this->line('Run id: '.$plan['run_id']);
        $this->line('Deletable orders: '.count($plan['deletable_order_ids']));
        $this->line('Deletable users: '.count($plan['would_delete_users']));
        $this->line('Deletable products: '.count($plan['would_delete_products']));

        foreach ($plan['protections'] as $protection) {
            $this->error(($protection['record'] ?? 'record').' '.($protection['id'] ?? '').': '.($protection['reason'] ?? ''));
        }

        foreach ($plan['skipped'] as $skipped) {
            $this->line('Skipped '.($skipped['record'] ?? 'record').' '.($skipped['id'] ?? '').': '.($skipped['reason'] ?? ''));
        }
    }
}

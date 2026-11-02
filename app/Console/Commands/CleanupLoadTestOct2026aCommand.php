<?php

namespace App\Console\Commands;

use App\Services\LoadTest\LoadTestOct2026aDataCleaner;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

/**
 * Preview or delete the audited LOADTEST:oct2026a dataset only.
 *
 * Dry-run is the default. Deletion requires --execute, --confirm-test-data,
 * and --database=dropshipping after the environment guard accepts the live
 * local dropshipping connection.
 */
class CleanupLoadTestOct2026aCommand extends Command
{
    protected $signature = 'loadtest:cleanup-oct2026a
                            {--execute : Delete validated LOADTEST:oct2026a rows}
                            {--confirm-test-data : Required with --execute}
                            {--database= : Required with --execute; must be dropshipping}';

    protected $description = 'Preview or delete the audited LOADTEST:oct2026a dataset with local dropshipping guards';

    public function handle(LoadTestOct2026aDataCleaner $cleaner): int
    {
        if (! $this->option('execute')) {
            try {
                $plan = $cleaner->inspect();
            } catch (RuntimeException $exception) {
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
            $plan = $cleaner->execute(trim((string) $this->option('database')));
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        } catch (Throwable $exception) {
            $this->error('LOADTEST:oct2026a cleanup failed: '.$exception->getMessage());

            return self::FAILURE;
        }

        $this->info('Deleted validated LOADTEST:oct2026a rows.');
        $this->line('Orders deleted: '.($plan['counts']['orders'] ?? 0));

        return self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $plan
     */
    private function reportPlan(array $plan): void
    {
        $this->line('Run id: '.$plan['run_id']);
        $this->line('Marker prefix: '.$plan['marker_prefix']);
        $this->line('Blocked: '.($plan['blocked'] ? 'yes' : 'no'));
        $this->line('');
        $this->line('Per-table counts (would delete):');

        foreach ($plan['counts'] as $table => $count) {
            $this->line('  '.$table.': '.$count);
        }

        $this->line('');
        $this->line('Exclusions:');
        foreach ($plan['exclusions'] as $exclusion) {
            $suffix = isset($exclusion['id']) && $exclusion['id'] !== null ? ' '.$exclusion['id'] : '';
            $this->line('  '.$exclusion['record'].$suffix.': '.$exclusion['reason']);
        }

        if ($plan['protections'] !== []) {
            $this->line('');
            $this->line('Protections / blockers:');
            foreach ($plan['protections'] as $protection) {
                $suffix = isset($protection['id']) && $protection['id'] !== null ? ' '.$protection['id'] : '';
                $this->error(($protection['record'] ?? 'record').$suffix.': '.($protection['reason'] ?? ''));
            }
        }

        if (! $plan['blocked']) {
            $this->line('');
            $this->info('Pass --execute --confirm-test-data --database=dropshipping to delete these rows.');
        }
    }
}

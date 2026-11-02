<?php

namespace App\Console\Commands;

use App\Services\Finance\CourierRemittanceApplicationRecoveryService;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

/**
 * Rebuilds missing courier remittance applications from confirmed import rows.
 *
 * Dry-run is the default. Ordinary execute refuses the shared dropshipping database.
 * The only shared-database write path is the import-999 one-time authorization phrase.
 */
class RecoverCourierRemittanceApplicationsCommand extends Command
{
    protected $signature = 'finance:recover-courier-remittance-applications
                            {--import-id= : Limit recovery to one confirmed courier receipt import}
                            {--execute : Insert validated missing applications}
                            {--confirm-recovery : Required with --execute}
                            {--authorize-one-time-import-999= : Exact phrase required to write import 999 on dropshipping}';

    protected $description = 'Dry-run or rebuild missing courier_remittance_applications from applied import rows';

    public function handle(CourierRemittanceApplicationRecoveryService $recovery): int
    {
        $importIdOption = trim((string) $this->option('import-id'));
        $importId = null;
        if ($importIdOption !== '') {
            if (! ctype_digit($importIdOption) || (int) $importIdOption <= 0) {
                $this->error('Pass a positive integer --import-id, or omit it.');

                return self::FAILURE;
            }
            $importId = (int) $importIdOption;
        }

        $authorization = trim((string) $this->option('authorize-one-time-import-999'));
        $authorization = $authorization === '' ? null : $authorization;

        try {
            if (! $this->option('execute')) {
                $plan = $recovery->plan($importId);
                $this->warn('Dry run. No remittance applications were written.');
                $this->report($plan, 'Pre-execution dry-run');

                return $plan['blocked_count'] > 0 ? self::FAILURE : self::SUCCESS;
            }

            if (! $this->option('confirm-recovery')) {
                $this->error('Refusing to write. Pass --execute and --confirm-recovery together.');

                return self::FAILURE;
            }

            if ($recovery->isSharedDatabase() && $authorization === null) {
                $this->error(
                    'Refusing to write on the shared dropshipping database. '
                    .'Ordinary recovery remains blocked. Supervised import '
                    .CourierRemittanceApplicationRecoveryService::ONE_TIME_SHARED_IMPORT_ID
                    .' recovery requires --authorize-one-time-import-999 with the exact approval phrase.'
                );

                return self::FAILURE;
            }

            $plan = $recovery->execute($importId, $authorization);
            $this->info('Inserted '.(int) ($plan['inserted_count'] ?? 0).' courier remittance application(s).');
            if (isset($plan['pre_execution']) && is_array($plan['pre_execution'])) {
                $this->report($plan['pre_execution'], 'Pre-execution reconciliation');
            }
            $this->report($plan, 'Post-execution reconciliation');

            return self::SUCCESS;
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        } catch (Throwable $exception) {
            $this->error('Courier remittance recovery failed: '.$exception->getMessage());

            return self::FAILURE;
        }
    }

    /**
     * @param  array<string, mixed>  $plan
     */
    private function report(array $plan, string $title): void
    {
        $this->newLine();
        $this->info($title);
        $this->line('Database: '.($plan['database'] ?? 'n/a'));
        $this->line('Import filter: '.($plan['import_id'] ?? 'all applied rows'));
        $this->line('Source applied rows: '.($plan['source_rows'] ?? 0));
        $this->line('Candidates: '.($plan['candidate_count'] ?? 0));
        $this->line('Skipped (already present): '.($plan['skipped_count'] ?? 0));
        $this->line('Blocked: '.($plan['blocked_count'] ?? 0));
        if (array_key_exists('inserted_count', $plan)) {
            $this->line('Inserted: '.$plan['inserted_count']);
        }
        if (array_key_exists('settlement_claimed_count', $plan)) {
            $this->line('Settlement-claimed candidates: '.$plan['settlement_claimed_count']);
        }

        if (($plan['totals_by_currency'] ?? []) !== []) {
            $this->newLine();
            $this->line('Reconciliation totals by currency');
            foreach ($plan['totals_by_currency'] as $currency => $totals) {
                $this->line(sprintf(
                    '%s  rows=%d  gross=%s  charge=%s  net=%s',
                    $currency,
                    $totals['rows'],
                    $totals['gross'],
                    $totals['charge'],
                    $totals['net'],
                ));
            }
        }

        if (isset($plan['application_totals'], $plan['import_totals'])
            && is_array($plan['application_totals'])
            && is_array($plan['import_totals'])) {
            $this->newLine();
            $this->line('Persisted CRA totals: rows='.$plan['application_totals']['rows']
                .' gross='.$plan['application_totals']['gross']
                .' charge='.$plan['application_totals']['charge']
                .' net='.$plan['application_totals']['net']);
            $this->line('Import applied totals: rows='.$plan['import_totals']['rows']
                .' gross='.$plan['import_totals']['gross']
                .' charge='.$plan['import_totals']['charge']
                .' net='.$plan['import_totals']['net']);
        }

        if (($plan['blocked'] ?? []) !== []) {
            $this->newLine();
            $this->warn('Blocked samples (up to 10)');
            foreach (array_slice($plan['blocked'], 0, 10) as $item) {
                $this->line('row '.$item['row_id'].': '.$item['reason']);
            }
        }
    }
}

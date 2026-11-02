<?php

namespace App\Console\Commands;

use App\Services\Finance\FinancialDailySummaryBackfillService;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

/**
 * Backfills financial daily summary contributions from courier remittance applications.
 *
 * Dry-run is the default. Writes require --execute, --confirm-backfill, import 999,
 * and the exact authorization phrase. All writes go through FinancialDailySummaryUpdater.
 */
class BackfillFinancialDailySummariesCommand extends Command
{
    protected $signature = 'finance:backfill-daily-summaries
                            {--import-id= : Courier receipt import id (required; execute allows 999 only)}
                            {--execute : Write contributions through FinancialDailySummaryUpdater}
                            {--confirm-backfill : Required with --execute}
                            {--authorize-import-999= : Exact phrase required for write execution}';

    protected $description = 'Dry-run or backfill financial daily summaries from courier remittance applications (import 999 only for writes)';

    public function handle(FinancialDailySummaryBackfillService $backfill): int
    {
        $importIdOption = trim((string) $this->option('import-id'));
        if ($importIdOption === '' || ! ctype_digit($importIdOption) || (int) $importIdOption <= 0) {
            $this->error('Pass a positive integer --import-id.');

            return self::FAILURE;
        }

        $importId = (int) $importIdOption;
        $authorization = trim((string) $this->option('authorize-import-999'));
        $authorization = $authorization === '' ? null : $authorization;

        try {
            if (! $this->option('execute')) {
                $plan = $backfill->plan($importId);
                $this->warn('Dry run. No financial summary contributions were written.');
                $this->report($plan, 'Pre-execution dry-run');

                return (int) ($plan['blocked_count'] ?? 0) > 0 ? self::FAILURE : self::SUCCESS;
            }

            if (! $this->option('confirm-backfill')) {
                $this->error('Refusing to write. Pass --execute and --confirm-backfill together.');

                return self::FAILURE;
            }

            $plan = $backfill->execute($importId, $authorization);
            $this->info('Processed '.(int) ($plan['processed_count'] ?? 0).' courier remittance application(s) through the daily summary updater.');
            if (isset($plan['pre_execution']) && is_array($plan['pre_execution'])) {
                $this->report($plan['pre_execution'], 'Pre-execution reconciliation');
            }
            $this->report($plan, 'Post-execution reconciliation');

            return self::SUCCESS;
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        } catch (Throwable $exception) {
            $this->error('Financial daily summary backfill failed: '.$exception->getMessage());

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
        $this->line('Import filter: '.($plan['import_id'] ?? 'n/a'));
        $this->line('CRA applications: '.($plan['application_count'] ?? 0));
        $this->line('Already complete (income+courier): '.($plan['already_complete_count'] ?? 0));
        $this->line('Missing contributions (candidates): '.($plan['candidate_count'] ?? 0));
        $this->line('Missing income contribution: '.($plan['missing_income_count'] ?? 0));
        $this->line('Missing courier contribution: '.($plan['missing_courier_count'] ?? 0));
        $this->line('Blocked: '.($plan['blocked_count'] ?? 0));
        if (array_key_exists('processed_count', $plan)) {
            $this->line('Processed via updater: '.$plan['processed_count']);
        }

        $craTotals = $plan['cra_remittance_totals'] ?? null;
        if (is_array($craTotals)) {
            $this->newLine();
            $this->line(sprintf(
                'CRA remittance totals: rows=%d gross=%s charge=%s net=%s currencies=%s',
                (int) ($craTotals['rows'] ?? 0),
                (string) ($craTotals['gross'] ?? '0.00'),
                (string) ($craTotals['charge'] ?? '0.00'),
                (string) ($craTotals['net'] ?? '0.00'),
                implode(',', $craTotals['currencies'] ?? []),
            ));
        }

        $contributionTotals = $plan['contribution_totals'] ?? null;
        if (is_array($contributionTotals)) {
            $this->line(sprintf(
                'Contribution totals: expected_income=%s existing_income=%s expected_courier=%s existing_courier=%s',
                (string) ($contributionTotals['expected_income'] ?? '0.00'),
                (string) ($contributionTotals['existing_income'] ?? '0.00'),
                (string) ($contributionTotals['expected_courier'] ?? '0.00'),
                (string) ($contributionTotals['existing_courier'] ?? '0.00'),
            ));
        }

        $groups = $plan['expected_by_date_currency'] ?? [];
        if (is_array($groups) && $groups !== []) {
            $this->newLine();
            $this->line('Expected vs existing by business date and currency');
            $this->table(
                [
                    'Date',
                    'Currency',
                    'CRAs',
                    'Expected income',
                    'Existing income',
                    'Expected courier',
                    'Existing courier',
                ],
                array_map(static fn (array $row): array => [
                    (string) ($row['business_date'] ?? ''),
                    (string) ($row['currency_code'] ?? ''),
                    (string) ($row['application_count'] ?? 0),
                    (string) ($row['expected_income'] ?? '0.00'),
                    (string) ($row['existing_income'] ?? '0.00'),
                    (string) ($row['expected_courier'] ?? '0.00'),
                    (string) ($row['existing_courier'] ?? '0.00'),
                ], $groups),
            );
        }

        if (($plan['blocked'] ?? []) !== []) {
            $this->newLine();
            $this->warn('Blocked samples (up to 10)');
            foreach (array_slice($plan['blocked'], 0, 10) as $item) {
                $this->line('application '.($item['application_id'] ?? '?').': '.($item['reason'] ?? 'blocked'));
            }
        }
    }
}

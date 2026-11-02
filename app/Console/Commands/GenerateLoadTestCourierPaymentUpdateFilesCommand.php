<?php

namespace App\Console\Commands;

use App\Services\LoadTest\LoadTestCourierPaymentUpdateFileGenerator;
use Feeder\Core\Models\Company;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

/**
 * Local/testing-only: generate courier payment update files + financial audit
 * for one LOADTEST reseller's DISPATCHED orders. Read-only against the database.
 */
class GenerateLoadTestCourierPaymentUpdateFilesCommand extends Command
{
    protected $signature = 'loadtest:generate-courier-payment-update-files
                            {--company-name=LOADTEST oct2026a lk_filler : Exact reseller company name}
                            {--output-dir=storage/app/testing/loadtest-oct2026a-lk-filler : Output directory for files/reports}
                            {--seed=20261029 : RNG seed for DELIVERED/RETURNED assignment}
                            {--delivered-ratio=0.55 : Target fraction of eligible rows assigned DELIVERED}
                            {--run-label-prefix=loadtest_cpu : Filename/run label prefix before timestamp}
                            {--clean-positive-price-batch : Restrict to clean positive-price DISPATCHED orders (excludes zero-price and plan negative_gross)}
                            {--confirm-local-test-files : Required explicit opt-in (writes local files only; no DB mutations)}';

    protected $description = 'Generate local courier payment update test files and a financial audit for a LOADTEST reseller (read-only DB)';

    public function handle(LoadTestCourierPaymentUpdateFileGenerator $generator): int
    {
        if (! $this->option('confirm-local-test-files')) {
            $this->error('Refusing to run: pass --confirm-local-test-files to opt in.');
            $this->line('This command reads DISPATCHED orders and writes import files/reports locally. It does not mutate the database or import files.');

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
        $this->line('Mode: READ-ONLY database access; file output only.');
        $this->newLine();

        $onlyOrderIds = null;
        $selection = null;
        if ($this->option('clean-positive-price-batch')) {
            $company = Company::query()->where('name', (string) $this->option('company-name'))->first();
            if (! $company instanceof Company) {
                $this->error('Reseller company "'.$this->option('company-name').'" was not found.');

                return self::FAILURE;
            }

            $selection = $generator->selectCleanPositivePriceDispatchedOrderIds((int) $company->id);
            $onlyOrderIds = $selection['selected_order_ids'];

            $this->line('Clean positive-price selection:');
            $this->line('  DISPATCHED total: '.$selection['dispatched_total']);
            $this->line('  Selected clean: '.$selection['selected_count']);
            $this->line('  Excluded zero/mixed price: '.$selection['excluded_zero_or_mixed_price']);
            $this->line('  Excluded intentional negative_gross: '.$selection['excluded_intentional_negative_gross']);
            $this->line('  Excluded other: '.$selection['excluded_other']);
            $this->newLine();

            if ($selection['selected_count'] === 0) {
                $this->error('No clean positive-price DISPATCHED orders were selected.');

                return self::FAILURE;
            }
        }

        $runLabelPrefix = (string) $this->option('run-label-prefix');
        if ($this->option('clean-positive-price-batch')
            && $runLabelPrefix === 'loadtest_cpu'
        ) {
            $runLabelPrefix = LoadTestCourierPaymentUpdateFileGenerator::CLEAN_BATCH_RUN_LABEL_PREFIX;
        }

        try {
            $result = $generator->generate(
                (string) $this->option('company-name'),
                (string) $this->option('output-dir'),
                (int) $this->option('seed'),
                (float) $this->option('delivered-ratio'),
                $runLabelPrefix,
                $onlyOrderIds,
            );
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } catch (Throwable $e) {
            $this->error('Failed: '.$e->getMessage());

            return self::FAILURE;
        }

        if ($selection !== null) {
            $result['clean_selection'] = $selection;
            if (isset($result['summary_path']) && is_string($result['summary_path']) && is_file($result['summary_path'])) {
                $encoded = json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
                if ($encoded !== false) {
                    file_put_contents($result['summary_path'], $encoded."\n");
                }
            }
        }

        $this->info('Courier payment update test files ready (not imported).');
        $this->line('Reseller: '.$result['reseller']['company_name']
            .' (company_id='.$result['reseller']['company_id']
            .', owner='.$result['reseller']['owner_email'].')');
        $this->line('Seed: '.$result['seed']);
        $this->line('Run label: '.($result['run_label'] ?? ''));
        $this->line('DISPATCHED orders in batch scope: '.$result['dispatched_orders_found']);
        $this->line('Eligible included: '.$result['eligible_included']);
        $this->line('Excluded at generation: '.$result['excluded_count']);
        $this->line('Outcomes: DELIVERED='.$result['outcome_counts']['DELIVERED']
            .' RETURNED='.$result['outcome_counts']['RETURNED']);
        $this->newLine();

        foreach ($result['files'] as $code => $file) {
            $this->line(sprintf(
                '%s — rows: %d (delivered %d / returned %d)',
                $code,
                $file['row_count'],
                $file['delivered_rows'],
                $file['returned_rows'],
            ));
            $this->line('  '.$file['path']);
        }

        $this->newLine();
        $this->line('Manifest: '.$result['manifest_path']);
        $this->line('Audit: '.$result['audit_path']);
        $this->line('Critical: '.$result['critical_path']);
        $this->line('Warnings: '.$result['warnings_path']);
        $this->line('Unverifiable: '.$result['unverifiable_path']);
        $this->line('Summary: '.$result['summary_path']);

        $verification = $result['verification'];
        $ok = ($verification['both_outcomes_represented'] ?? false)
            && ($verification['all_delivered_cod_exact'] ?? false)
            && ($verification['all_returned_cod_zero'] ?? false);

        foreach ($verification['parse_checks'] ?? [] as $code => $check) {
            if (($check['ok'] ?? false) !== true) {
                $ok = false;
                $this->error($code.' parse verification failed.');
            }
        }

        if ($ok) {
            $this->info('Verification: PASS (both outcomes present; DELIVERED COD exact; RETURNED COD zero; parsers OK).');

            return self::SUCCESS;
        }

        $this->error('Verification: FAIL');
        $this->line('both_outcomes_represented='.(($verification['both_outcomes_represented'] ?? false) ? 'yes' : 'no'));
        $this->line('all_delivered_cod_exact='.(($verification['all_delivered_cod_exact'] ?? false) ? 'yes' : 'no'));
        $this->line('all_returned_cod_zero='.(($verification['all_returned_cod_zero'] ?? false) ? 'yes' : 'no'));

        return self::FAILURE;
    }
}

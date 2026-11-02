<?php

namespace App\Console\Commands;

use App\Services\Settlement\SettlementDispatchedTestOrdersCopyService;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

/**
 * Local/testing-only: copy an existing SETTLETEST DISPATCHED-order graph from
 * dropshipping_settlement_gen_test into the existing development database.
 *
 * Does not change .env. Does not call courier APIs. Does not create settlements,
 * receipt imports, or dispatch notes.
 */
class CopySettlementDispatchedTestOrdersCommand extends Command
{
    protected $signature = 'settlement:copy-dispatched-test-orders
                            {--run-id=run-20261014-111351 : Source SETTLETEST run id}
                            {--reseller-phone=0799000001 : Existing target reseller owner phone}
                            {--supplier-phone=0770000005 : Requested supplier phone (alias-resolved if needed)}
                            {--confirm-copy : Required explicit opt-in}';

    protected $description = 'Copy SETTLETEST DISPATCHED orders from dropshipping_settlement_gen_test into dropshipping';

    public function handle(SettlementDispatchedTestOrdersCopyService $copyService): int
    {
        if (! $this->option('confirm-copy')) {
            $this->error('Refusing to run: pass --confirm-copy to opt in.');

            return self::FAILURE;
        }

        $env = (string) config('app.env');
        $connection = (string) config('database.default');
        $database = (string) config("database.connections.{$connection}.database");
        $host = (string) config("database.connections.{$connection}.host");

        $this->warn('Active environment: '.$env);
        $this->warn('Target database connection: '.$connection.' @ '.$host.' / '.$database);
        $this->warn('Source schema: '.SettlementDispatchedTestOrdersCopyService::SOURCE_DATABASE);
        $this->line('Marker prefix: '.SettlementDispatchedTestOrdersCopyService::MARKER);
        $this->newLine();

        try {
            $result = $copyService->copy(
                runId: (string) $this->option('run-id'),
                resellerPhone: (string) $this->option('reseller-phone'),
                supplierPhone: (string) $this->option('supplier-phone'),
            );
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } catch (Throwable $e) {
            $this->error('Copy failed: '.$e->getMessage());

            return self::FAILURE;
        }

        $reportPath = storage_path(
            'app/testing/settlement-dispatched-orders/copy_result_'
            .$result['run_id'].'_'.now()->format('Ymd_His').'.json'
        );
        if (! is_dir(dirname($reportPath))) {
            mkdir(dirname($reportPath), 0777, true);
        }
        file_put_contents(
            $reportPath,
            json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n"
        );

        $this->info('Settlement DISPATCHED test-order copy complete.');
        $this->line('Run id: '.$result['run_id']);
        $this->line('Orders copied: '.$result['copied']['orders']);
        $this->line('Supplier resolution: '.$result['mappings']['supplier']['phone_resolution']);
        $this->line('Resolved supplier phone: '.$result['mappings']['supplier']['resolved_phone']);
        $this->line('Fixture barcode: '.$result['fixture']['barcode']);
        $this->line('Duration (s): '.$result['duration_seconds']);
        $this->line('Report: '.$reportPath);
        $this->newLine();

        if (! ($result['verification']['ok'] ?? false)) {
            $this->error('Post-copy verification failed:');
            foreach ($result['verification']['failures'] as $failure) {
                $this->line(' - '.$failure);
            }

            return self::FAILURE;
        }

        $this->info('Verification OK.');
        $this->table(
            ['Check', 'Value'],
            [
                ['orders', (string) $result['verification']['counts']['orders']],
                ['dispatched', (string) $result['verification']['counts']['dispatched']],
                ['ROYAL', (string) ($result['verification']['counts']['courier_split']['ROYAL'] ?? 0)],
                ['TRANSEXPRESS', (string) ($result['verification']['counts']['courier_split']['TRANSEXPRESS'] ?? 0)],
                ['FARDAR', (string) ($result['verification']['counts']['courier_split']['FARDAR'] ?? 0)],
                ['shipments', (string) $result['verification']['counts']['shipments']],
                ['histories', (string) $result['verification']['counts']['histories']],
                ['fulfillment_events', (string) $result['verification']['counts']['fulfillment_events']],
                ['dispatch_links', (string) $result['verification']['counts']['dispatch_links']],
                ['receipt_imports', (string) $result['verification']['counts']['receipt_imports']],
                ['settlement_lines', (string) $result['verification']['counts']['settlement_lines']],
            ]
        );

        return self::SUCCESS;
    }
}

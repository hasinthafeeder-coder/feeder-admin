<?php

namespace App\Services\Settlement\ManualSettlement;

use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Prepares a manual settlement run and, only after every guard passes, writes
 * orders through the domain workflow and emits courier files plus a manifest.
 *
 * The generator does not confirm delivery, insert courier imports, or create
 * supplier, reseller, or introducer payment records.
 */
class ManualSettlementTestDataGenerator
{
    public function __construct(
        private readonly ManualSettlementScenarioCatalog $catalog,
        private readonly ManualSettlementEnvironmentGuard $environment,
        private readonly ManualSettlementCollisionGuard $collisions,
        private readonly ManualSettlementWaybillFactory $waybills,
        private readonly ManualSettlementParticipantProvisioner $participants,
        private readonly ManualSettlementOrderWorkflow $workflow,
        private readonly ManualSettlementCourierFileWriter $files,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function preview(string $scenario, ?string $runId = null): array
    {
        $this->environment->assertDryRunAllowed();
        $scenario = $this->catalog->assertScenario($scenario);
        $runId = $runId !== null && trim($runId) !== ''
            ? $this->environment->assertRunId($runId)
            : 'preview';

        $planned = $this->plan($scenario, $runId);
        $collision = $runId === 'preview'
            ? ['checked' => false, 'failures' => []]
            : $this->collisionReport($runId, $planned['tracking_numbers'], $scenario, $planned['orders']);

        return [
            'dry_run' => true,
            'scenario' => $scenario,
            'run_id' => $runId === 'preview' ? null : $runId,
            'marker' => $runId === 'preview' ? null : $this->catalog->marker($runId),
            'order_count' => count($planned['orders']),
            'by_market' => $this->countBy($planned['orders'], 'market'),
            'by_currency' => $this->countBy($planned['orders'], 'currency'),
            'by_outcome' => $this->countBy($planned['orders'], 'outcome'),
            'participants' => $this->catalog->participants($scenario),
            'referral_edges' => $this->catalog->referralEdges($scenario),
            'orders' => $planned['orders'],
            'unknown_waybills' => $planned['unknown_by_courier'],
            'limitations' => $this->catalog->staticLimitations(),
            'collision_check' => $collision,
            'database' => $this->databaseIdentity(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function execute(string $scenario, string $runId, string $outputDir, string $databaseFlag): array
    {
        $this->environment->assertCanExecute($databaseFlag);
        $scenario = $this->catalog->assertScenario($scenario);
        $runId = $this->environment->assertRunId($runId);
        $planned = $this->plan($scenario, $runId);
        $this->collisions->assertClear(
            $runId,
            $planned['tracking_numbers'],
            $this->participants->plannedPhones($scenario, $planned['orders']),
            $this->participants->plannedEmails($scenario, $runId),
        );

        return $this->generateFromPlan($scenario, $runId, $outputDir, $planned);
    }

    /**
     * Writes the run after execute() has passed the environment and collision guards.
     *
     * @param  array{orders: list<array<string, mixed>>, unknown_by_courier: array<string, string>, tracking_numbers: list<string>}  $planned
     * @return array<string, mixed>
     */
    private function generateFromPlan(string $scenario, string $runId, string $outputDir, array $planned): array
    {
        $absoluteOutputDir = $this->resolveOutputDirectory($outputDir, $runId);
        $context = [
            'admin' => null,
            'users' => [],
            'companies' => [],
            'relationships' => [],
            'assignments' => [],
            'products' => [],
            'variants' => [],
            'goods_received_notes' => [],
            'courier_accounts' => [],
        ];
        $created = [];
        $limitations = $this->catalog->staticLimitations();
        $checkpoint = function (array $snapshot) use (&$context, &$created, &$limitations, $absoluteOutputDir, $scenario, $runId): void {
            $context = $snapshot;
            $this->persist($absoluteOutputDir, $this->manifest(
                $scenario,
                $runId,
                $created,
                $context,
                [],
                [],
                $limitations,
                false,
            ));
        };

        try {
            $context = $this->participants->provision($scenario, $runId, $planned['orders'], $checkpoint);
            foreach ($planned['orders'] as $spec) {
                $record = $this->workflow->create($spec, $context, $runId);
                if (is_string($record['creation_limitation']) && $record['creation_limitation'] !== '') {
                    $limitations[] = $record['key'].': '.$record['creation_limitation'];
                    $record['outcome'] = 'blocked';
                    $record['expected_settlement_eligibility'] = $this->blockedEligibility($record);
                }
                $this->assertSnapshots($record);
                $created[] = $record;
                $this->persist($absoluteOutputDir, $this->manifest(
                    $scenario,
                    $runId,
                    $created,
                    $context,
                    [],
                    [],
                    $limitations,
                    false,
                ));
            }

            $written = $this->files->write(
                $absoluteOutputDir,
                $runId,
                $created,
                $planned['unknown_by_courier'],
            );
        } catch (Throwable $exception) {
            $this->persist($absoluteOutputDir, $this->manifest(
                $scenario,
                $runId,
                $created,
                $context,
                [],
                [],
                array_merge($limitations, ['Generation stopped: '.$exception->getMessage()]),
                false,
            ));

            throw new RuntimeException(
                'Generation stopped after '.count($created).' order(s). '.$exception->getMessage()
                .' Partial manifest: '.$absoluteOutputDir.DIRECTORY_SEPARATOR.'manifest.json',
                0,
                $exception,
            );
        }

        $manifest = $this->manifest(
            $scenario,
            $runId,
            $written['orders'],
            $context,
            $written['files'],
            $written['problem_rows'],
            $limitations,
            true,
        );
        $this->persist($absoluteOutputDir, $manifest);
        $this->writeSummary($absoluteOutputDir, $manifest);

        return $manifest;
    }

    /**
     * @return array{orders: list<array<string, mixed>>, unknown_by_courier: array<string, string>, tracking_numbers: list<string>}
     */
    private function plan(string $scenario, string $runId): array
    {
        $assigned = $this->waybills->assign($this->catalog->orders($scenario), $runId);
        $tracking = [];
        foreach ($assigned['orders'] as $order) {
            if (is_string($order['tracking_number']) && $order['tracking_number'] !== '') {
                $tracking[] = $order['tracking_number'];
            }
        }
        foreach ($assigned['unknown_by_courier'] as $unknown) {
            $tracking[] = $unknown;
        }

        return [
            'orders' => $assigned['orders'],
            'unknown_by_courier' => $assigned['unknown_by_courier'],
            'tracking_numbers' => $tracking,
        ];
    }

    /**
     * @param  list<string>  $trackingNumbers
     * @param  list<array<string, mixed>>  $orders
     * @return array{checked: bool, failures: list<string>}
     */
    private function collisionReport(string $runId, array $trackingNumbers, string $scenario, array $orders): array
    {
        $failures = $this->collisions->failures(
            $runId,
            $trackingNumbers,
            $this->participants->plannedPhones($scenario, $orders),
            $this->participants->plannedEmails($scenario, $runId),
        );

        if (count($failures) === 1 && str_contains($failures[0], 'not available')) {
            return ['checked' => false, 'failures' => []];
        }

        return ['checked' => true, 'failures' => $failures];
    }

    /**
     * @param  array<string, mixed>  $record
     */
    private function assertSnapshots(array $record): void
    {
        if (($record['creation_limitation'] ?? null) !== null) {
            return;
        }

        if (! in_array($record['outcome'], ['deliver', 'return_candidate', 'non_delivered'], true)) {
            return;
        }

        $cost = $record['snapshots']['unit_cost_snapshot'] ?? null;
        if ($cost === null || $cost === '' || ! is_numeric($cost)) {
            throw new RuntimeException('Order '.$record['order_number'].' is missing unit_cost_snapshot.');
        }
    }

    /**
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     */
    private function blockedEligibility(array $record): array
    {
        return [
            'supplier_payable' => false,
            'reseller_earning' => false,
            'introducer_bonus' => false,
            'currency' => $record['currency'],
            'market' => $record['market'],
            'notes' => (string) $record['creation_limitation'],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $orders
     * @param  array<string, mixed>  $context
     * @param  list<array<string, mixed>>  $files
     * @param  list<array<string, mixed>>  $problemRows
     * @param  list<string>  $limitations
     * @return array<string, mixed>
     */
    private function manifest(
        string $scenario,
        string $runId,
        array $orders,
        array $context,
        array $files,
        array $problemRows,
        array $limitations,
        bool $complete,
    ): array {
        $manifestOrders = [];
        foreach ($orders as $order) {
            $manifestOrders[] = [
                'run_id' => $runId,
                'scenario' => (string) $order['key'],
                'order_id' => $order['order_id'] ?? null,
                'order_number' => $order['order_number'] ?? null,
                'market' => $order['market'],
                'currency' => $order['currency'],
                'courier' => $order['courier'],
                'shipment_id' => $order['shipment_id'] ?? null,
                'tracking_number' => $order['tracking_number'] ?? null,
                'filename' => $order['filename'] ?? null,
                'row_number' => $order['row_number'] ?? null,
                'intended_status' => $order['intended_status'],
                'expected_settlement_eligibility' => $order['expected_settlement_eligibility'],
                'reseller_key' => $order['reseller_key'],
                'supplier_key' => $order['supplier_key'],
                'outcome' => $order['outcome'],
                'payment' => $order['payment'],
                'file_role' => $order['file_role'] ?? 'none',
                'snapshots' => $order['snapshots'] ?? null,
            ];
        }

        return [
            'run_id' => $runId,
            'marker' => $this->catalog->marker($runId),
            'scenario' => $scenario,
            'complete' => $complete,
            'financial_note' => 'Native courier parsers discard collected COD and courier charges. These files do not test persisted courier remittance.',
            'protected_supplier_batch_id' => ManualSettlementTestDataCleaner::PROTECTED_SUPPLIER_BATCH_ID,
            'protected_supplier_batch_date' => ManualSettlementTestDataCleaner::PROTECTED_SUPPLIER_BATCH_DATE,
            'database' => $this->databaseIdentity(),
            'limitations' => array_values(array_unique($limitations)),
            'entities' => [
                'users' => $this->entityUsers($context),
                'companies' => $this->entityCompanies($context),
                'products' => $context['products'] ?? [],
                'variants' => $this->entityVariants($context),
                'goods_received_notes' => $context['goods_received_notes'] ?? [],
                'referral_relationships' => $context['relationships'] ?? [],
                'supplier_courier_accounts' => $context['courier_accounts'] ?? [],
                'reseller_supplier_assignments' => $context['assignments'] ?? [],
            ],
            'orders' => $manifestOrders,
            'files' => $files,
            'problem_rows' => $problemRows,
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     * @return list<array<string, mixed>>
     */
    private function entityUsers(array $context): array
    {
        $rows = [];
        $admin = $context['admin'] ?? null;
        if ($admin !== null) {
            $rows[] = [
                'id' => (int) $admin->id,
                'key' => 'actor',
                'role' => 'actor',
                'email' => (string) $admin->email,
                'phone' => (string) $admin->phone,
            ];
        }

        foreach ($context['users'] ?? [] as $key => $user) {
            $rows[] = [
                'id' => (int) $user->id,
                'key' => (string) $key,
                'role' => str_starts_with((string) $key, 'lk_s') || str_starts_with((string) $key, 'my_s') ? 'supplier' : 'reseller',
                'email' => (string) $user->email,
                'phone' => (string) $user->phone,
            ];
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return list<array<string, mixed>>
     */
    private function entityCompanies(array $context): array
    {
        $rows = [];
        foreach ($context['companies'] ?? [] as $key => $company) {
            $rows[] = [
                'id' => (int) $company->id,
                'key' => (string) $key,
                'name' => (string) $company->name,
            ];
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return list<array<string, mixed>>
     */
    private function entityVariants(array $context): array
    {
        $rows = [];
        foreach ($context['variants'] ?? [] as $supplierKey => $slots) {
            foreach ($slots as $slot => $variant) {
                $rows[] = [
                    'id' => (int) $variant->id,
                    'product_id' => (int) $variant->product_id,
                    'supplier_key' => (string) $supplierKey,
                    'slot' => (int) $slot,
                ];
            }
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $manifest
     */
    private function persist(string $directory, array $manifest): void
    {
        $path = $directory.DIRECTORY_SEPARATOR.'manifest.json';
        $encoded = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if ($encoded === false) {
            throw new RuntimeException('Unable to encode the run manifest.');
        }

        if (file_put_contents($path, $encoded."\n") === false) {
            throw new RuntimeException('Unable to write manifest at '.$path);
        }
    }

    /**
     * @param  array<string, mixed>  $manifest
     */
    private function writeSummary(string $directory, array $manifest): void
    {
        $lines = [
            'Manual settlement test run '.$manifest['run_id'],
            'Marker: '.$manifest['marker'],
            'Scenario: '.$manifest['scenario'],
            '',
            'Do not confirm a problem file. One invalid row blocks the whole import.',
            'Do not treat file COD or courier-charge columns as stored remittance. Native parsers discard them.',
            'Do not generate the Sri Lankan October 2026 introducer batch without counting existing delivered orders.',
            'Do not modify the paid Sri Lankan supplier batch dated 2026-10-14.',
            '',
            'Orders:',
        ];

        foreach ($manifest['orders'] as $order) {
            $eligibility = $order['expected_settlement_eligibility'];
            $lines[] = sprintf(
                '- %s %s %s %s status=%s supplier=%s earning=%s bonus=%s file=%s row=%s',
                $order['scenario'],
                $order['order_number'] ?? '(unallocated)',
                $order['market'],
                $order['currency'],
                $order['intended_status'],
                ($eligibility['supplier_payable'] ?? false) ? 'yes' : 'no',
                ($eligibility['reseller_earning'] ?? false) ? 'yes' : 'no',
                ($eligibility['introducer_bonus'] ?? false) ? 'yes' : 'no',
                $order['filename'] ?? '-',
                $order['row_number'] ?? '-',
            );
        }

        $lines[] = '';
        $lines[] = 'Limitations:';
        foreach ($manifest['limitations'] as $limitation) {
            $lines[] = '- '.$limitation;
        }

        file_put_contents($directory.DIRECTORY_SEPARATOR.'SUMMARY.txt', implode(PHP_EOL, $lines).PHP_EOL);
    }

    private function resolveOutputDirectory(string $outputDir, string $runId): string
    {
        $safeRun = preg_replace('/[^A-Za-z0-9_-]/', '', $runId) ?? 'run';
        if (! str_starts_with($outputDir, DIRECTORY_SEPARATOR) && preg_match('/^[A-Za-z]:[\\\\\\/]/', $outputDir) !== 1) {
            $outputDir = base_path($outputDir);
        }

        $absolute = rtrim($outputDir, '\\/').DIRECTORY_SEPARATOR.$safeRun;
        if (is_file($absolute.DIRECTORY_SEPARATOR.'manifest.json')) {
            throw new RuntimeException('Refusing to overwrite an existing manifest at '.$absolute.'.');
        }

        if (! is_dir($absolute) && ! mkdir($absolute, 0755, true) && ! is_dir($absolute)) {
            throw new RuntimeException('Unable to create output directory: '.$absolute);
        }

        return $absolute;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, int>
     */
    private function countBy(array $rows, string $key): array
    {
        $counts = [];
        foreach ($rows as $row) {
            $value = (string) ($row[$key] ?? '');
            $counts[$value] = ($counts[$value] ?? 0) + 1;
        }

        return $counts;
    }

    /**
     * @return array{connection: string, database: string, host: string, driver: string}
     */
    private function databaseIdentity(): array
    {
        $connection = (string) config('database.default');

        return [
            'connection' => $connection,
            'database' => (string) config("database.connections.{$connection}.database"),
            'host' => (string) config("database.connections.{$connection}.host"),
            'driver' => (string) config("database.connections.{$connection}.driver"),
            'live_database' => (string) DB::connection()->getDatabaseName(),
        ];
    }
}

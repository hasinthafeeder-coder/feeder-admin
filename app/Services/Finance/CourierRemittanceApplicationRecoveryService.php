<?php

namespace App\Services\Finance;

use Feeder\Core\Enums\OrderStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Rebuilds missing courier_remittance_applications from confirmed import evidence.
 *
 * Source of truth is applied courier_receipt_import_rows that still carry remittance
 * amounts and a remittance UUID in their message. Orders and shipments must still
 * match. Dry-run is the default path; ordinary execute refuses the shared
 * dropshipping database. A separate, import-999-only authorization phrase is the
 * sole supervised exception and is not a general shared-database bypass.
 */
class CourierRemittanceApplicationRecoveryService
{
    public const SHARED_DATABASE = 'dropshipping';

    /** Sole import allowed to write on the shared database under supervised recovery. */
    public const ONE_TIME_SHARED_IMPORT_ID = 999;

    /**
     * Explicit one-time authorization phrase for import 999 on dropshipping.
     * Intentionally long and import-specific so it cannot authorize any other import.
     */
    public const ONE_TIME_SHARED_AUTHORIZATION = 'APPROVE-IMPORT-999-CRA-RECOVERY-ONCE';

    public const ONE_TIME_EXPECTED_SOURCE_ROWS = 1857;

    public const ONE_TIME_EXPECTED_CURRENCY = 'LKR';

    public const ONE_TIME_EXPECTED_GROSS = '4234897.43';

    public const ONE_TIME_EXPECTED_CHARGE = '1192400.00';

    public const ONE_TIME_EXPECTED_NET = '3042497.43';

    private const ADVISORY_LOCK_KEY = 'feeder:cra-recovery-import-999';

    /**
     * @return array<string, mixed>
     */
    public function plan(?int $importId = null): array
    {
        $this->assertSchema();

        $query = DB::table('courier_receipt_import_rows as rows')
            ->join('courier_receipt_imports as imports', 'imports.id', '=', 'rows.courier_receipt_import_id')
            ->whereNotNull('rows.applied_at')
            ->whereNotNull('rows.matched_order_id')
            ->whereNotNull('rows.matched_shipment_id')
            ->where('rows.message', 'like', '%by remittance %')
            ->orderBy('rows.id');

        if ($importId !== null) {
            $query->where('rows.courier_receipt_import_id', $importId);
        }

        $rows = $query->get([
            'rows.id as row_id',
            'rows.courier_receipt_import_id',
            'rows.normalized_tracking_number',
            'rows.gross_remittance_amount',
            'rows.courier_charge_amount',
            'rows.net_remittance_amount',
            'rows.remittance_currency',
            'rows.remittance_business_date',
            'rows.matched_order_id',
            'rows.matched_shipment_id',
            'rows.message',
            'rows.applied_at',
            'rows.applied_by',
            'imports.courier_service_id',
            'imports.status as import_status',
            'imports.confirmed_at',
        ]);

        $candidates = [];
        $skipped = [];
        $blocked = [];
        $totals = [];

        foreach ($rows as $row) {
            $result = $this->evaluateRow($row);

            if ($result['status'] === 'candidate') {
                $candidates[] = $result;
                $this->accumulateTotals($totals, $result['payload']);
            } elseif ($result['status'] === 'skipped') {
                $skipped[] = $result;
            } else {
                $blocked[] = $result;
            }
        }

        return [
            'database' => (string) DB::connection()->getDatabaseName(),
            'import_id' => $importId,
            'source_rows' => $rows->count(),
            'candidate_count' => count($candidates),
            'skipped_count' => count($skipped),
            'blocked_count' => count($blocked),
            'settlement_claimed_count' => count(array_filter(
                $candidates,
                static fn (array $item): bool => ! empty($item['settlement_claimed'])
            )),
            'totals_by_currency' => $totals,
            'candidates' => $candidates,
            'skipped' => $skipped,
            'blocked' => $blocked,
            'writes' => false,
            'phase' => 'plan',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function execute(?int $importId = null, ?string $oneTimeSharedAuthorization = null): array
    {
        if ($this->isSharedDatabase()) {
            return $this->executeOneTimeSharedImport999($importId, $oneTimeSharedAuthorization);
        }

        if ($oneTimeSharedAuthorization !== null && $oneTimeSharedAuthorization !== '') {
            throw new RuntimeException(
                'The one-time shared authorization is only valid on the shared dropshipping database for import '
                .self::ONE_TIME_SHARED_IMPORT_ID.'. Nothing was written.'
            );
        }

        return $this->executeRecovery($importId, supervisedShared: false);
    }

    /**
     * Validates the supervised import-999 fingerprint without writing.
     *
     * @param  array<string, mixed>  $plan
     */
    public function assertOneTimeImport999Reconciliation(array $plan): void
    {
        if ((int) ($plan['import_id'] ?? 0) !== self::ONE_TIME_SHARED_IMPORT_ID) {
            throw new RuntimeException(
                'Supervised shared recovery is limited to import '.self::ONE_TIME_SHARED_IMPORT_ID.'. Nothing was written.'
            );
        }

        if ((int) ($plan['blocked_count'] ?? 0) > 0) {
            throw new RuntimeException(
                'Supervised recovery aborted: '.$plan['blocked_count'].' candidate(s) are blocked. Nothing was written.'
            );
        }

        if ((int) ($plan['source_rows'] ?? 0) !== self::ONE_TIME_EXPECTED_SOURCE_ROWS) {
            throw new RuntimeException(
                'Supervised recovery aborted: expected '.self::ONE_TIME_EXPECTED_SOURCE_ROWS
                .' applied rows for import '.self::ONE_TIME_SHARED_IMPORT_ID
                .', found '.(int) ($plan['source_rows'] ?? 0).'. Nothing was written.'
            );
        }

        if ((int) ($plan['candidate_count'] ?? 0) + (int) ($plan['skipped_count'] ?? 0)
            !== self::ONE_TIME_EXPECTED_SOURCE_ROWS) {
            throw new RuntimeException(
                'Supervised recovery aborted: candidate and skipped counts no longer cover all applied rows. Nothing was written.'
            );
        }

        if ((int) ($plan['settlement_claimed_count'] ?? 0) > 0) {
            throw new RuntimeException(
                'Supervised recovery aborted: settlement claims are present on recovery candidates, which conflicts with the verified baseline. Nothing was written.'
            );
        }

        $importTotals = $this->importAppliedTotals(self::ONE_TIME_SHARED_IMPORT_ID);
        $this->assertExpectedTotals($importTotals, 'import applied rows');

        $candidateTotals = $plan['totals_by_currency'][self::ONE_TIME_EXPECTED_CURRENCY] ?? null;
        $existingTotals = $this->existingApplicationTotals(self::ONE_TIME_SHARED_IMPORT_ID);
        $combined = $this->addTotals(
            is_array($candidateTotals) ? $candidateTotals : $this->emptyTotals(),
            $existingTotals
        );
        $this->assertExpectedTotals($combined, 'candidates plus existing applications');
    }

    /**
     * @return array<string, mixed>
     */
    private function executeOneTimeSharedImport999(?int $importId, ?string $authorization): array
    {
        if ($importId !== self::ONE_TIME_SHARED_IMPORT_ID) {
            throw new RuntimeException(
                'Refusing to write courier_remittance_applications on the shared dropshipping database. '
                .'Ordinary recovery remains blocked. The supervised one-time path accepts only import '
                .self::ONE_TIME_SHARED_IMPORT_ID.'.'
            );
        }

        if ($authorization !== self::ONE_TIME_SHARED_AUTHORIZATION) {
            throw new RuntimeException(
                'Refusing to write courier_remittance_applications on the shared dropshipping database. '
                .'Pass the exact one-time authorization for import '.self::ONE_TIME_SHARED_IMPORT_ID
                .' together with --execute and --confirm-recovery. Nothing was written.'
            );
        }

        return $this->executeRecovery($importId, supervisedShared: true);
    }

    /**
     * @return array<string, mixed>
     */
    private function executeRecovery(?int $importId, bool $supervisedShared): array
    {
        $lockAcquired = false;

        try {
            if ($supervisedShared) {
                $lockAcquired = $this->acquireAdvisoryLock();
                if (! $lockAcquired) {
                    throw new RuntimeException(
                        'Supervised recovery aborted: could not acquire the exclusive import-999 recovery lock. Nothing was written.'
                    );
                }
            }

            $pre = $this->plan($importId);
            $pre['phase'] = 'pre-execution';

            if ($supervisedShared) {
                $this->assertOneTimeImport999Reconciliation($pre);
            } elseif ((int) $pre['blocked_count'] > 0) {
                throw new RuntimeException(
                    'Recovery is blocked by '.$pre['blocked_count'].' validation failure(s). Nothing was written.'
                );
            }

            $inserted = 0;
            $skippedDuringWrite = 0;

            DB::transaction(function () use ($pre, &$inserted, &$skippedDuringWrite): void {
                foreach ($pre['candidates'] as $candidate) {
                    $payload = $candidate['payload'];
                    $rowId = (int) $payload['courier_receipt_import_row_id'];
                    $orderId = (int) $payload['order_id'];
                    $serviceId = (int) $payload['courier_service_id'];
                    $tracking = (string) $payload['normalized_tracking_number'];
                    $uuid = (string) $payload['uuid'];

                    $conflict = DB::table('courier_remittance_applications')
                        ->where(function ($query) use ($rowId, $orderId, $serviceId, $tracking, $uuid): void {
                            $query->where('courier_receipt_import_row_id', $rowId)
                                ->orWhere('order_id', $orderId)
                                ->orWhere('uuid', $uuid)
                                ->orWhere(function ($trackingQuery) use ($serviceId, $tracking): void {
                                    $trackingQuery->where('courier_service_id', $serviceId)
                                        ->where('normalized_tracking_number', $tracking);
                                });
                        })
                        ->lockForUpdate()
                        ->first(['id', 'courier_receipt_import_row_id', 'order_id', 'uuid']);

                    if ($conflict !== null) {
                        if ((int) $conflict->courier_receipt_import_row_id === $rowId) {
                            $skippedDuringWrite++;

                            continue;
                        }

                        throw new RuntimeException(
                            'Recovery aborted inside the transaction due to a concurrent duplicate or unique conflict on row '
                            .$rowId.'. Nothing from this attempt remains written.'
                        );
                    }

                    DB::table('courier_remittance_applications')->insert($payload);
                    $inserted++;
                }
            });

            $post = $this->plan($importId);
            $post['phase'] = 'post-execution';
            $post['writes'] = true;
            $post['inserted_count'] = $inserted;
            $post['skipped_during_write'] = $skippedDuringWrite;
            $post['pre_execution'] = $this->summaryOnly($pre);

            if ($importId !== null) {
                $post['application_totals'] = $this->existingApplicationTotals($importId);
                $post['import_totals'] = $this->importAppliedTotals($importId);

                if ($supervisedShared) {
                    $this->assertPostExecutionImport999($post);
                } else {
                    $this->assertApplicationsMatchImport($importId, $post['application_totals'], $post['import_totals']);
                }
            }

            return $post;
        } finally {
            if ($lockAcquired) {
                $this->releaseAdvisoryLock();
            }
        }
    }

    /**
     * @param  array<string, mixed>  $post
     */
    private function assertPostExecutionImport999(array $post): void
    {
        if ((int) ($post['blocked_count'] ?? 0) > 0) {
            throw new RuntimeException(
                'Post-execution verification failed: blocked candidates remain after write.'
            );
        }

        if ((int) ($post['candidate_count'] ?? 0) !== 0) {
            throw new RuntimeException(
                'Post-execution verification failed: missing remittance applications remain for import '
                .self::ONE_TIME_SHARED_IMPORT_ID.'.'
            );
        }

        if ((int) ($post['skipped_count'] ?? 0) !== self::ONE_TIME_EXPECTED_SOURCE_ROWS) {
            throw new RuntimeException(
                'Post-execution verification failed: expected '
                .self::ONE_TIME_EXPECTED_SOURCE_ROWS
                .' existing applications for import '
                .self::ONE_TIME_SHARED_IMPORT_ID
                .', found '.(int) ($post['skipped_count'] ?? 0).'.'
            );
        }

        $this->assertExpectedTotals($post['application_totals'], 'persisted applications');
        $this->assertExpectedTotals($post['import_totals'], 'import applied rows');
        $this->assertApplicationsMatchImport(
            self::ONE_TIME_SHARED_IMPORT_ID,
            $post['application_totals'],
            $post['import_totals']
        );
    }

    /**
     * @param  array{rows: int, gross: string, charge: string, net: string, currencies: list<string>}  $applications
     * @param  array{rows: int, gross: string, charge: string, net: string, currencies: list<string>}  $import
     */
    private function assertApplicationsMatchImport(int $importId, array $applications, array $import): void
    {
        if ($applications['rows'] !== $import['rows']
            || bccomp($applications['gross'], $import['gross'], 2) !== 0
            || bccomp($applications['charge'], $import['charge'], 2) !== 0
            || bccomp($applications['net'], $import['net'], 2) !== 0) {
            throw new RuntimeException(
                'Post-execution verification failed for import '.$importId
                .': courier_remittance_applications totals do not match applied import rows.'
            );
        }
    }

    /**
     * @param  array{rows: int, gross: string, charge: string, net: string, currencies?: list<string>}  $totals
     */
    private function assertExpectedTotals(array $totals, string $label): void
    {
        $currencies = $totals['currencies'] ?? array_values(array_filter([
            (($totals['rows'] ?? 0) > 0) ? self::ONE_TIME_EXPECTED_CURRENCY : null,
        ]));

        if (count($currencies) !== 1 || $currencies[0] !== self::ONE_TIME_EXPECTED_CURRENCY) {
            throw new RuntimeException(
                'Supervised recovery aborted: '.$label.' must be exactly '
                .self::ONE_TIME_EXPECTED_CURRENCY.'. Nothing was written.'
            );
        }

        if ((int) $totals['rows'] !== self::ONE_TIME_EXPECTED_SOURCE_ROWS
            || bccomp((string) $totals['gross'], self::ONE_TIME_EXPECTED_GROSS, 2) !== 0
            || bccomp((string) $totals['charge'], self::ONE_TIME_EXPECTED_CHARGE, 2) !== 0
            || bccomp((string) $totals['net'], self::ONE_TIME_EXPECTED_NET, 2) !== 0) {
            throw new RuntimeException(
                'Supervised recovery aborted: '.$label.' no longer match the verified import-999 fingerprint '
                .'(rows='.self::ONE_TIME_EXPECTED_SOURCE_ROWS
                .' gross='.self::ONE_TIME_EXPECTED_GROSS
                .' charge='.self::ONE_TIME_EXPECTED_CHARGE
                .' net='.self::ONE_TIME_EXPECTED_NET
                .'). Nothing was written.'
            );
        }
    }

    /**
     * @return array{rows: int, gross: string, charge: string, net: string, currencies: list<string>}
     */
    private function importAppliedTotals(int $importId): array
    {
        $rows = DB::table('courier_receipt_import_rows')
            ->where('courier_receipt_import_id', $importId)
            ->whereNotNull('applied_at')
            ->where('message', 'like', '%by remittance %')
            ->get([
                'gross_remittance_amount',
                'courier_charge_amount',
                'net_remittance_amount',
                'remittance_currency',
            ]);

        return $this->sumAmountRows($rows, 'remittance_currency', 'gross_remittance_amount', 'courier_charge_amount', 'net_remittance_amount');
    }

    /**
     * @return array{rows: int, gross: string, charge: string, net: string, currencies: list<string>}
     */
    private function existingApplicationTotals(int $importId): array
    {
        $rows = DB::table('courier_remittance_applications')
            ->where('courier_receipt_import_id', $importId)
            ->get([
                'gross_remittance_amount',
                'courier_charge_amount',
                'net_remittance_amount',
                'currency_code',
            ]);

        return $this->sumAmountRows($rows, 'currency_code', 'gross_remittance_amount', 'courier_charge_amount', 'net_remittance_amount');
    }

    /**
     * @param  \Illuminate\Support\Collection<int, object>  $rows
     * @return array{rows: int, gross: string, charge: string, net: string, currencies: list<string>}
     */
    private function sumAmountRows($rows, string $currencyColumn, string $grossColumn, string $chargeColumn, string $netColumn): array
    {
        $totals = $this->emptyTotals();
        $currencies = [];

        foreach ($rows as $row) {
            $currency = $this->currency($row->{$currencyColumn} ?? null);
            if ($currency !== null) {
                $currencies[$currency] = true;
            }
            $totals['rows']++;
            $totals['gross'] = bcadd($totals['gross'], $this->moneyOrZero($row->{$grossColumn} ?? null), 2);
            $totals['charge'] = bcadd($totals['charge'], $this->moneyOrZero($row->{$chargeColumn} ?? null), 2);
            $totals['net'] = bcadd($totals['net'], $this->moneyOrZero($row->{$netColumn} ?? null), 2);
        }

        $totals['currencies'] = array_keys($currencies);

        return $totals;
    }

    /**
     * @param  array{rows: int, gross: string, charge: string, net: string}  $left
     * @param  array{rows: int, gross: string, charge: string, net: string, currencies?: list<string>}  $right
     * @return array{rows: int, gross: string, charge: string, net: string, currencies: list<string>}
     */
    private function addTotals(array $left, array $right): array
    {
        return [
            'rows' => (int) $left['rows'] + (int) $right['rows'],
            'gross' => bcadd((string) $left['gross'], (string) $right['gross'], 2),
            'charge' => bcadd((string) $left['charge'], (string) $right['charge'], 2),
            'net' => bcadd((string) $left['net'], (string) $right['net'], 2),
            'currencies' => array_values(array_unique(array_merge(
                [self::ONE_TIME_EXPECTED_CURRENCY],
                $right['currencies'] ?? []
            ))),
        ];
    }

    /**
     * @return array{rows: int, gross: string, charge: string, net: string, currencies: list<string>}
     */
    private function emptyTotals(): array
    {
        return [
            'rows' => 0,
            'gross' => '0.00',
            'charge' => '0.00',
            'net' => '0.00',
            'currencies' => [],
        ];
    }

    /**
     * @param  array<string, array{rows: int, gross: string, charge: string, net: string}>  $totals
     * @param  array<string, mixed>  $payload
     */
    private function accumulateTotals(array &$totals, array $payload): void
    {
        $currency = $payload['currency_code'] ?? null;
        if (! is_string($currency) || $currency === '') {
            return;
        }

        $totals[$currency] ??= $this->emptyTotals();
        $totals[$currency]['rows']++;
        $totals[$currency]['gross'] = bcadd(
            $totals[$currency]['gross'],
            $this->moneyOrZero($payload['gross_remittance_amount'] ?? null),
            2
        );
        $totals[$currency]['charge'] = bcadd(
            $totals[$currency]['charge'],
            $this->moneyOrZero($payload['courier_charge_amount'] ?? null),
            2
        );
        $totals[$currency]['net'] = bcadd(
            $totals[$currency]['net'],
            $this->moneyOrZero($payload['net_remittance_amount'] ?? null),
            2
        );
    }

    /**
     * @param  array<string, mixed>  $plan
     * @return array<string, mixed>
     */
    private function summaryOnly(array $plan): array
    {
        return [
            'phase' => $plan['phase'] ?? 'plan',
            'database' => $plan['database'] ?? null,
            'import_id' => $plan['import_id'] ?? null,
            'source_rows' => $plan['source_rows'] ?? 0,
            'candidate_count' => $plan['candidate_count'] ?? 0,
            'skipped_count' => $plan['skipped_count'] ?? 0,
            'blocked_count' => $plan['blocked_count'] ?? 0,
            'settlement_claimed_count' => $plan['settlement_claimed_count'] ?? 0,
            'totals_by_currency' => $plan['totals_by_currency'] ?? [],
        ];
    }

    public function isSharedDatabase(): bool
    {
        $configured = (string) config('database.connections.'.config('database.default').'.database');
        $live = (string) DB::connection()->getDatabaseName();

        return strcasecmp($configured, self::SHARED_DATABASE) === 0
            || strcasecmp($live, self::SHARED_DATABASE) === 0;
    }

    private function acquireAdvisoryLock(): bool
    {
        $result = DB::selectOne('select GET_LOCK(?, 30) as locked', [self::ADVISORY_LOCK_KEY]);

        return (int) ($result->locked ?? 0) === 1;
    }

    private function releaseAdvisoryLock(): void
    {
        DB::select('select RELEASE_LOCK(?)', [self::ADVISORY_LOCK_KEY]);
    }

    /**
     * @return array<string, mixed>
     */
    private function evaluateRow(object $row): array
    {
        $rowId = (int) $row->row_id;
        $orderId = (int) $row->matched_order_id;
        $shipmentId = (int) $row->matched_shipment_id;
        $serviceId = (int) $row->courier_service_id;
        $tracking = trim((string) $row->normalized_tracking_number);
        $uuid = $this->extractUuid((string) $row->message);

        $base = [
            'row_id' => $rowId,
            'import_id' => (int) $row->courier_receipt_import_id,
            'order_id' => $orderId,
            'shipment_id' => $shipmentId,
            'uuid' => $uuid,
        ];

        if ($uuid === null) {
            return $base + [
                'status' => 'blocked',
                'reason' => 'Applied row message does not contain a remittance UUID.',
            ];
        }

        if ($tracking === '' || $serviceId <= 0 || $orderId <= 0 || $shipmentId <= 0) {
            return $base + [
                'status' => 'blocked',
                'reason' => 'Applied row is missing tracking, courier service, order, or shipment evidence.',
            ];
        }

        $existingByRow = DB::table('courier_remittance_applications')
            ->where('courier_receipt_import_row_id', $rowId)
            ->first(['id', 'uuid', 'order_id']);

        if ($existingByRow !== null) {
            return $base + [
                'status' => 'skipped',
                'reason' => 'Application already exists for this import row (id '.$existingByRow->id.').',
            ];
        }

        $existingByUuid = DB::table('courier_remittance_applications')
            ->where('uuid', $uuid)
            ->first(['id', 'courier_receipt_import_row_id']);

        if ($existingByUuid !== null) {
            return $base + [
                'status' => 'blocked',
                'reason' => 'UUID '.$uuid.' already belongs to application id '.$existingByUuid->id.'.',
            ];
        }

        $existingByOrder = DB::table('courier_remittance_applications')
            ->where('order_id', $orderId)
            ->first(['id', 'uuid', 'courier_receipt_import_row_id']);

        if ($existingByOrder !== null) {
            return $base + [
                'status' => 'blocked',
                'reason' => 'Order '.$orderId.' already has remittance '.$existingByOrder->uuid.'.',
            ];
        }

        $existingByTracking = DB::table('courier_remittance_applications')
            ->where('courier_service_id', $serviceId)
            ->where('normalized_tracking_number', $tracking)
            ->first(['id', 'uuid', 'order_id']);

        if ($existingByTracking !== null) {
            return $base + [
                'status' => 'blocked',
                'reason' => 'Service/tracking already claimed by remittance '.$existingByTracking->uuid.'.',
            ];
        }

        $order = DB::table('orders')->where('id', $orderId)->first(['id', 'status']);
        if ($order === null) {
            return $base + [
                'status' => 'blocked',
                'reason' => 'Matched order '.$orderId.' no longer exists.',
            ];
        }

        $shipment = DB::table('shipments')->where('id', $shipmentId)->first([
            'id',
            'order_id',
            'courier_service_id',
            'tracking_number',
        ]);

        if ($shipment === null) {
            return $base + [
                'status' => 'blocked',
                'reason' => 'Matched shipment '.$shipmentId.' no longer exists.',
            ];
        }

        if ((int) $shipment->order_id !== $orderId) {
            return $base + [
                'status' => 'blocked',
                'reason' => 'Shipment '.$shipmentId.' does not belong to order '.$orderId.'.',
            ];
        }

        if ((int) $shipment->courier_service_id !== $serviceId
            || trim((string) $shipment->tracking_number) !== $tracking) {
            return $base + [
                'status' => 'blocked',
                'reason' => 'Shipment tracking or courier service no longer matches the applied import row.',
            ];
        }

        $currency = $this->currency($row->remittance_currency ?? null);
        $gross = $this->moneyOrNull($row->gross_remittance_amount ?? null);
        $charge = $this->moneyOrNull($row->courier_charge_amount ?? null);
        $net = $this->moneyOrNull($row->net_remittance_amount ?? null);

        if ($gross !== null && $charge !== null && $net !== null) {
            $expectedNet = bcsub($gross, $charge, 2);
            if (bccomp($expectedNet, $net, 2) !== 0) {
                return $base + [
                    'status' => 'blocked',
                    'reason' => 'Import row amounts do not reconcile (gross − charge ≠ net).',
                ];
            }
        }

        $claimed = Schema::hasTable('reseller_settlement_invoice_lines')
            && DB::table('reseller_settlement_invoice_lines as lines')
                ->leftJoin('reseller_settlement_invoices as invoices', 'invoices.id', '=', 'lines.invoice_id')
                ->leftJoin('reseller_settlement_batches as batches', 'batches.id', '=', 'invoices.batch_id')
                ->where('lines.order_id', $orderId)
                ->where(function ($query): void {
                    $query->whereNull('lines.invoice_id')
                        ->orWhere(function ($active): void {
                            $active->where('invoices.instruction_status', '!=', 'VOIDED')
                                ->whereNull('batches.voided_at');
                        });
                })
                ->exists();

        $historyId = null;
        if (Schema::hasTable('order_status_histories')) {
            $historyId = DB::table('order_status_histories')
                ->where('order_id', $orderId)
                ->where('to_status', OrderStatus::DELIVERED->value)
                ->orderByDesc('id')
                ->value('id');
            $historyId = $historyId !== null ? (int) $historyId : null;
        }

        $appliedBy = $row->applied_by !== null ? (int) $row->applied_by : null;
        if ($appliedBy === null || $appliedBy <= 0) {
            return $base + [
                'status' => 'blocked',
                'reason' => 'Applied row is missing applied_by.',
            ];
        }

        $now = now()->format('Y-m-d H:i:s');
        $payload = [
            'uuid' => $uuid,
            'courier_receipt_import_id' => (int) $row->courier_receipt_import_id,
            'courier_receipt_import_row_id' => $rowId,
            'order_id' => $orderId,
            'shipment_id' => $shipmentId,
            'courier_service_id' => $serviceId,
            'normalized_tracking_number' => $tracking,
            'gross_remittance_amount' => $gross,
            'courier_charge_amount' => $charge,
            'net_remittance_amount' => $net,
            'currency_code' => $currency,
            'business_date' => $this->dateString($row->remittance_business_date ?? null),
            'order_status_before' => OrderStatus::DISPATCHED->value,
            'order_status_after' => OrderStatus::DELIVERED->value,
            'order_status_history_id' => $historyId,
            'applied_by' => $appliedBy,
            'applied_at' => $this->dateTimeString($row->applied_at),
            'created_at' => $now,
            'updated_at' => $now,
        ];

        return $base + [
            'status' => 'candidate',
            'reason' => $claimed
                ? 'Valid recovery candidate; order already claimed by a reseller settlement line.'
                : 'Valid recovery candidate.',
            'settlement_claimed' => $claimed,
            'payload' => $payload,
        ];
    }

    private function assertSchema(): void
    {
        foreach ([
            'courier_remittance_applications',
            'courier_receipt_import_rows',
            'courier_receipt_imports',
            'orders',
            'shipments',
        ] as $table) {
            if (! Schema::hasTable($table)) {
                throw new RuntimeException('Required table missing: '.$table);
            }
        }
    }

    private function extractUuid(string $message): ?string
    {
        if (preg_match('/by remittance ([0-9a-fA-F-]{36})/', $message, $matches) !== 1) {
            return null;
        }

        return strtolower($matches[1]);
    }

    private function currency(mixed $code): ?string
    {
        $normalized = is_string($code) || is_numeric($code) ? strtoupper(trim((string) $code)) : '';

        return $normalized === '' ? null : $normalized;
    }

    private function moneyOrNull(mixed $amount): ?string
    {
        if ($amount === null || $amount === '') {
            return null;
        }

        if (is_int($amount) || is_float($amount)) {
            $amount = (string) $amount;
        }

        if (! is_string($amount) || preg_match('/^-?\d+(\.\d+)?$/', trim($amount)) !== 1) {
            throw new RuntimeException('Unreadable money amount encountered during remittance recovery planning.');
        }

        return bcadd(trim($amount), '0', 2);
    }

    private function moneyOrZero(mixed $amount): string
    {
        return $this->moneyOrNull($amount) ?? '0.00';
    }

    private function dateString(mixed $value): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        if (! is_string($value) && ! is_numeric($value)) {
            return null;
        }

        $date = substr(trim((string) $value), 0, 10);

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 ? $date : null;
    }

    private function dateTimeString(mixed $value): string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }

        $raw = trim((string) $value);
        if ($raw === '') {
            throw new RuntimeException('Applied row is missing applied_at.');
        }

        return $raw;
    }
}

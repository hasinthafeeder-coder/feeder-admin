<?php

namespace App\Services\LoadTest;

use App\Support\SimpleXlsxWriter;
use Feeder\Core\Enums\OrderStatus;
use Feeder\Core\Models\Company;
use Feeder\Core\Models\CourierReceiptImportRow;
use Feeder\Core\Models\CourierRemittanceApplication;
use Feeder\Core\Models\Order;
use Feeder\Core\Models\ResellerDebtObligation;
use Feeder\Core\Models\ResellerEarningObligation;
use Feeder\Core\Models\Shipment;
use Feeder\Core\Models\SupplierSettlementInvoiceLine;
use Feeder\Core\Models\User;
use Feeder\Core\Services\Courier\ReceiptImport\FardarInvoiceParser;
use Feeder\Core\Services\Courier\ReceiptImport\RoyalExpressInvoiceParser;
use Feeder\Core\Services\Courier\ReceiptImport\TransExpressInvoiceParser;
use Feeder\Core\Services\Settlement\ResellerSettlementFinancialCalculator;
use Feeder\Core\Support\MoneyNormalizer;
use Illuminate\Http\UploadedFile;
use RuntimeException;

/**
 * Read-only local helper: build native courier payment update files and a
 * financial audit for one LOADTEST reseller's DISPATCHED orders.
 *
 * Does not mutate orders, snapshots, remittances, settlements, or statuses.
 * Writes only files under the configured output directory.
 */
final class LoadTestCourierPaymentUpdateFileGenerator
{
    public const DEFAULT_COMPANY_NAME = 'LOADTEST oct2026a lk_filler';

    public const DEFAULT_SEED = 20261029;

    public const DEFAULT_DELIVERED_RATIO = 0.55;

    public const CLEAN_BATCH_RUN_LABEL_PREFIX = 'loadtest_cpu_clean';

    public function __construct(
        private readonly SimpleXlsxWriter $xlsxWriter,
        private readonly MoneyNormalizer $money,
        private readonly ResellerSettlementFinancialCalculator $settlementCalculator,
        private readonly RoyalExpressInvoiceParser $royalParser,
        private readonly TransExpressInvoiceParser $transExpressParser,
        private readonly FardarInvoiceParser $fardarParser,
        private readonly LoadTestOrderPlan $plan,
    ) {}

    public function assertSafeToRun(): void
    {
        $env = strtolower((string) config('app.env'));
        if (! in_array($env, ['local', 'testing'], true)) {
            throw new RuntimeException(
                'Refusing to run: APP_ENV must be "local" or "testing" (current: '.config('app.env').').'
            );
        }

        $connection = (string) config('database.default');
        $database = (string) config("database.connections.{$connection}.database");
        $host = strtolower((string) config("database.connections.{$connection}.host"));

        if ($database === '' || preg_match('/production|staging|(?:^|_|-)(?:prod|live)(?:$|_|-)/i', $database) === 1) {
            throw new RuntimeException(
                'Refusing to run: database name "'.$database.'" is missing or looks like production/staging.'
            );
        }

        $allowedHosts = ['127.0.0.1', 'localhost', 'mysql', 'mariadb', 'db', '::1'];
        if (! in_array($host, $allowedHosts, true) && ! str_ends_with($host, '.local')) {
            throw new RuntimeException(
                'Refusing to run: database host "'.$host.'" is not a recognized local development host.'
            );
        }
    }

    /**
     * Select DISPATCHED orders with strictly positive selling prices, excluding
     * intentional plan `negative_gross` markers. Does not mutate the database.
     *
     * @return array{
     *     company_id: int,
     *     dispatched_total: int,
     *     selected_order_ids: list<int>,
     *     selected_count: int,
     *     excluded_zero_or_mixed_price: int,
     *     excluded_intentional_negative_gross: int,
     *     excluded_other: int
     * }
     */
    public function selectCleanPositivePriceDispatchedOrderIds(int $companyId, string $runId = 'oct2026a'): array
    {
        $runId = $this->plan->assertRunId($runId);
        $specsBySequence = [];
        foreach ($this->plan->specs($runId) as $spec) {
            $specsBySequence[(int) $spec['sequence']] = $spec;
        }

        $orders = Order::query()
            ->where('reseller_company_id', $companyId)
            ->where('status', OrderStatus::DISPATCHED->value)
            ->with('items')
            ->orderBy('id')
            ->get();

        $selected = [];
        $excludedZeroOrMixed = 0;
        $excludedNegativeGross = 0;
        $excludedOther = 0;

        foreach ($orders as $order) {
            $legacy = trim((string) ($order->legacy_order_number ?? ''));
            $sequence = null;
            if (preg_match('/^LOADTEST:'.preg_quote($runId, '/').':(\d{5})$/', $legacy, $matches) === 1) {
                $sequence = (int) $matches[1];
            }

            $spec = $sequence !== null ? ($specsBySequence[$sequence] ?? null) : null;
            $payment = is_array($spec) ? (string) ($spec['payment'] ?? '') : '';

            if ($payment === 'negative_gross') {
                $excludedNegativeGross++;

                continue;
            }

            if ($order->items->isEmpty()) {
                $excludedOther++;

                continue;
            }

            $hasNonPositive = false;
            foreach ($order->items as $item) {
                $price = (float) ($item->getAttributes()['unit_selling_price'] ?? $item->unit_selling_price ?? 0);
                if ($price <= 0) {
                    $hasNonPositive = true;
                    break;
                }
            }

            if ($hasNonPositive) {
                $excludedZeroOrMixed++;

                continue;
            }

            $selected[] = (int) $order->id;
        }

        return [
            'company_id' => $companyId,
            'dispatched_total' => $orders->count(),
            'selected_order_ids' => $selected,
            'selected_count' => count($selected),
            'excluded_zero_or_mixed_price' => $excludedZeroOrMixed,
            'excluded_intentional_negative_gross' => $excludedNegativeGross,
            'excluded_other' => $excludedOther,
        ];
    }

    /**
     * @param  list<int>|null  $onlyOrderIds  When set, only these DISPATCHED order IDs are considered.
     * @return array<string, mixed>
     */
    public function generate(
        string $companyName = self::DEFAULT_COMPANY_NAME,
        string $outputDir = 'storage/app/testing/loadtest-oct2026a-lk-filler',
        int $seed = self::DEFAULT_SEED,
        float $deliveredRatio = self::DEFAULT_DELIVERED_RATIO,
        string $runLabelPrefix = 'loadtest_cpu',
        ?array $onlyOrderIds = null,
    ): array {
        $this->assertSafeToRun();

        if ($deliveredRatio <= 0.0 || $deliveredRatio >= 1.0) {
            throw new RuntimeException('delivered-ratio must be between 0 and 1 exclusive so both outcomes exist.');
        }

        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{2,60}$/', $runLabelPrefix) !== 1) {
            throw new RuntimeException(
                'run-label-prefix must be 3–61 characters and contain only letters, numbers, hyphens, and underscores.'
            );
        }

        $absoluteOutputDir = $this->resolveOutputDirectory($outputDir);
        $timestamp = now()->format('Ymd_His');
        $runLabel = $runLabelPrefix.'_'.$timestamp;

        $company = Company::query()->where('name', $companyName)->first();
        if (! $company instanceof Company) {
            throw new RuntimeException('Reseller company "'.$companyName.'" was not found.');
        }

        $owner = User::query()->find($company->owner_user_id);
        if (! $owner instanceof User) {
            throw new RuntimeException('Company '.$company->id.' has no owner user.');
        }

        $orderQuery = Order::query()
            ->where('reseller_company_id', $company->id)
            ->where('status', OrderStatus::DISPATCHED->value)
            ->with([
                'items',
                'paymentSubmissions',
                'shipment.courier',
                'shipment.service',
                'currency',
                'resellerDebtObligations',
            ])
            ->orderBy('id');

        if ($onlyOrderIds !== null) {
            $normalizedIds = array_values(array_unique(array_map('intval', $onlyOrderIds)));
            if ($normalizedIds === []) {
                throw new RuntimeException('onlyOrderIds was provided but empty; refusing to generate an empty courier batch.');
            }
            $orderQuery->whereIn('id', $normalizedIds);
        }

        $orders = $orderQuery->get();

        if ($onlyOrderIds !== null) {
            $requestedUnique = array_values(array_unique(array_map('intval', $onlyOrderIds)));
            if ($orders->count() !== count($requestedUnique)) {
                $found = $orders->pluck('id')->map(static fn ($id): int => (int) $id)->all();
                $missing = array_values(array_diff($requestedUnique, $found));
                throw new RuntimeException(
                    'Clean-batch selection referenced '.count($requestedUnique)
                    .' order IDs but only '.$orders->count()
                    .' DISPATCHED orders were loaded for company '.$company->id
                    .'. Missing/non-DISPATCHED example IDs: '.implode(',', array_slice($missing, 0, 10)).'.'
                );
            }
        }

        $orderIds = $orders->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        $trackings = $orders
            ->map(static fn (Order $order): string => trim((string) ($order->shipment?->tracking_number ?? '')))
            ->filter(static fn (string $tracking): bool => $tracking !== '')
            ->values()
            ->all();

        $existingRemittances = $orderIds === []
            ? collect()
            : CourierRemittanceApplication::query()
                ->whereIn('order_id', $orderIds)
                ->get()
                ->groupBy('order_id');

        $existingImportRows = $trackings === []
            ? collect()
            : CourierReceiptImportRow::query()
                ->whereIn('normalized_tracking_number', $trackings)
                ->get()
                ->groupBy('normalized_tracking_number');

        $earningObligations = $orderIds === []
            ? collect()
            : ResellerEarningObligation::query()
                ->whereIn('order_id', $orderIds)
                ->get()
                ->groupBy('order_id');

        $supplierSettlementLines = $orderIds === []
            ? collect()
            : SupplierSettlementInvoiceLine::query()
                ->whereIn('order_id', $orderIds)
                ->get()
                ->groupBy('order_id');

        mt_srand($seed);
        $eligible = [];
        $excluded = [];
        $auditRows = [];
        $critical = [];
        $warnings = [];
        $unverifiable = [];

        foreach ($orders as $order) {
            $shipment = $order->shipment;
            $tracking = trim((string) ($shipment?->tracking_number ?? ''));
            $courierCode = strtoupper((string) ($shipment?->courier?->code ?? ''));
            $currency = strtoupper(trim((string) (
                $order->currency_code_snapshot
                ?? $order->currency?->iso_code
                ?? ''
            )));
            $codRaw = $order->getAttributes()['customer_payable_amount']
                ?? $order->customer_payable_amount;
            $cod = $this->money->tryNormalizeNonNegative($codRaw);

            $audit = $this->auditOrder(
                $order,
                $shipment,
                $cod,
                $currency,
                $existingRemittances->get($order->id) ?? collect(),
                $existingImportRows->get($tracking) ?? collect(),
                $earningObligations->get($order->id) ?? collect(),
                $supplierSettlementLines->get($order->id) ?? collect(),
            );
            $auditRows[] = $audit['row'];
            array_push($critical, ...$audit['critical']);
            array_push($warnings, ...$audit['warnings']);
            array_push($unverifiable, ...$audit['unverifiable']);

            $excludeReasons = [];
            if ($shipment === null) {
                $excludeReasons[] = 'missing_shipment';
            }
            if ($tracking === '') {
                $excludeReasons[] = 'missing_waybill';
            }
            if ($courierCode === '' || ! in_array($courierCode, ['ROYAL', 'TRANSEXPRESS', 'FARDAR'], true)) {
                $excludeReasons[] = 'unsupported_or_missing_courier';
            }
            if ($cod === null) {
                $excludeReasons[] = 'invalid_or_missing_cod';
            }
            if (($existingRemittances->get($order->id) ?? collect())->isNotEmpty()) {
                $excludeReasons[] = 'existing_courier_remittance_application';
            }

            if ($excludeReasons !== []) {
                $excluded[] = [
                    'order_id' => (int) $order->id,
                    'order_number' => (string) $order->order_number,
                    'legacy_order_number' => (string) ($order->legacy_order_number ?? ''),
                    'waybill' => $tracking,
                    'courier' => $courierCode,
                    'currency' => $currency,
                    'stored_cod' => $cod,
                    'reasons' => $excludeReasons,
                ];

                continue;
            }

            $eligible[] = [
                'order' => $order,
                'shipment' => $shipment,
                'tracking' => $tracking,
                'courier' => $courierCode,
                'currency' => $currency,
                'cod' => $cod,
                'delivery_charge' => $this->resolveDeliveryCharge($order, $shipment),
            ];
        }

        if ($eligible === []) {
            throw new RuntimeException('No eligible DISPATCHED orders with valid waybills were found for '.$companyName.'.');
        }

        $outcomes = $this->assignOutcomes(count($eligible), $deliveredRatio);
        $byCourier = [];
        $manifestRows = [];
        $verification = [
            'delivered_rows' => 0,
            'returned_rows' => 0,
            'delivered_cod_exact_matches' => 0,
            'delivered_cod_mismatches' => [],
            'returned_cod_nonzero' => [],
        ];

        foreach ($eligible as $index => $row) {
            $outcome = $outcomes[$index];
            $invoiceStatus = $this->invoiceStatus($row['courier'], $outcome === 'DELIVERED');
            $generatedCod = $outcome === 'DELIVERED' ? $row['cod'] : '0.00';
            $generatedCharge = $outcome === 'DELIVERED' ? $row['delivery_charge'] : '0.00';

            if ($outcome === 'DELIVERED') {
                $verification['delivered_rows']++;
                if ($generatedCod === $row['cod']) {
                    $verification['delivered_cod_exact_matches']++;
                } else {
                    $verification['delivered_cod_mismatches'][] = [
                        'waybill' => $row['tracking'],
                        'stored_cod' => $row['cod'],
                        'generated_cod' => $generatedCod,
                    ];
                }
            } else {
                $verification['returned_rows']++;
                if ($generatedCod !== '0.00' && $generatedCod !== '0' && $generatedCod !== '') {
                    $verification['returned_cod_nonzero'][] = [
                        'waybill' => $row['tracking'],
                        'generated_cod' => $generatedCod,
                    ];
                }
            }

            $byCourier[$row['courier']][] = [
                'tracking' => $row['tracking'],
                'order_number' => (string) $row['order']->order_number,
                'order_id' => (int) $row['order']->id,
                'status' => $invoiceStatus,
                'outcome' => $outcome,
                'cod' => $generatedCod,
                'charge' => $generatedCharge,
                'currency' => $row['currency'],
                'seed_index' => $index,
            ];

            $manifestRows[] = [
                'seed' => (string) $seed,
                'seed_index' => (string) $index,
                'order_id' => (string) $row['order']->id,
                'order_number' => (string) $row['order']->order_number,
                'legacy_order_number' => (string) ($row['order']->legacy_order_number ?? ''),
                'waybill' => $row['tracking'],
                'courier_service' => $row['courier'],
                'assigned_outcome' => $outcome,
                'invoice_status' => $invoiceStatus,
                'currency' => $row['currency'],
                'stored_cod_amount' => $row['cod'],
                'generated_cod_amount' => $generatedCod,
                'generated_delivery_charge' => $generatedCharge,
                'stored_delivery_charge' => $row['delivery_charge'],
                'inclusion' => 'included',
                'exclusion_reason' => '',
            ];
        }

        foreach ($excluded as $row) {
            $manifestRows[] = [
                'seed' => (string) $seed,
                'seed_index' => '',
                'order_id' => (string) $row['order_id'],
                'order_number' => $row['order_number'],
                'legacy_order_number' => $row['legacy_order_number'],
                'waybill' => $row['waybill'],
                'courier_service' => $row['courier'],
                'assigned_outcome' => '',
                'invoice_status' => '',
                'currency' => $row['currency'],
                'stored_cod_amount' => $row['stored_cod'] ?? '',
                'generated_cod_amount' => '',
                'generated_delivery_charge' => '',
                'stored_delivery_charge' => '',
                'inclusion' => 'excluded',
                'exclusion_reason' => implode('|', $row['reasons']),
            ];
        }

        $files = [];
        $parseChecks = [];
        foreach ($byCourier as $courierCode => $rows) {
            $matrix = [$this->headersFor($courierCode)];
            foreach ($rows as $i => $payload) {
                $matrix[] = $this->invoiceDataRow(
                    $courierCode,
                    $payload['tracking'],
                    $payload['order_number'],
                    $payload['status'],
                    $i + 1,
                    $payload['cod'],
                    $payload['charge'],
                    $payload['currency'],
                );
            }

            $path = $this->writeInvoiceFile($absoluteOutputDir, $courierCode, $runLabel, $matrix);
            $parseChecks[$courierCode] = $this->parseCheck($courierCode, $path, $rows);
            $files[$courierCode] = [
                'path' => $path,
                'row_count' => count($rows),
                'delivered_rows' => count(array_filter($rows, static fn (array $r): bool => $r['outcome'] === 'DELIVERED')),
                'returned_rows' => count(array_filter($rows, static fn (array $r): bool => $r['outcome'] === 'RETURNED')),
            ];
        }

        $verification['both_outcomes_represented'] =
            $verification['delivered_rows'] > 0 && $verification['returned_rows'] > 0;
        $verification['all_delivered_cod_exact'] =
            $verification['delivered_rows'] > 0
            && $verification['delivered_cod_exact_matches'] === $verification['delivered_rows']
            && $verification['delivered_cod_mismatches'] === [];
        $verification['all_returned_cod_zero'] = $verification['returned_cod_nonzero'] === [];
        $verification['parse_checks'] = $parseChecks;

        $manifestPath = $absoluteOutputDir.DIRECTORY_SEPARATOR.'manifest_'.$runLabel.'.csv';
        $this->writeCsvAssoc($manifestPath, $manifestRows, [
            'seed',
            'seed_index',
            'order_id',
            'order_number',
            'legacy_order_number',
            'waybill',
            'courier_service',
            'assigned_outcome',
            'invoice_status',
            'currency',
            'stored_cod_amount',
            'generated_cod_amount',
            'generated_delivery_charge',
            'stored_delivery_charge',
            'inclusion',
            'exclusion_reason',
        ]);

        $auditSummary = $this->summarizeAudit($auditRows, $critical, $warnings, $unverifiable);
        $auditPath = $absoluteOutputDir.DIRECTORY_SEPARATOR.'financial_audit_'.$runLabel.'.json';
        $criticalPath = $absoluteOutputDir.DIRECTORY_SEPARATOR.'critical_inconsistencies_'.$runLabel.'.json';
        $warningsPath = $absoluteOutputDir.DIRECTORY_SEPARATOR.'warnings_'.$runLabel.'.json';
        $unverifiablePath = $absoluteOutputDir.DIRECTORY_SEPARATOR.'unverifiable_'.$runLabel.'.json';
        $summaryPath = $absoluteOutputDir.DIRECTORY_SEPARATOR.'summary_'.$runLabel.'.json';
        $orderAuditCsvPath = $absoluteOutputDir.DIRECTORY_SEPARATOR.'order_financial_audit_'.$runLabel.'.csv';

        $this->writeJson($auditPath, [
            'generated_at' => now()->toIso8601String(),
            'seed' => $seed,
            'reseller' => [
                'company_id' => (int) $company->id,
                'company_name' => (string) $company->name,
                'owner_user_id' => (int) $owner->id,
                'owner_email' => (string) $owner->email,
            ],
            'summary' => $auditSummary,
            'orders' => $auditRows,
        ]);
        $this->writeJson($criticalPath, $critical);
        $this->writeJson($warningsPath, $warnings);
        $this->writeJson($unverifiablePath, $unverifiable);
        $this->writeCsvAssoc($orderAuditCsvPath, $auditRows, array_keys($auditRows[0] ?? [
            'order_id' => '',
        ]));

        $summary = [
            'generated_at' => now()->toIso8601String(),
            'environment' => [
                'app_env' => config('app.env'),
                'database' => config('database.connections.'.config('database.default').'.database'),
                'host' => config('database.connections.'.config('database.default').'.host'),
            ],
            'reseller' => [
                'company_id' => (int) $company->id,
                'company_name' => (string) $company->name,
                'owner_user_id' => (int) $owner->id,
                'owner_email' => (string) $owner->email,
            ],
            'seed' => $seed,
            'delivered_ratio_target' => $deliveredRatio,
            'run_label' => $runLabel,
            'run_label_prefix' => $runLabelPrefix,
            'only_order_ids_filter_applied' => $onlyOrderIds !== null,
            'dispatched_orders_found' => $orders->count(),
            'eligible_included' => count($eligible),
            'excluded_count' => count($excluded),
            'excluded' => $excluded,
            'outcome_counts' => [
                'DELIVERED' => $verification['delivered_rows'],
                'RETURNED' => $verification['returned_rows'],
            ],
            'files' => $files,
            'manifest_path' => $manifestPath,
            'audit_path' => $auditPath,
            'order_audit_csv_path' => $orderAuditCsvPath,
            'critical_path' => $criticalPath,
            'warnings_path' => $warningsPath,
            'unverifiable_path' => $unverifiablePath,
            'verification' => $verification,
            'mutated_database' => false,
            'imported_files' => false,
            'notes' => array_values(array_filter([
                'Files are for manual Admin Courier Payment Update import only.',
                'Native parsers store remittance evidence from Collected COD / Delivery Charge columns; confirmation uses Feeder order rules for status transitions.',
                'RETURNED rows use COD 0.00 and are excluded from remittance COD totals by existing import rules.',
                'No orders, snapshots, remittances, or settlements were modified.',
                $onlyOrderIds !== null
                    ? 'Order allowlist filter applied (clean positive-price batch); accidental zero-price and intentional negative_gross orders were not included.'
                    : null,
            ])),
        ];
        $this->writeJson($summaryPath, $summary);

        $readmePath = $absoluteOutputDir.DIRECTORY_SEPARATOR.'README_'.$runLabel.'.txt';
        file_put_contents($readmePath, $this->readme($summary));

        $summary['readme_path'] = $readmePath;
        $summary['summary_path'] = $summaryPath;

        return $summary;
    }

    /**
     * @param  \Illuminate\Support\Collection<int, mixed>  $remittances
     * @param  \Illuminate\Support\Collection<int, mixed>  $importRows
     * @param  \Illuminate\Support\Collection<int, mixed>  $earnings
     * @param  \Illuminate\Support\Collection<int, mixed>  $supplierLines
     * @return array{row: array<string, mixed>, critical: list<array<string, mixed>>, warnings: list<array<string, mixed>>, unverifiable: list<array<string, mixed>>}
     */
    private function auditOrder(
        Order $order,
        ?Shipment $shipment,
        ?string $cod,
        string $currency,
        $remittances,
        $importRows,
        $earnings,
        $supplierLines,
    ): array {
        $critical = [];
        $warnings = [];
        $unverifiable = [];
        $orderRef = (string) $order->order_number;

        $itemDetails = [];
        $supplierPayable = 0.0;
        $supplierPayableComplete = true;
        $commissionFromItems = 0.0;
        $commissionComplete = true;
        $recalculatedSubtotal = 0.0;

        foreach ($order->items as $item) {
            $qty = (int) $item->quantity;
            $unitCostRaw = $item->getAttributes()['unit_cost_snapshot'] ?? $item->unit_cost_snapshot;
            $unitCost = $this->money->tryNormalizeNonNegative($unitCostRaw);
            $unitCommissionRaw = $item->getAttributes()['unit_company_commission_snapshot']
                ?? $item->unit_company_commission_snapshot;
            $unitCommission = $this->money->tryNormalizeNonNegative($unitCommissionRaw);
            $lineSelling = $this->money->tryNormalizeNonNegative(
                $item->getAttributes()['line_selling_total'] ?? $item->line_selling_total
            );

            if ($unitCost === null) {
                $supplierPayableComplete = false;
                $critical[] = [
                    'order_number' => $orderRef,
                    'code' => 'MISSING_OR_INVALID_UNIT_COST_SNAPSHOT',
                    'detail' => 'order_item '.$item->id.' unit_cost_snapshot is missing, zero-invalid, or non-numeric.',
                ];
            } else {
                $supplierPayable = round($supplierPayable + ((float) $unitCost * $qty), 2);
                if ((float) $unitCost === 0.0) {
                    $warnings[] = [
                        'order_number' => $orderRef,
                        'code' => 'ZERO_UNIT_COST_SNAPSHOT',
                        'detail' => 'order_item '.$item->id.' has unit_cost_snapshot 0.00.',
                    ];
                }
            }

            if ($unitCommission === null) {
                $commissionComplete = false;
                $critical[] = [
                    'order_number' => $orderRef,
                    'code' => 'MISSING_OR_INVALID_UNIT_COMPANY_COMMISSION_SNAPSHOT',
                    'detail' => 'order_item '.$item->id.' unit_company_commission_snapshot is missing or invalid.',
                ];
            } else {
                $commissionFromItems = round($commissionFromItems + ((float) $unitCommission * $qty), 2);
            }

            if ($lineSelling !== null) {
                $recalculatedSubtotal = round($recalculatedSubtotal + (float) $lineSelling, 2);
            }

            $itemDetails[] = [
                'order_item_id' => (int) $item->id,
                'product_id' => $item->product_id,
                'product_variant_id' => $item->product_variant_id,
                'product_name_snapshot' => $item->product_name_snapshot,
                'variant_name_snapshot' => $item->variant_name_snapshot,
                'quantity' => $qty,
                'unit_selling_price' => (string) ($item->getAttributes()['unit_selling_price'] ?? $item->unit_selling_price),
                'line_selling_total' => (string) ($item->getAttributes()['line_selling_total'] ?? $item->line_selling_total),
                'unit_cost_snapshot' => $unitCost,
                'line_supplier_payable' => $unitCost === null ? null : number_format(((float) $unitCost) * $qty, 2, '.', ''),
                'unit_company_commission_snapshot' => $unitCommission,
            ];
        }

        if ($order->items->isEmpty()) {
            $critical[] = [
                'order_number' => $orderRef,
                'code' => 'NO_ORDER_ITEMS',
                'detail' => 'Order has no items.',
            ];
            $supplierPayableComplete = false;
            $commissionComplete = false;
        }

        $discount = $this->money->tryNormalizeNonNegative(
            $order->getAttributes()['discount_amount'] ?? $order->discount_amount
        ) ?? '0.00';
        $courierFee = $this->money->tryNormalizeNonNegative(
            $order->getAttributes()['courier_fee_amount'] ?? $order->courier_fee_amount
        ) ?? '0.00';
        $itemsSubtotalStored = $this->money->tryNormalizeNonNegative(
            $order->getAttributes()['items_subtotal'] ?? $order->items_subtotal
        );
        $expectedCod = number_format(
            ((float) ($itemsSubtotalStored ?? number_format($recalculatedSubtotal, 2, '.', '')))
            - (float) $discount
            + (float) $courierFee,
            2,
            '.',
            ''
        );

        $codConsistent = $cod !== null && $cod === $expectedCod;
        if ($cod === null) {
            $critical[] = [
                'order_number' => $orderRef,
                'code' => 'MISSING_COD',
                'detail' => 'customer_payable_amount is missing or invalid.',
            ];
        } elseif (! $codConsistent) {
            $critical[] = [
                'order_number' => $orderRef,
                'code' => 'COD_INCONSISTENT_WITH_TOTALS',
                'detail' => 'stored COD '.$cod.' != items_subtotal - discount + courier_fee ('.$expectedCod.').',
            ];
        }

        if ($itemsSubtotalStored !== null
            && number_format($recalculatedSubtotal, 2, '.', '') !== $itemsSubtotalStored
            && $order->items->isNotEmpty()
        ) {
            $warnings[] = [
                'order_number' => $orderRef,
                'code' => 'ITEMS_SUBTOTAL_MISMATCH',
                'detail' => 'stored items_subtotal '.$itemsSubtotalStored
                    .' != sum(line_selling_total) '.number_format($recalculatedSubtotal, 2, '.', ''),
            ];
        }

        $serviceChargeRaw = $order->getAttributes()['reseller_service_charge_snapshot']
            ?? $order->reseller_service_charge_snapshot;
        $serviceCharge = $serviceChargeRaw === null || $serviceChargeRaw === ''
            ? null
            : $this->money->tryNormalizeNonNegative($serviceChargeRaw);
        if ($serviceChargeRaw === null || $serviceChargeRaw === '') {
            $unverifiable[] = [
                'order_number' => $orderRef,
                'code' => 'SERVICE_CHARGE_SNAPSHOT_ABSENT',
                'detail' => 'reseller_service_charge_snapshot is null; historical default at creation time cannot be reconstructed conclusively from the order row alone.',
            ];
        } elseif ($serviceCharge === null) {
            $critical[] = [
                'order_number' => $orderRef,
                'code' => 'INVALID_SERVICE_CHARGE_SNAPSHOT',
                'detail' => 'reseller_service_charge_snapshot is present but not a valid non-negative amount.',
            ];
        }

        $resellerCourierChargeRaw = $order->getAttributes()['reseller_courier_charge_snapshot']
            ?? $order->reseller_courier_charge_snapshot;
        $resellerCourierCharge = $resellerCourierChargeRaw === null || $resellerCourierChargeRaw === ''
            ? null
            : $this->money->tryNormalizeNonNegative($resellerCourierChargeRaw);
        if ($resellerCourierChargeRaw === null || $resellerCourierChargeRaw === '') {
            $unverifiable[] = [
                'order_number' => $orderRef,
                'code' => 'RESELLER_COURIER_CHARGE_SNAPSHOT_ABSENT',
                'detail' => 'reseller_courier_charge_snapshot is null; settlement courier charge source is incomplete on the order.',
            ];
        }

        $shipmentCourierFee = $shipment === null
            ? null
            : $this->money->tryNormalizeNonNegative(
                $shipment->getAttributes()['courier_fee_snapshot'] ?? $shipment->courier_fee_snapshot
            );

        $companyCommissionAmount = $this->money->tryNormalizeNonNegative(
            $order->getAttributes()['company_commission_amount'] ?? $order->company_commission_amount
        );
        if ($commissionComplete && $companyCommissionAmount !== null
            && $companyCommissionAmount !== number_format($commissionFromItems, 2, '.', '')
        ) {
            $warnings[] = [
                'order_number' => $orderRef,
                'code' => 'COMPANY_COMMISSION_AMOUNT_MISMATCH',
                'detail' => 'orders.company_commission_amount '.$companyCommissionAmount
                    .' != sum(unit_company_commission_snapshot × qty) '
                    .number_format($commissionFromItems, 2, '.', ''),
            ];
        }

        $settlement = $this->settlementCalculator->calculateGrossResellerProfitBeforeDebt($order);
        if ($settlement['calculable'] && $settlement['gross_reseller_profit'] !== null
            && (float) $settlement['gross_reseller_profit'] < 0
        ) {
            $critical[] = [
                'order_number' => $orderRef,
                'code' => 'NEGATIVE_GROSS_RESELLER_PROFIT',
                'detail' => 'Gross reseller profit before debt is '.$settlement['gross_reseller_profit']
                    .' (COD '.$settlement['cod_amount']
                    .' − supplier '.$settlement['supplier_cost']
                    .' − courier '.$settlement['courier_charge']
                    .' − service '.$settlement['service_charge']
                    .' − commission '.$settlement['company_commission'].').',
            ];
        } elseif (! $settlement['calculable']) {
            $warnings[] = [
                'order_number' => $orderRef,
                'code' => 'SETTLEMENT_NOT_CALCULABLE',
                'detail' => 'exclusion='.($settlement['exclusion_code'] ?? 'unknown')
                    .'; missing='.implode(',', $settlement['missing']),
            ];
        }

        $eligiblePayment = $this->settlementCalculator->resolveEligibleOrderAmount($order);
        if ($supplierPayableComplete
            && $eligiblePayment['calculable']
            && $eligiblePayment['amount'] !== null
            && $supplierPayable > (float) $eligiblePayment['amount']
        ) {
            $critical[] = [
                'order_number' => $orderRef,
                'code' => 'SUPPLIER_PAYABLE_EXCEEDS_COD',
                'detail' => 'supplier payable '.number_format($supplierPayable, 2, '.', '')
                    .' exceeds eligible amount '.$eligiblePayment['amount']
                    .' (source='.($eligiblePayment['source'] ?? 'unknown').').',
            ];
        }

        if ($currency !== '' && ! in_array($currency, ['LKR', 'MYR'], true)) {
            $warnings[] = [
                'order_number' => $orderRef,
                'code' => 'UNEXPECTED_CURRENCY',
                'detail' => 'currency_code_snapshot/iso is '.$currency.'.',
            ];
        }

        if ($remittances->count() > 1) {
            $critical[] = [
                'order_number' => $orderRef,
                'code' => 'DUPLICATE_REMITTANCE_APPLICATIONS',
                'detail' => $remittances->count().' courier remittance applications exist.',
            ];
        }

        if ($earnings->count() > 1) {
            $warnings[] = [
                'order_number' => $orderRef,
                'code' => 'MULTIPLE_EARNING_OBLIGATIONS',
                'detail' => $earnings->count().' reseller earning obligations exist while order is still DISPATCHED.',
            ];
        } elseif ($earnings->count() === 1) {
            $warnings[] = [
                'order_number' => $orderRef,
                'code' => 'EARNING_OBLIGATION_WHILE_DISPATCHED',
                'detail' => 'Reseller earning obligation exists before courier payment confirmation.',
            ];
        }

        if ($supplierLines->isNotEmpty()) {
            $warnings[] = [
                'order_number' => $orderRef,
                'code' => 'SUPPLIER_SETTLEMENT_LINE_WHILE_DISPATCHED',
                'detail' => $supplierLines->count().' supplier settlement invoice line(s) exist for a DISPATCHED order.',
            ];
        }

        $debts = $order->resellerDebtObligations;
        $debtSummary = [];
        foreach ($debts as $debt) {
            /** @var ResellerDebtObligation $debt */
            $type = $debt->obligation_type instanceof \BackedEnum
                ? $debt->obligation_type->value
                : (string) $debt->obligation_type;
            $original = (string) ($debt->getAttributes()['original_amount'] ?? $debt->original_amount ?? '');
            $outstanding = (string) ($debt->getAttributes()['outstanding_amount'] ?? $debt->outstanding_amount ?? '');
            $debtSummary[] = [
                'id' => (int) $debt->id,
                'type' => $type,
                'original_amount' => $original,
                'outstanding_amount' => $outstanding,
                'source_type' => (string) ($debt->source_type ?? ''),
            ];
            // Return fines / debts are not company income unless an explicit rule says so.
            $unverifiable[] = [
                'order_number' => $orderRef,
                'code' => 'DEBT_ACCOUNTING_TREATMENT',
                'detail' => 'Debt obligation '.$debt->id.' type '.$type
                    .' original '.$original.' outstanding '.$outstanding
                    .' recorded; not classified as company income in this audit.',
            ];
        }

        if ($importRows->isNotEmpty()) {
            $warnings[] = [
                'order_number' => $orderRef,
                'code' => 'PRIOR_IMPORT_ROWS_FOR_WAYBILL',
                'detail' => $importRows->count()
                    .' prior courier_receipt_import_rows reference this waybill (preview/history only; no remittance application found unless separately flagged).',
            ];
        }

        $row = [
            'order_id' => (int) $order->id,
            'order_number' => $orderRef,
            'legacy_order_number' => (string) ($order->legacy_order_number ?? ''),
            'status' => OrderStatus::DISPATCHED->value,
            'currency' => $currency,
            'waybill' => trim((string) ($shipment?->tracking_number ?? '')),
            'courier' => strtoupper((string) ($shipment?->courier?->code ?? '')),
            'item_count' => $order->items->count(),
            'items_json' => json_encode($itemDetails, JSON_UNESCAPED_SLASHES),
            'stored_cod' => $cod,
            'expected_cod_from_totals' => $expectedCod,
            'cod_consistent_with_totals' => $codConsistent ? 'yes' : 'no',
            'items_subtotal' => $itemsSubtotalStored,
            'discount_amount' => $discount,
            'courier_fee_amount' => $courierFee,
            'reseller_service_charge_snapshot' => $serviceCharge,
            'reseller_courier_charge_snapshot' => $resellerCourierCharge,
            'shipment_courier_fee_snapshot' => $shipmentCourierFee,
            'company_commission_amount' => $companyCommissionAmount,
            'company_commission_from_items' => $commissionComplete
                ? number_format($commissionFromItems, 2, '.', '')
                : null,
            'supplier_payable' => $supplierPayableComplete
                ? number_format($supplierPayable, 2, '.', '')
                : null,
            'settlement_calculable' => $settlement['calculable'] ? 'yes' : 'no',
            'settlement_gross_reseller_profit' => $settlement['gross_reseller_profit'],
            'settlement_exclusion_code' => $settlement['exclusion_code'],
            'settlement_missing' => implode(',', $settlement['missing']),
            'remittance_application_count' => $remittances->count(),
            'prior_import_row_count' => $importRows->count(),
            'earning_obligation_count' => $earnings->count(),
            'supplier_settlement_line_count' => $supplierLines->count(),
            'debt_obligation_count' => $debts->count(),
            'debt_obligations_json' => json_encode($debtSummary, JSON_UNESCAPED_SLASHES),
            'return_penalty_amount' => (string) ($order->getAttributes()['return_penalty_amount'] ?? ''),
        ];

        return [
            'row' => $row,
            'critical' => $critical,
            'warnings' => $warnings,
            'unverifiable' => $unverifiable,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $auditRows
     * @param  list<array<string, mixed>>  $critical
     * @param  list<array<string, mixed>>  $warnings
     * @param  list<array<string, mixed>>  $unverifiable
     * @return array<string, mixed>
     */
    private function summarizeAudit(array $auditRows, array $critical, array $warnings, array $unverifiable): array
    {
        $codTotal = '0.00';
        $supplierTotal = '0.00';
        $currencyCounts = [];
        $courierCounts = [];
        $calculable = 0;
        $notCalculable = 0;
        $negativeGross = 0;

        foreach ($auditRows as $row) {
            $currency = (string) ($row['currency'] ?? '');
            $courier = (string) ($row['courier'] ?? '');
            $currencyCounts[$currency] = ($currencyCounts[$currency] ?? 0) + 1;
            $courierCounts[$courier] = ($courierCounts[$courier] ?? 0) + 1;
            if (($row['stored_cod'] ?? null) !== null && $row['stored_cod'] !== '') {
                $codTotal = function_exists('bcadd')
                    ? bcadd($codTotal, (string) $row['stored_cod'], 2)
                    : number_format(((float) $codTotal) + ((float) $row['stored_cod']), 2, '.', '');
            }
            if (($row['supplier_payable'] ?? null) !== null && $row['supplier_payable'] !== '') {
                $supplierTotal = function_exists('bcadd')
                    ? bcadd($supplierTotal, (string) $row['supplier_payable'], 2)
                    : number_format(((float) $supplierTotal) + ((float) $row['supplier_payable']), 2, '.', '');
            }
            if (($row['settlement_calculable'] ?? '') === 'yes') {
                $calculable++;
            } else {
                $notCalculable++;
            }
            if (($row['settlement_gross_reseller_profit'] ?? null) !== null
                && (float) $row['settlement_gross_reseller_profit'] < 0
            ) {
                $negativeGross++;
            }
        }

        $criticalByCode = [];
        foreach ($critical as $item) {
            $code = (string) ($item['code'] ?? 'UNKNOWN');
            $criticalByCode[$code] = ($criticalByCode[$code] ?? 0) + 1;
        }

        return [
            'order_count' => count($auditRows),
            'currency_counts' => $currencyCounts,
            'courier_counts' => $courierCounts,
            'stored_cod_total' => $codTotal,
            'supplier_payable_total' => $supplierTotal,
            'settlement_calculable_count' => $calculable,
            'settlement_not_calculable_count' => $notCalculable,
            'negative_gross_reseller_profit_count' => $negativeGross,
            'critical_count' => count($critical),
            'warning_count' => count($warnings),
            'unverifiable_count' => count($unverifiable),
            'critical_by_code' => $criticalByCode,
        ];
    }

    /**
     * @return list<'DELIVERED'|'RETURNED'>
     */
    private function assignOutcomes(int $count, float $deliveredRatio): array
    {
        $deliveredTarget = (int) round($count * $deliveredRatio);
        $deliveredTarget = max(1, min($count - 1, $deliveredTarget));

        $outcomes = array_fill(0, $deliveredTarget, 'DELIVERED');
        $outcomes = array_merge($outcomes, array_fill(0, $count - $deliveredTarget, 'RETURNED'));

        // Fisher–Yates with mt_rand after mt_srand($seed).
        for ($i = $count - 1; $i > 0; $i--) {
            $j = mt_rand(0, $i);
            [$outcomes[$i], $outcomes[$j]] = [$outcomes[$j], $outcomes[$i]];
        }

        return $outcomes;
    }

    private function resolveDeliveryCharge(Order $order, Shipment $shipment): string
    {
        $source = $shipment->getAttributes()['courier_fee_snapshot']
            ?? $shipment->courier_fee_snapshot
            ?? $order->getAttributes()['courier_fee_amount']
            ?? $order->courier_fee_amount
            ?? '0';

        return $this->money->tryNormalizeNonNegative($source) ?? '0.00';
    }

    /**
     * @return list<string>
     */
    private function headersFor(string $code): array
    {
        return match ($code) {
            'ROYAL' => [
                'Waybill Number',
                'Order Number',
                'Customer Business',
                'Customer Name',
                'Customer Email',
                'COD',
                'Collected COD',
                'Delivery Charge',
                'Net Weight',
                'Destination Warehouse',
                'Description',
                'Status',
                'Currency',
            ],
            'TRANSEXPRESS' => [
                'Order Date',
                'Waybill ID',
                'Order No',
                'Invoice No',
                'VAT Percentage',
                'Commission Percentage',
                'Collected COD',
                'Delivery Charge',
                'Total Commission',
                'Payable',
                'Weight',
                'Order Status',
                'Currency',
            ],
            'FARDAR' => [
                'Waybill ID',
                'Order ID',
                'Weight (kg)',
                'Client',
                'Order Date',
                'Last Scan Date',
                'Parcel Descp',
                'Delivered By',
                'Delivery Status',
                'Amount',
                'Delivery Fee',
                'COD Commission',
                'Return Fee',
                'Currency',
            ],
            default => throw new RuntimeException('Unsupported courier code: '.$code),
        };
    }

    /**
     * @return list<string>
     */
    private function invoiceDataRow(
        string $code,
        string $waybill,
        string $invoiceOrderId,
        string $status,
        int $seed,
        string $codAmount,
        string $deliveryCharge,
        string $currency,
    ): array {
        return match ($code) {
            'ROYAL' => [
                $waybill,
                $invoiceOrderId,
                'LOADTEST Business',
                'LOADTEST Name',
                'loadtest@example.invalid',
                $codAmount,
                $codAmount,
                $deliveryCharge,
                '0.5',
                'Colombo',
                'LOADTEST parcel '.$seed,
                $status,
                $currency,
            ],
            'TRANSEXPRESS' => [
                now()->subDays(3)->format('Y-m-d H:i:s'),
                $waybill,
                $invoiceOrderId,
                'TRA-LT-'.$seed,
                '0',
                '0',
                $codAmount,
                $deliveryCharge,
                '0',
                '0',
                '0.5',
                $status,
                $currency,
            ],
            'FARDAR' => [
                $waybill,
                $invoiceOrderId,
                '1',
                'LOADTEST Client (0)',
                ' '.now()->subDays(5)->format('Y-m-d H:i:s'),
                ' '.now()->subDay()->format('Y-m-d H:i:s'),
                '"LOADTEST" Test Parcel '.$seed,
                'LOADTEST Agent (0)',
                $status,
                $codAmount,
                $deliveryCharge,
                '0',
                '0.00',
                $currency,
            ],
            default => throw new RuntimeException('Unsupported courier code: '.$code),
        };
    }

    private function invoiceStatus(string $code, bool $delivered): string
    {
        if ($delivered) {
            return match ($code) {
                'ROYAL' => 'DELIVERED',
                'TRANSEXPRESS', 'FARDAR' => 'Delivered',
                default => 'Delivered',
            };
        }

        return match ($code) {
            'ROYAL' => 'RETURNED TO MERCHANT',
            'TRANSEXPRESS' => 'Returned',
            'FARDAR' => 'Returned',
            default => 'Returned',
        };
    }

    /**
     * @param  list<list<string>>  $matrix
     */
    private function writeInvoiceFile(string $outputDir, string $code, string $runLabel, array $matrix): string
    {
        $filename = match ($code) {
            'ROYAL' => 'royal_express_invoice_'.$runLabel.'.xlsx',
            'TRANSEXPRESS' => 'transexpress_invoice_'.$runLabel.'.xlsx',
            'FARDAR' => 'fardar_invoice_'.$runLabel.'.csv',
            default => throw new RuntimeException('Unsupported courier code: '.$code),
        };

        $path = $outputDir.DIRECTORY_SEPARATOR.$filename;
        if ($code === 'FARDAR') {
            $this->writeMatrixCsv($path, $matrix);
        } else {
            $this->xlsxWriter->write($path, ['Invoice' => $matrix]);
        }

        return $path;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private function parseCheck(string $code, string $path, array $rows): array
    {
        $parser = match ($code) {
            'ROYAL' => $this->royalParser,
            'TRANSEXPRESS' => $this->transExpressParser,
            'FARDAR' => $this->fardarParser,
            default => throw new RuntimeException('Unsupported courier code: '.$code),
        };

        $upload = new UploadedFile($path, basename($path), null, null, true);
        $parsed = $parser->parse($upload);

        $deliveredParsed = 0;
        $returnedParsed = 0;
        $codMismatches = [];
        $returnedNonZero = [];

        $byTracking = [];
        foreach ($rows as $row) {
            $byTracking[$row['tracking']] = $row;
        }

        foreach ($parsed['rows'] as $parsedRow) {
            $tracking = trim((string) ($parsedRow['tracking_number'] ?? ''));
            $outcome = $parsedRow['report_outcome'] ?? null;
            $expected = $byTracking[$tracking] ?? null;
            if ($outcome === 'DELIVERED') {
                $deliveredParsed++;
                $gross = $parsedRow['remittance_gross'] ?? null;
                if ($expected !== null && (string) $gross !== (string) $expected['cod']) {
                    $codMismatches[] = [
                        'waybill' => $tracking,
                        'expected' => $expected['cod'],
                        'parsed_remittance_gross' => $gross,
                    ];
                }
            } elseif ($outcome === 'RETURNED') {
                $returnedParsed++;
                $gross = $parsedRow['remittance_gross'] ?? null;
                if ($gross !== null && trim((string) $gross) !== '' && (float) $gross !== 0.0) {
                    $returnedNonZero[] = [
                        'waybill' => $tracking,
                        'parsed_remittance_gross' => $gross,
                    ];
                }
            }
        }

        return [
            'format_id' => $parser->formatId(),
            'parsed_row_count' => count($parsed['rows']),
            'expected_row_count' => count($rows),
            'delivered_parsed' => $deliveredParsed,
            'returned_parsed' => $returnedParsed,
            'delivered_cod_mismatches_after_parse' => $codMismatches,
            'returned_nonzero_cod_after_parse' => $returnedNonZero,
            'ok' => count($parsed['rows']) === count($rows)
                && $codMismatches === []
                && $returnedNonZero === []
                && $deliveredParsed > 0
                && $returnedParsed > 0,
        ];
    }

    /**
     * @param  list<list<string>>  $matrix
     */
    private function writeMatrixCsv(string $path, array $matrix): void
    {
        $handle = fopen($path, 'wb');
        if ($handle === false) {
            throw new RuntimeException('Unable to write CSV at '.$path);
        }

        try {
            foreach ($matrix as $row) {
                fputcsv($handle, $row);
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  list<string>  $headers
     */
    private function writeCsvAssoc(string $path, array $rows, array $headers): void
    {
        $handle = fopen($path, 'wb');
        if ($handle === false) {
            throw new RuntimeException('Unable to write CSV at '.$path);
        }

        try {
            fputcsv($handle, $headers);
            foreach ($rows as $row) {
                $line = [];
                foreach ($headers as $header) {
                    $value = $row[$header] ?? '';
                    if (is_bool($value)) {
                        $value = $value ? 'yes' : 'no';
                    }
                    if (is_array($value)) {
                        $value = json_encode($value, JSON_UNESCAPED_SLASHES);
                    }
                    $line[] = $value;
                }
                fputcsv($handle, $line);
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param  array<string, mixed>|list<mixed>  $payload
     */
    private function writeJson(string $path, array $payload): void
    {
        file_put_contents(
            $path,
            json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n"
        );
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    private function readme(array $summary): string
    {
        $lines = [
            'LOADTEST Courier Payment Update — local test files (read-only generation)',
            '=======================================================================',
            'Reseller: '.$summary['reseller']['company_name']
                .' (company_id='.$summary['reseller']['company_id']
                .', owner='.$summary['reseller']['owner_email'].')',
            'Seed: '.$summary['seed'],
            'Dispatched orders found: '.$summary['dispatched_orders_found'],
            'Eligible included: '.$summary['eligible_included'],
            'Excluded: '.$summary['excluded_count'],
            'Outcomes: DELIVERED='.$summary['outcome_counts']['DELIVERED']
                .' RETURNED='.$summary['outcome_counts']['RETURNED'],
            '',
            'Database was NOT mutated. Files were NOT imported.',
            '',
            'Import each invoice under Admin → Courier Payment Update for the matching courier service:',
        ];

        foreach ($summary['files'] as $code => $file) {
            $lines[] = '  '.$code.' → '.basename((string) $file['path'])
                .' (rows='.$file['row_count']
                .', delivered='.$file['delivered_rows']
                .', returned='.$file['returned_rows'].')';
        }

        $lines[] = '';
        $lines[] = 'Manifest: '.basename((string) $summary['manifest_path']);
        $lines[] = 'Financial audit: '.basename((string) $summary['audit_path']);

        return implode("\n", $lines)."\n";
    }

    private function resolveOutputDirectory(string $outputDir): string
    {
        if (str_starts_with($outputDir, DIRECTORY_SEPARATOR)
            || preg_match('/^[A-Za-z]:[\\\\\\/]/', $outputDir) === 1
        ) {
            $absolute = $outputDir;
        } else {
            $absolute = base_path($outputDir);
        }

        if (! is_dir($absolute) && ! mkdir($absolute, 0755, true) && ! is_dir($absolute)) {
            throw new RuntimeException('Unable to create output directory: '.$absolute);
        }

        return $absolute;
    }
}

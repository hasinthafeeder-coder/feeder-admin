<?php

namespace App\Services\Finance;

use Feeder\Core\Enums\ResellerDebtObligationType;
use Feeder\Core\Enums\ResellerNonDeliveryFineCondition;
use Feeder\Core\Models\ResellerPayment;
use Feeder\Core\Models\ResellerSettlementInvoice;
use Feeder\Core\Models\SupplierPayment;
use Feeder\Core\Models\SupplierSettlementInvoice;
use Feeder\Core\Services\Finance\FinancialDailySummaryReader;
use Feeder\Core\Services\Finance\FinancialOverviewIncomeAmount;
use Feeder\Core\Support\DecimalAmount;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Read-only per-currency figures for the Financial Overview cards and daily table.
 *
 * Every metric has two populations that are different facts, never interchangeable:
 *  - latest: the persisted records on their own stored date (remittance business date,
 *    earning business date, debt effective date, settlement batch date).
 *  - next: records that still lead to an upcoming payment (not yet claimed by a
 *    reseller invoice line, still outstanding, or on an unpaid invoice).
 *
 * Income uses COD gross remittance or a single approved bank-transfer amount
 * (FinancialOverviewIncomeAmount), never net remittance and never gross+transfer.
 * Courier charges use remittance courier_charge_amount only.
 *
 * Next Payment income/courier count applied courier_remittance_applications that are
 * not yet claimed by an active reseller invoice line. They do not require a reseller
 * earning obligation — remittance cash is recorded even when earnings are
 * non-calculable. Service charge still comes only from earning obligations.
 *
 * Each source table already carries one row per order (or per invoice), so no earning,
 * fine or invoice line is counted twice. Currencies are grouped, never added together.
 * A missing amount is reported as null, a stored 0.00 stays 0.00.
 */
class FinancialOverviewMetricReader
{
    public const MODE_LATEST = 'latest';

    public const MODE_NEXT = 'next';

    public const INCOME = 'income';

    public const SERVICE_CHARGE = 'service_charge';

    public const FINE = 'fine';

    public const RETURN_CHARGE = 'return_charge';

    public const COURIER = 'courier';

    public const SUPPLIER = 'supplier';

    public const RESELLER = 'reseller';

    public const METRICS = [
        self::INCOME,
        self::SERVICE_CHARGE,
        self::FINE,
        self::RETURN_CHARGE,
        self::COURIER,
        self::SUPPLIER,
        self::RESELLER,
    ];

    private const BUSINESS_DATE_METRICS = [
        self::INCOME,
        self::SERVICE_CHARGE,
        self::FINE,
        self::RETURN_CHARGE,
        self::COURIER,
    ];

    /** @var array<string, bool> */
    private array $tableReadable = [];

    /** @var array<string, bool> */
    private array $schemaTableCache = [];

    /** @var array<string, bool> */
    private array $schemaColumnCache = [];

    /** @var array<string, array<string, mixed>> */
    private array $specCache = [];

    private bool $latestCompletedSettlementDateResolved = false;

    private ?string $latestCompletedSettlementDateCache = null;

    public function __construct(
        private readonly FinancialDailySummaryReader $dailySummaries = new FinancialDailySummaryReader(),
    ) {}

    /**
     * @return list<string>
     */
    public function requiredTables(string $metric, string $mode): array
    {
        // Next income/courier still need earning + invoice-line tables for claim
        // exclusion and remittance-cycle cutoff (earning business-date OR branch),
        // even though an earning row is not required for the remittance itself.
        $nextRemittanceTables = $mode === self::MODE_NEXT
            ? ['reseller_earning_obligations', 'reseller_settlement_invoice_lines']
            : [];
        $earningClaimTables = $mode === self::MODE_NEXT
            ? ['reseller_earning_obligations', 'reseller_settlement_invoice_lines']
            : [];

        return match ($metric) {
            self::INCOME, self::COURIER => array_merge(['courier_remittance_applications'], $nextRemittanceTables),
            self::SERVICE_CHARGE => array_merge(['reseller_earning_obligations'], $earningClaimTables),
            self::FINE, self::RETURN_CHARGE => ['reseller_debt_obligations'],
            self::SUPPLIER => $mode === self::MODE_NEXT
                ? ['supplier_settlement_invoices', 'supplier_settlement_batches']
                : ['supplier_payments', 'supplier_settlement_invoices', 'supplier_settlement_batches'],
            self::RESELLER => $mode === self::MODE_NEXT
                ? ['reseller_settlement_invoices', 'reseller_settlement_batches']
                : ['reseller_payments', 'reseller_settlement_invoices', 'reseller_settlement_batches'],
            default => throw new RuntimeException('Unknown financial overview metric ['.$metric.'].'),
        };
    }

    public function isAvailable(string $metric, string $mode): bool
    {
        foreach ($this->requiredTables($metric, $mode) as $table) {
            if (! $this->tableIsReadable($table)) {
                return false;
            }
        }

        return true;
    }

    public function usesBusinessDate(string $metric): bool
    {
        return in_array($metric, self::BUSINESS_DATE_METRICS, true);
    }

    /**
     * One card figure for one currency.
     *
     * Latest uses the newest stored date strictly before $beforeDate (the last completed
     * market business day) for business-date sources, or the latest confirmed payment
     * date from the payment ledgers for supplier and reseller. Next ignores dates: it is
     * the full upcoming balance.
     *
     * @return array<string, mixed>
     */
    public function cardFigure(string $metric, string $mode, string $currency, ?string $beforeDate, ?string $onDate = null): array
    {
        if ($mode === self::MODE_NEXT && $this->nextPaymentZeroOverrideEnabled($metric)) {
            return $this->finish($this->zeroedNextPaymentOverrideBucket(), null, 'Temporary development override for Next Payment metrics.');
        }

        // Next Payment is the live payable population (unclaimed remittances/earnings,
        // outstanding debts, unpaid settlement invoices). Open-cycle summary rolls are
        // not used here: a CRA-only backfill can leave income/courier on an OPEN cycle
        // while service-charge and settlement contributions are absent, which made
        // cards disagree. Latest mode still prefers persisted daily summaries.
        if ($mode === self::MODE_NEXT) {
            return $this->finish($this->aggregate($metric, $mode, $currency, null, null), null, 'Upcoming balance. No single date.');
        }

        // Latest Supplier and Reseller cards show confirmed payments (net of
        // reversals), never generated invoice liabilities. Prefer persisted
        // payment contributions when present; otherwise fall back to ledgers.
        if (in_array($metric, [self::SUPPLIER, self::RESELLER], true)) {
            $paymentMetric = $metric === self::SUPPLIER ? 'supplier_payment' : 'reseller_payment';
            $fromSummary = $this->dailySummaries->cardFigure($paymentMetric, $mode, $currency, $beforeDate, $onDate);
            if ($fromSummary !== null && ($fromSummary['recorded'] ?? false)) {
                return $fromSummary;
            }

            return $this->latestSettlementPaymentCardFigure($metric, $currency, $beforeDate, $onDate);
        }

        // Pass beforeDate and onDate separately. Treating onDate as beforeDate made
        // the summary reader look for days strictly before the selected day.
        $summary = $this->dailySummaries->cardFigure($metric, $mode, $currency, $beforeDate, $onDate);
        if ($summary !== null && ($summary['recorded'] ?? false)) {
            return $summary;
        }

        if ($onDate === null && $beforeDate === null) {
            throw new RuntimeException('A business date is required for '.$metric.'.');
        }

        $date = $onDate ?? $this->latestDate($metric, $mode, $currency, (string) $beforeDate);

        if ($date === null) {
            return $summary ?? $this->blank(null);
        }

        $bucket = $this->aggregate($metric, $mode, $currency, [$date], null);

        return $this->finish($bucket, $date, null);
    }

    /**
     * Daily buckets keyed by date then currency, for the listed dates only.
     *
     * @param  list<string>  $dates
     * @return array<string, array<string, array<string, mixed>>>
     */
    public function dailyFigures(string $metric, string $mode, FinancialOverviewPeriod $period, array $dates): array
    {
        if ($dates === []) {
            return [];
        }

        // Prefer summaries only when they actually cover at least one requested date.
        // Latest supplier/reseller daily rows use confirmed payment contributions,
        // not generated settlement liability totals.
        $summaryMetric = $metric;
        if ($mode === self::MODE_LATEST && in_array($metric, [self::SUPPLIER, self::RESELLER], true)) {
            $summaryMetric = $metric === self::SUPPLIER ? 'supplier_payment' : 'reseller_payment';
        }

        $fromSummaries = $this->dailySummaries->dailyFigures($summaryMetric, $dates, $mode);
        if ($fromSummaries !== [] && $this->summaryCoversDates($fromSummaries, $dates)) {
            return $fromSummaries;
        }

        $spec = $this->spec($metric, $mode);
        $query = $this->populated($spec);
        $this->restrictPeriod($query, $spec['date'], $period);
        $query->whereIn(DB::raw($spec['date']), $dates);
        $this->selectTotals($query, $spec, true);

        $byDate = [];

        foreach ($query->get() as $row) {
            $date = $this->dateString($row->report_date ?? null);
            $currency = $this->currency($row->currency_code ?? null);

            if ($date === null || $currency === null) {
                continue;
            }

            $byDate[$date][$currency] = $this->finish($this->bucketFromRow($row), $date, null);
        }

        return $byDate;
    }

    /**
     * Dates that have at least one latest-population record for the metric.
     */
    public function dateQuery(string $metric, FinancialOverviewPeriod $period): ?Builder
    {
        if (! $this->isAvailable($metric, self::MODE_LATEST)) {
            return null;
        }

        $spec = $this->spec($metric, self::MODE_LATEST);
        $query = $this->populated($spec);
        $this->restrictPeriod($query, $spec['date'], $period);
        $query->selectRaw($spec['date'].' as report_date');

        return $query;
    }

    /**
     * @return array<string, mixed>
     */
    private function aggregate(string $metric, string $mode, string $currency, ?array $dates, ?int $batchId): array
    {
        $spec = $this->spec($metric, $mode);
        $query = $this->populated($spec);
        $query->whereRaw('UPPER(TRIM('.$spec['currency'].')) = ?', [$currency]);

        if ($dates !== null) {
            $query->whereIn(DB::raw($spec['date']), $dates);
        }

        if ($batchId !== null) {
            $query->where('batches.id', $batchId);
        }

        $this->selectTotals($query, $spec, false);
        $row = $query->first();

        if ($row === null || (int) $row->row_count === 0) {
            if ($mode === self::MODE_NEXT && $this->latestCompletedSettlementDate() !== null) {
                return [
                    'recorded' => true,
                    'amount' => '0.00',
                    'row_count' => 0,
                    'omitted_count' => 0,
                    'unreadable' => false,
                    'unavailable' => false,
                    'reason' => null,
                    'date' => null,
                    'date_label' => null,
                ];
            }

            return $this->blank(null);
        }

        return $this->bucketFromRow($row);
    }

    public function latestDate(string $metric, string $mode, string $currency, string $beforeDate): ?string
    {
        if ($mode === self::MODE_LATEST && in_array($metric, [self::SUPPLIER, self::RESELLER], true)) {
            $paymentMetric = $metric === self::SUPPLIER ? 'supplier_payment' : 'reseller_payment';
            $fromSummary = $this->dailySummaries->cardFigure($paymentMetric, $mode, $currency, $beforeDate, null);
            if ($fromSummary !== null && ($fromSummary['recorded'] ?? false) && isset($fromSummary['date'])) {
                return $this->dateString($fromSummary['date']);
            }

            return $this->latestSettlementPaymentCardFigure($metric, $currency, $beforeDate, null)['date'] ?? null;
        }

        $spec = $this->spec($metric, $mode);
        $query = $this->populated($spec)
            ->whereRaw('UPPER(TRIM('.$spec['currency'].')) = ?', [$currency])
            ->whereNotNull(DB::raw($spec['date']))
            ->whereRaw($spec['date'].' < ?', [$beforeDate]);

        return $this->dateString($query->max(DB::raw($spec['date'])));
    }

    private function nextPaymentZeroOverrideEnabled(string $metric): bool
    {
        if (! in_array($metric, [self::COURIER, self::SERVICE_CHARGE, self::FINE, self::RETURN_CHARGE], true)) {
            return false;
        }

        if (! in_array(config('app.env'), ['local', 'testing'], true)) {
            return false;
        }

        $enabled = env('FEEDER_FINANCE_NEXT_PAYMENT_ZERO_METRICS', false);

        return filter_var(is_string($enabled) ? $enabled : (string) $enabled, FILTER_VALIDATE_BOOLEAN) === true;
    }

    private function zeroedNextPaymentOverrideBucket(): array
    {
        $bucket = $this->blank(null);
        $bucket['recorded'] = true;
        $bucket['amount'] = '0.00';

        return $bucket;
    }

    /**
     * The next-payment cutoff advances only when both sides have a verified
     * terminal settlement. LOCKED alone is not proof of payment.
     *
     * For each side, walk non-voided batches newest-first and skip empty shells
     * (no non-voided invoices). The first meaningful batch must be terminal:
     * CLOSED/SETTLED, or every non-voided invoice fully settled (supplier PAID;
     * reseller outstanding_balance <= 0). A newer unpaid meaningful batch blocks
     * the cutoff. Both sides must qualify; the later settlement_date is used.
     * No shared supplier/reseller cycle id is invented.
     */
    private function latestCompletedSettlementDate(): ?string
    {
        if ($this->latestCompletedSettlementDateResolved) {
            return $this->latestCompletedSettlementDateCache;
        }

        $this->latestCompletedSettlementDateResolved = true;

        $supplier = $this->latestTerminalSettlementDateForSide(
            'supplier_settlement_batches',
            'supplier_settlement_invoices',
            'supplier',
        );
        $reseller = $this->latestTerminalSettlementDateForSide(
            'reseller_settlement_batches',
            'reseller_settlement_invoices',
            'reseller',
        );

        if ($supplier === null || $reseller === null) {
            return $this->latestCompletedSettlementDateCache = null;
        }

        return $this->latestCompletedSettlementDateCache = max($supplier, $reseller);
    }

    private function latestTerminalSettlementDateForSide(
        string $batchTable,
        string $invoiceTable,
        string $side,
    ): ?string {
        if (! $this->tableExists($batchTable) || ! $this->tableExists($invoiceTable)) {
            return null;
        }

        $batchColumns = ['id', 'settlement_date'];
        if ($this->columnExists($batchTable, 'status')) {
            $batchColumns[] = 'status';
        }
        if ($this->columnExists($batchTable, 'closed_at')) {
            $batchColumns[] = 'closed_at';
        }

        $batches = DB::table($batchTable)
            ->whereNotNull('settlement_date')
            ->whereNull('voided_at')
            ->orderByDesc('settlement_date')
            ->orderByDesc('id')
            ->get($batchColumns);

        foreach ($batches as $batch) {
            $date = $this->dateString($batch->settlement_date ?? null);
            if ($date === null) {
                continue;
            }

            $status = strtoupper(trim((string) ($batch->status ?? '')));
            $closedAt = $batch->closed_at ?? null;
            if (in_array($status, ['CLOSED', 'SETTLED'], true)
                || ($status === '' && $closedAt !== null)) {
                return $date;
            }

            $invoiceQuery = DB::table($invoiceTable)
                ->where('batch_id', (int) $batch->id)
                ->where('instruction_status', '!=', $side === 'supplier'
                    ? SupplierSettlementInvoice::INSTRUCTION_STATUS_VOIDED
                    : ResellerSettlementInvoice::INSTRUCTION_STATUS_VOIDED);

            $invoiceColumns = ['id'];
            if ($side === 'supplier' && $this->columnExists($invoiceTable, 'payment_status')) {
                $invoiceColumns[] = 'payment_status';
            }
            if ($side === 'reseller' && $this->columnExists($invoiceTable, 'outstanding_balance')) {
                $invoiceColumns[] = 'outstanding_balance';
            }

            $invoices = $invoiceQuery->get($invoiceColumns);

            // Empty OPEN/LOCKED shells are not a settlement cycle.
            if ($invoices->isEmpty()) {
                continue;
            }

            if ($this->batchInvoicesAreFullySettled($side, $invoices)) {
                return $date;
            }

            // Newer meaningful unpaid batch blocks cutoff progression.
            return null;
        }

        return null;
    }

    /**
     * @param  \Illuminate\Support\Collection<int, object>  $invoices
     */
    private function batchInvoicesAreFullySettled(string $side, $invoices): bool
    {
        foreach ($invoices as $invoice) {
            if ($side === 'supplier') {
                $paymentStatus = strtoupper(trim((string) ($invoice->payment_status ?? '')));
                if ($paymentStatus !== SupplierSettlementInvoice::PAYMENT_STATUS_PAID) {
                    return false;
                }

                continue;
            }

            $outstanding = $invoice->outstanding_balance ?? null;
            if ($outstanding === null || bccomp((string) $outstanding, '0', DecimalAmount::SCALE) === 1) {
                return false;
            }
        }

        return true;
    }

    private function applyNextSettlementCutoff(Builder $query, string $dateColumn): void
    {
        $cutoff = $this->latestCompletedSettlementDate();

        if ($cutoff !== null) {
            $query->whereRaw('DATE('.$dateColumn.') > ?', [$cutoff]);
        }
    }

    /**
     * Next remittance income/courier share the payable cycle with service charge.
     *
     * An unclaimed remittance stays eligible when either its own business date or the
     * linked earning obligation business date is after the terminal settlement cutoff.
     */
    private function applyNextRemittanceCycleCutoff(Builder $query): void
    {
        $cutoff = $this->latestCompletedSettlementDate();

        if ($cutoff === null) {
            return;
        }

        $query->where(function (Builder $eligible) use ($cutoff): void {
            $eligible->whereRaw('DATE(src.business_date) > ?', [$cutoff])
                ->orWhereExists(function (Builder $earning) use ($cutoff): void {
                    $earning->selectRaw('1')
                        ->from('reseller_earning_obligations as cycle_earning')
                        ->whereColumn('cycle_earning.order_id', 'src.order_id')
                        ->whereRaw('DATE(cycle_earning.business_date) > ?', [$cutoff]);
                });
        });
    }

    /**
     * Latest Supplier and Reseller cards show actual confirmed payments from the
     * authoritative payment ledgers (`supplier_payments` / `reseller_payments`),
     * netted against `REVERSAL` entries and dated by `DATE(confirmed_at)`.
     *
     * Generated invoices without payment ledger rows are never treated as paid.
     *
     * @return array<string, mixed>
     */
    private function latestSettlementPaymentCardFigure(
        string $metric,
        string $currency,
        ?string $beforeDate,
        ?string $onDate,
    ): array {
        $isSupplier = $metric === self::SUPPLIER;
        $paymentTable = $isSupplier ? 'supplier_payments' : 'reseller_payments';
        $invoiceTable = $isSupplier ? 'supplier_settlement_invoices' : 'reseller_settlement_invoices';
        $batchTable = $isSupplier ? 'supplier_settlement_batches' : 'reseller_settlement_batches';
        $voidedStatus = $isSupplier
            ? SupplierSettlementInvoice::INSTRUCTION_STATUS_VOIDED
            : ResellerSettlementInvoice::INSTRUCTION_STATUS_VOIDED;
        $paymentEntry = $isSupplier
            ? SupplierPayment::ENTRY_TYPE_PAYMENT
            : ResellerPayment::ENTRY_TYPE_PAYMENT;
        $reversalEntry = $isSupplier
            ? SupplierPayment::ENTRY_TYPE_REVERSAL
            : ResellerPayment::ENTRY_TYPE_REVERSAL;

        $query = DB::table($paymentTable.' as src')
            ->leftJoin($invoiceTable.' as invoices', 'invoices.id', '=', 'src.invoice_id')
            ->leftJoin($batchTable.' as batches', 'batches.id', '=', 'invoices.batch_id')
            ->whereNotNull('src.currency_code_snapshot')
            ->whereRaw("TRIM(src.currency_code_snapshot) <> ''")
            ->whereRaw('UPPER(TRIM(src.currency_code_snapshot)) = ?', [$currency])
            ->whereNotNull('src.confirmed_at')
            ->where(function (Builder $q) use ($voidedStatus): void {
                $q->whereNull('invoices.id')
                    ->orWhere('invoices.instruction_status', '!=', $voidedStatus);
            })
            ->where(function (Builder $q): void {
                $q->whereNull('batches.id')
                    ->orWhereNull('batches.voided_at');
            });

        if ($onDate === null && $beforeDate !== null) {
            $query->whereRaw('DATE(src.confirmed_at) < ?', [$beforeDate]);
        }

        $rows = $query
            ->orderBy('src.confirmed_at')
            ->orderBy('src.id')
            ->get([
                'src.id',
                'src.entry_type',
                'src.invoice_id',
                'src.amount',
                'src.reverses_payment_id',
                DB::raw('DATE(src.confirmed_at) as confirmed_date'),
            ]);

        if ($rows->isEmpty()) {
            return $this->blank(null);
        }

        $paymentsById = [];
        $paymentOrder = [];
        $reversals = [];
        $unrecognizedByDate = [];

        foreach ($rows as $row) {
            $date = $this->dateString($row->confirmed_date ?? null);
            if ($date === null) {
                continue;
            }

            $entryType = strtoupper(trim((string) ($row->entry_type ?? '')));

            if ($entryType === $paymentEntry) {
                $id = (int) $row->id;
                $rawAmount = $row->amount;
                $omitted = $rawAmount === null;
                $normalized = $omitted ? null : $this->money($rawAmount);
                $unreadable = ! $omitted && $normalized === null;

                $paymentsById[$id] = [
                    'id' => $id,
                    'invoice_id' => $row->invoice_id !== null ? (int) $row->invoice_id : null,
                    'date' => $date,
                    'amount' => $normalized,
                    'reversed' => '0.00',
                    'omitted' => $omitted,
                    'unreadable' => $unreadable,
                ];
                $paymentOrder[] = $id;

                continue;
            }

            if ($entryType === $reversalEntry) {
                $rawAmount = $row->amount;
                $normalized = $rawAmount === null ? null : $this->money($rawAmount);

                $reversals[] = [
                    'id' => (int) $row->id,
                    'invoice_id' => $row->invoice_id !== null ? (int) $row->invoice_id : null,
                    'reverses_payment_id' => $row->reverses_payment_id !== null ? (int) $row->reverses_payment_id : null,
                    'date' => $date,
                    'amount' => $normalized,
                    'unreadable' => $normalized === null,
                ];

                continue;
            }

            $unrecognizedByDate[$date] = ($unrecognizedByDate[$date] ?? 0) + 1;
        }

        $unlinkedReversalsByDate = [];

        foreach ($reversals as $reversal) {
            $targetId = $reversal['reverses_payment_id'];

            if ($targetId !== null && isset($paymentsById[$targetId])) {
                if ($reversal['unreadable']) {
                    $paymentsById[$targetId]['unreadable'] = true;
                } else {
                    $paymentsById[$targetId]['reversed'] = bcadd(
                        $paymentsById[$targetId]['reversed'],
                        (string) $reversal['amount'],
                        DecimalAmount::SCALE,
                    );
                }

                continue;
            }

            $matchedId = null;
            if ($reversal['invoice_id'] !== null) {
                for ($i = count($paymentOrder) - 1; $i >= 0; $i--) {
                    $candidateId = $paymentOrder[$i];
                    if ($paymentsById[$candidateId]['invoice_id'] === $reversal['invoice_id']) {
                        $matchedId = $candidateId;
                        break;
                    }
                }
            }

            if ($matchedId !== null) {
                if ($reversal['unreadable']) {
                    $paymentsById[$matchedId]['unreadable'] = true;
                } else {
                    $paymentsById[$matchedId]['reversed'] = bcadd(
                        $paymentsById[$matchedId]['reversed'],
                        (string) $reversal['amount'],
                        DecimalAmount::SCALE,
                    );
                }

                continue;
            }

            $unlinkedReversalsByDate[$reversal['date']][] = $reversal;
        }

        $byDate = [];
        $ensureDate = static function (array &$map, string $date): void {
            $map[$date] ??= [
                'effective_total' => '0.00',
                'effective_count' => 0,
                'reversed_count' => 0,
                'omitted_count' => 0,
                'unreadable' => false,
            ];
        };

        foreach ($paymentOrder as $id) {
            $payment = $paymentsById[$id];
            $date = $payment['date'];
            $ensureDate($byDate, $date);

            if ($payment['omitted']) {
                $byDate[$date]['omitted_count']++;
                continue;
            }

            if ($payment['unreadable'] || $payment['amount'] === null) {
                $byDate[$date]['unreadable'] = true;
                $byDate[$date]['effective_count']++;
                continue;
            }

            $net = bcsub($payment['amount'], $payment['reversed'], DecimalAmount::SCALE);

            if (bccomp($net, '0', DecimalAmount::SCALE) === 0) {
                $byDate[$date]['reversed_count']++;
                continue;
            }

            $byDate[$date]['effective_total'] = bcadd(
                $byDate[$date]['effective_total'],
                $net,
                DecimalAmount::SCALE,
            );
            $byDate[$date]['effective_count']++;
        }

        foreach ($unlinkedReversalsByDate as $date => $dateReversals) {
            $ensureDate($byDate, $date);
            foreach ($dateReversals as $reversal) {
                if ($reversal['unreadable'] || $reversal['amount'] === null) {
                    $byDate[$date]['unreadable'] = true;
                    $byDate[$date]['effective_count']++;
                    continue;
                }

                $byDate[$date]['effective_total'] = bcsub(
                    $byDate[$date]['effective_total'],
                    (string) $reversal['amount'],
                    DecimalAmount::SCALE,
                );
                $byDate[$date]['effective_count']++;
            }
        }

        foreach ($unrecognizedByDate as $date => $count) {
            $ensureDate($byDate, $date);
            $byDate[$date]['unreadable'] = true;
            $byDate[$date]['effective_count'] += $count;
        }

        if ($onDate !== null) {
            if (! isset($byDate[$onDate])) {
                return $this->blank(null);
            }

            return $this->settlementPaymentBucketFromDate($onDate, $byDate[$onDate]);
        }

        krsort($byDate);

        foreach ($byDate as $date => $summary) {
            if ($summary['unreadable']
                || $summary['omitted_count'] > 0
                || ($summary['effective_count'] > 0 && bccomp($summary['effective_total'], '0', DecimalAmount::SCALE) !== 0)) {
                return $this->settlementPaymentBucketFromDate($date, $summary);
            }
        }

        foreach ($byDate as $date => $summary) {
            if ($summary['reversed_count'] > 0 || $summary['effective_count'] > 0) {
                return $this->settlementPaymentBucketFromDate($date, $summary);
            }
        }

        return $this->blank(null);
    }

    /**
     * @param  array{
     *     effective_total: string,
     *     effective_count: int,
     *     reversed_count: int,
     *     omitted_count: int,
     *     unreadable: bool
     * }  $summary
     * @return array<string, mixed>
     */
    private function settlementPaymentBucketFromDate(string $date, array $summary): array
    {
        $bucket = $this->blank(null);
        $rowCount = $summary['effective_count'] > 0
            ? $summary['effective_count'] + $summary['omitted_count']
            : $summary['reversed_count'] + $summary['omitted_count'];

        $bucket['recorded'] = $rowCount > 0;
        $bucket['row_count'] = $rowCount;
        $bucket['omitted_count'] = $summary['omitted_count'];

        if ($summary['unreadable']) {
            $bucket['unreadable'] = true;

            return $this->finish($bucket, $date, null);
        }

        if ($summary['effective_count'] === 0 && $summary['reversed_count'] === 0) {
            return $this->finish($bucket, $date, null);
        }

        $bucket['amount'] = $this->money($summary['effective_total']);

        return $this->finish($bucket, $date, null);
    }

    /**
     * @return array{table: string, date: string, currency: string, amount: string, where: callable(Builder): void}
     */
    private function spec(string $metric, string $mode): array
    {
        $cacheKey = $metric.'::'.$mode;
        if (isset($this->specCache[$cacheKey])) {
            return $this->specCache[$cacheKey];
        }

        $next = $mode === self::MODE_NEXT;

        $unclaimedRemittances = function (Builder $query): Builder {
            $this->excludeOrdersClaimedByActiveResellerInvoiceLines($query, 'src.order_id');

            return $query;
        };

        $unclaimedEarnings = function (Builder $query): Builder {
            $this->excludeOrdersClaimedByActiveResellerInvoiceLines($query, 'src.order_id');

            return $query;
        };

        $spec = match ($metric) {
            self::INCOME => [
                'table' => 'courier_remittance_applications as src',
                'date' => 'src.business_date',
                'currency' => 'src.currency_code',
                // Same basis as FinancialDailySummaryUpdater::resolveIncomeAmount:
                // single approved bank transfer, else COD gross — never net remittance.
                'amount' => FinancialOverviewIncomeAmount::sqlExpression(),
                'where' => function (Builder $query) use ($next, $unclaimedRemittances): void {
                    FinancialOverviewIncomeAmount::applySingleApprovedBankTransferJoin($query);
                    if ($next) {
                        // Remittance file dates and earning business dates can differ
                        // (earning uses import confirmation day). Cutoff accepts either.
                        $this->applyNextRemittanceCycleCutoff($query);
                        $unclaimedRemittances($query);
                    }
                },
            ],
            self::COURIER => [
                'table' => 'courier_remittance_applications as src',
                'date' => 'src.business_date',
                'currency' => 'src.currency_code',
                'amount' => 'src.courier_charge_amount',
                'where' => function (Builder $query) use ($next, $unclaimedRemittances): void {
                    if ($next) {
                        $this->applyNextRemittanceCycleCutoff($query);
                        $unclaimedRemittances($query);
                    }
                },
            ],
            self::SERVICE_CHARGE => [
                'table' => 'reseller_earning_obligations as src',
                'date' => 'src.business_date',
                'currency' => 'src.currency_code_snapshot',
                'amount' => 'src.service_charge_snapshot',
                'where' => function (Builder $query) use ($next, $unclaimedEarnings): void {
                    if ($next) {
                        $this->applyNextSettlementCutoff($query, 'src.business_date');
                        $unclaimedEarnings($query);
                    }
                },
            ],
            self::FINE, self::RETURN_CHARGE => [
                'table' => 'reseller_debt_obligations as src',
                'date' => 'src.effective_date',
                'currency' => 'src.currency_code_snapshot',
                'amount' => $next ? 'src.outstanding_amount' : 'src.original_amount',
                'where' => function (Builder $query) use ($metric, $next): void {
                    $query->where('src.obligation_type', ResellerDebtObligationType::RETURN_FINE->value);

                    // The base fine is the LKR 15 return charge. Overtime and override returns
                    // carry their own totals, which are not additive with the base.
                    if ($metric === self::RETURN_CHARGE) {
                        $query->where('src.fine_condition', ResellerNonDeliveryFineCondition::BASE->value);
                    } else {
                        $query->whereNotNull('src.fine_condition')
                            ->where('src.fine_condition', '!=', ResellerNonDeliveryFineCondition::BASE->value);
                    }

                    if ($next) {
                        $this->applyNextSettlementCutoff($query, 'src.effective_date');
                        $query->where('src.outstanding_amount', '>', 0);
                        // Minus Report membership claims the debt for settlement. Locking a
                        // MINUS batch does not reduce outstanding_amount; payment does. Next
                        // Payment must not keep counting debts already on a non-voided
                        // deduction line — those are in the settlement pipeline, not an
                        // unclaimed upcoming balance. Unclaimed unpaid debts still qualify.
                        $this->excludeDebtsClaimedByActiveDeductionLines($query);
                    }
                },
            ],
            self::SUPPLIER => [
                'table' => 'supplier_settlement_invoices as src',
                'date' => 'batches.settlement_date',
                'currency' => 'src.currency_code_snapshot',
                'amount' => 'src.payable_total',
                'where' => function (Builder $query) use ($next): void {
                    $query->join('supplier_settlement_batches as batches', 'batches.id', '=', 'src.batch_id')
                        ->where('src.instruction_status', '!=', SupplierSettlementInvoice::INSTRUCTION_STATUS_VOIDED)
                        ->whereNull('batches.voided_at');

                    if ($next) {
                        $query->where('src.payment_status', SupplierSettlementInvoice::PAYMENT_STATUS_UNPAID);
                    }
                },
            ],
            self::RESELLER => [
                'table' => 'reseller_settlement_invoices as src',
                'date' => 'batches.settlement_date',
                'currency' => 'src.currency_code_snapshot',
                'amount' => $next ? 'src.outstanding_balance' : 'src.net_payable',
                'where' => function (Builder $query) use ($next): void {
                    $query->join('reseller_settlement_batches as batches', 'batches.id', '=', 'src.batch_id')
                        ->where('src.instruction_status', '!=', ResellerSettlementInvoice::INSTRUCTION_STATUS_VOIDED)
                        ->whereNull('batches.voided_at');

                    if ($next) {
                        $query->where('src.outstanding_balance', '>', 0);
                    }
                },
            ],
            default => throw new RuntimeException('Unknown financial overview metric ['.$metric.'].'),
        };

        $this->specCache[$cacheKey] = $spec;

        return $spec;
    }

    /**
     * @param  array<string, mixed>  $spec
     */
    private function populated(array $spec): Builder
    {
        $query = DB::table($spec['table']);
        ($spec['where'])($query);

        return $query
            ->whereNotNull(DB::raw($spec['currency']))
            ->whereRaw("TRIM({$spec['currency']}) <> ''");
    }

    /**
     * @param  array<string, mixed>  $spec
     */
    private function selectTotals(Builder $query, array $spec, bool $byDate): void
    {
        if ($byDate) {
            $query->selectRaw($spec['date'].' as report_date')->groupByRaw($spec['date']);
        }

        $query->selectRaw('UPPER(TRIM('.$spec['currency'].')) as currency_code')
            ->selectRaw('COUNT(*) as row_count')
            ->selectRaw('COUNT('.$spec['amount'].') as amount_count')
            ->selectRaw('CAST(SUM('.$spec['amount'].') AS CHAR) as total')
            ->groupByRaw('UPPER(TRIM('.$spec['currency'].'))');
    }

    private function restrictPeriod(Builder $query, string $dateColumn, FinancialOverviewPeriod $period): void
    {
        $query->whereNotNull(DB::raw($dateColumn));

        if ($period->from !== null) {
            $query->whereRaw('DATE('.$dateColumn.') >= ?', [$period->from]);
        }

        if ($period->to !== null) {
            $query->whereRaw('DATE('.$dateColumn.') <= ?', [$period->to]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function bucketFromRow(object $row): array
    {
        $rows = (int) $row->row_count;
        $withAmount = (int) $row->amount_count;
        $bucket = $this->blank(null);
        $bucket['recorded'] = $rows > 0;
        $bucket['row_count'] = $rows;
        $bucket['omitted_count'] = $rows - $withAmount;

        if ($withAmount === 0) {
            return $bucket;
        }

        $amount = $this->money($row->total);

        if ($amount === null) {
            $bucket['unreadable'] = true;

            return $bucket;
        }

        $bucket['amount'] = $amount;

        return $bucket;
    }

    /**
     * @param  array<string, mixed>  $bucket
     * @return array<string, mixed>
     */
    private function finish(array $bucket, ?string $date, ?string $dateLabel): array
    {
        $bucket['date'] = $date;
        $bucket['date_label'] = $date === null ? $dateLabel : null;

        return $bucket;
    }

    /**
     * @return array<string, mixed>
     */
    private function blank(?string $date): array
    {
        return [
            'recorded' => false,
            'amount' => null,
            'row_count' => 0,
            'omitted_count' => 0,
            'unreadable' => false,
            'unavailable' => false,
            'reason' => null,
            'date' => $date,
            'date_label' => null,
        ];
    }

    private function money(mixed $amount): ?string
    {
        if (is_int($amount) || is_float($amount)) {
            $amount = (string) $amount;
        }

        if (! is_string($amount) || preg_match('/^-?\d+(\.\d+)?$/', trim($amount)) !== 1) {
            return null;
        }

        $amount = trim($amount);
        $negative = str_starts_with($amount, '-');
        $normalized = bcadd($negative ? substr($amount, 1) : $amount, '0', DecimalAmount::SCALE);

        if (bccomp($normalized, '0', DecimalAmount::SCALE) === 0) {
            return '0.00';
        }

        return $negative ? '-'.$normalized : $normalized;
    }

    private function currency(mixed $code): ?string
    {
        $normalized = is_string($code) || is_numeric($code) ? strtoupper(trim((string) $code)) : '';

        return $normalized === '' ? null : $normalized;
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

    private function tableExists(string $table): bool
    {
        if (isset($this->schemaTableCache[$table])) {
            return $this->schemaTableCache[$table];
        }

        return $this->schemaTableCache[$table] = Schema::hasTable($table);
    }

    private function columnExists(string $table, string $column): bool
    {
        $key = $table.'.'.$column;

        if (isset($this->schemaColumnCache[$key])) {
            return $this->schemaColumnCache[$key];
        }

        if (! $this->tableExists($table)) {
            return $this->schemaColumnCache[$key] = false;
        }

        return $this->schemaColumnCache[$key] = Schema::hasColumn($table, $column);
    }

    /**
     * Exclude orders already claimed by a non-voided reseller invoice line.
     *
     * Claim matches by line.order_id or by the line's earning obligation order.
     * Those predicates are applied as separate NOT EXISTS clauses so MySQL can use
     * rsil_order_idx and rsil_earning_obligation_unique. A single OR-combined claim
     * subquery forces a full scan of invoice lines (~6s on LKR remittance aggregates).
     */
    public function excludeOrdersClaimedByActiveResellerInvoiceLines(Builder $query, string $orderColumn): void
    {
        if (! $this->tableExists('reseller_settlement_invoice_lines')) {
            return;
        }

        if ($this->columnExists('reseller_settlement_invoice_lines', 'order_id')) {
            $query->whereNotExists(function (Builder $claim) use ($orderColumn): void {
                $claim->selectRaw('1')
                    ->from('reseller_settlement_invoice_lines as lines')
                    ->whereColumn('lines.order_id', $orderColumn);
                $this->constrainActiveResellerInvoiceOnClaimLines($claim);
            });
        }

        if ($this->columnExists('reseller_settlement_invoice_lines', 'earning_obligation_id')
            && $this->tableExists('reseller_earning_obligations')) {
            $query->whereNotExists(function (Builder $claim) use ($orderColumn): void {
                $claim->selectRaw('1')
                    ->from('reseller_settlement_invoice_lines as lines')
                    ->join('reseller_earning_obligations as earning', 'earning.id', '=', 'lines.earning_obligation_id')
                    ->whereColumn('earning.order_id', $orderColumn);
                $this->constrainActiveResellerInvoiceOnClaimLines($claim);
            });
        }
    }

    private function constrainActiveResellerInvoiceOnClaimLines(Builder $claim): void
    {
        if (! $this->columnExists('reseller_settlement_invoice_lines', 'invoice_id')
            || ! $this->tableExists('reseller_settlement_invoices')
            || ! $this->tableExists('reseller_settlement_batches')) {
            return;
        }

        $claim->where(function (Builder $invoice): void {
            $invoice->whereNull('lines.invoice_id')
                ->orWhereExists(function (Builder $active): void {
                    $active->selectRaw('1')
                        ->from('reseller_settlement_invoices as invoices')
                        ->join('reseller_settlement_batches as batches', 'batches.id', '=', 'invoices.batch_id')
                        ->whereColumn('invoices.id', 'lines.invoice_id')
                        ->where('invoices.instruction_status', '!=', ResellerSettlementInvoice::INSTRUCTION_STATUS_VOIDED)
                        ->whereNull('batches.voided_at');
                });
        });
    }

    /**
     * Debts already on a non-voided Minus Report deduction line are claimed for settlement.
     */
    private function excludeDebtsClaimedByActiveDeductionLines(Builder $query): void
    {
        if (! $this->tableExists('reseller_settlement_deduction_lines')
            || ! $this->tableExists('reseller_settlement_batches')) {
            return;
        }

        $query->whereNotExists(function (Builder $claimed): void {
            $claimed->selectRaw('1')
                ->from('reseller_settlement_deduction_lines as dl')
                ->join('reseller_settlement_batches as claim_batches', 'claim_batches.id', '=', 'dl.batch_id')
                ->whereColumn('dl.debt_obligation_id', 'src.id')
                ->whereNull('claim_batches.voided_at');
        });
    }

    private function tableIsReadable(string $table): bool
    {
        if (isset($this->tableReadable[$table])) {
            return $this->tableReadable[$table];
        }

        try {
            DB::select('select 1 as present from `'.$table.'` limit 1');

            return $this->tableReadable[$table] = true;
        } catch (QueryException $exception) {
            $sqlState = (string) ($exception->errorInfo[0] ?? '');
            $driverCode = (int) ($exception->errorInfo[1] ?? 0);

            if ($driverCode === 1146 || $sqlState === '42S02' || str_contains($exception->getMessage(), 'no such table')) {
                return $this->tableReadable[$table] = false;
            }

            throw $exception;
        }
    }

    /**
     * @param  array<string, array<string, array<string, mixed>>>  $byDate
     * @param  list<string>  $dates
     */
    private function summaryCoversDates(array $byDate, array $dates): bool
    {
        foreach ($dates as $date) {
            if (($byDate[$date] ?? []) !== []) {
                return true;
            }
        }

        return false;
    }
}

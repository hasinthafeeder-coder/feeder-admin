<?php

namespace App\Services\Finance;

use Feeder\Core\Models\CourierRemittanceApplication;
use Feeder\Core\Models\FinancialSummaryContribution;
use Feeder\Core\Models\Order;
use Feeder\Core\Services\Finance\FinancialDailySummaryUpdater;
use Feeder\Core\Services\Settlement\ResellerSettlementFinancialCalculator;
use Feeder\Core\Support\DecimalAmount;
use Feeder\Core\Support\MoneyNormalizer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/**
 * Backfills financial daily summary contributions from existing courier remittance applications.
 *
 * Dry-run is the default. Writes go only through FinancialDailySummaryUpdater and are
 * restricted to import 999 with an explicit authorization phrase. This does not create
 * CRA rows, invent earning/debt contributions, or alter bank-transfer approval rules.
 */
class FinancialDailySummaryBackfillService
{
    public const SHARED_DATABASE = 'dropshipping';

    public const ALLOWED_IMPORT_ID = 999;

    /**
     * Explicit authorization phrase for import-999 summary backfill writes.
     * Distinct from CRA recovery so one phrase cannot authorize the other.
     */
    public const AUTHORIZATION = 'APPROVE-IMPORT-999-FINANCIAL-SUMMARY-BACKFILL-ONCE';

    public const EXPECTED_APPLICATION_ROWS = 1857;

    public const EXPECTED_CURRENCY = 'LKR';

    public const EXPECTED_GROSS = '4234897.43';

    public const EXPECTED_CHARGE = '1192400.00';

    public const EXPECTED_NET = '3042497.43';

    private const ADVISORY_LOCK_KEY = 'feeder:financial-summary-backfill-import-999';

    public function __construct(
        private readonly FinancialDailySummaryUpdater $updater,
        private readonly ResellerSettlementFinancialCalculator $financialCalculator,
        private readonly MoneyNormalizer $money = new MoneyNormalizer(),
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function plan(int $importId): array
    {
        $this->assertSchema();

        if ($importId <= 0) {
            throw new RuntimeException('Pass a positive integer import id.');
        }

        $applications = CourierRemittanceApplication::query()
            ->where('courier_receipt_import_id', $importId)
            ->orderBy('id')
            ->get();

        $orderIds = $applications->pluck('order_id')->filter()->map(fn ($id): int => (int) $id)->unique()->values()->all();
        $orders = Order::query()
            ->with(['paymentSubmissions', 'market.currency', 'currency'])
            ->whereIn('id', $orderIds)
            ->get()
            ->keyBy('id');

        $contributionIndex = $this->loadCourierContributionIndex(
            $applications->pluck('id')->map(fn ($id): int => (int) $id)->all()
        );

        $byDateCurrency = [];
        $alreadyComplete = 0;
        $missingIncome = 0;
        $missingCourier = 0;
        $candidates = 0;
        $blocked = [];

        foreach ($applications as $application) {
            $evaluation = $this->evaluateApplication($application, $orders, $contributionIndex);

            if ($evaluation['status'] === 'blocked') {
                $blocked[] = $evaluation;

                continue;
            }

            $key = $evaluation['business_date'].'|'.$evaluation['currency_code'];
            $bucket = &$byDateCurrency[$key];
            if (! isset($bucket)) {
                $bucket = $this->emptyDateCurrencyBucket(
                    $evaluation['business_date'],
                    $evaluation['currency_code']
                );
            }

            $bucket['application_count']++;
            $this->accumulateExpected($bucket, $evaluation);
            $this->accumulateExisting($bucket, $evaluation);

            if ($evaluation['income_present'] && $evaluation['courier_present']) {
                $alreadyComplete++;
            } else {
                $candidates++;
            }
            if (! $evaluation['income_present']) {
                $missingIncome++;
            }
            if (! $evaluation['courier_present']) {
                $missingCourier++;
            }
        }
        unset($bucket);

        ksort($byDateCurrency);

        return [
            'database' => (string) DB::connection()->getDatabaseName(),
            'import_id' => $importId,
            'writes' => false,
            'phase' => 'plan',
            'application_count' => $applications->count(),
            'already_complete_count' => $alreadyComplete,
            'candidate_count' => $candidates,
            'missing_income_count' => $missingIncome,
            'missing_courier_count' => $missingCourier,
            'blocked_count' => count($blocked),
            'blocked' => $blocked,
            'expected_by_date_currency' => array_values($byDateCurrency),
            'cra_remittance_totals' => $this->applicationRemittanceTotals($applications),
            'contribution_totals' => $this->sumContributionTotals(array_values($byDateCurrency)),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function execute(int $importId, ?string $authorization = null): array
    {
        $this->assertSchema();

        if ($importId !== self::ALLOWED_IMPORT_ID) {
            throw new RuntimeException(
                'Refusing to write. Initial financial daily summary backfill accepts only import '
                .self::ALLOWED_IMPORT_ID.'. Unrestricted historical backfill is not enabled. Nothing was written.'
            );
        }

        if ($authorization !== self::AUTHORIZATION) {
            throw new RuntimeException(
                'Refusing to write. Pass the exact authorization phrase for import '
                .self::ALLOWED_IMPORT_ID.' together with --execute and --confirm-backfill. Nothing was written.'
            );
        }

        if (! $this->updater->tablesReady()) {
            throw new RuntimeException(
                'Financial summary tables are not ready. Nothing was written.'
            );
        }

        $lockAcquired = false;

        try {
            if ($this->isSharedDatabase()) {
                $lockAcquired = $this->acquireAdvisoryLock();
                if (! $lockAcquired) {
                    throw new RuntimeException(
                        'Backfill aborted: could not acquire the exclusive import-999 summary backfill lock. Nothing was written.'
                    );
                }
            }

            $pre = $this->plan($importId);
            $pre['phase'] = 'pre-execution';

            if ($this->isSharedDatabase()) {
                $this->assertSharedImport999Fingerprint($pre);
            }

            if ((int) $pre['blocked_count'] > 0) {
                throw new RuntimeException(
                    'Backfill aborted: '.$pre['blocked_count']
                    .' application(s) cannot be summarized (missing order/currency/date/market). Nothing was written.'
                );
            }

            $processed = 0;
            $failedApplicationId = null;

            try {
                DB::transaction(function () use ($importId, &$processed, &$failedApplicationId): void {
                    $applications = CourierRemittanceApplication::query()
                        ->where('courier_receipt_import_id', $importId)
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->get();

                    foreach ($applications as $application) {
                        $failedApplicationId = (int) $application->id;
                        $this->updater->recordCourierRemittanceApplication($application);
                        $processed++;
                    }

                    $failedApplicationId = null;
                });
            } catch (Throwable $exception) {
                $suffix = $failedApplicationId !== null
                    ? ' Failed while processing courier_remittance_application #'.$failedApplicationId.'.'
                    : '';

                throw new RuntimeException(
                    'Backfill aborted and rolled back: '.$exception->getMessage().$suffix.' Nothing from this attempt remains written.',
                    0,
                    $exception
                );
            }

            $post = $this->plan($importId);
            $post['phase'] = 'post-execution';
            $post['writes'] = true;
            $post['processed_count'] = $processed;
            $post['pre_execution'] = $this->summaryOnly($pre);

            if ((int) $post['missing_income_count'] > 0 || (int) $post['missing_courier_count'] > 0) {
                throw new RuntimeException(
                    'Post-execution verification failed: contributions are still missing after backfill. '
                    .'missing_income='.$post['missing_income_count']
                    .' missing_courier='.$post['missing_courier_count'].'.'
                );
            }

            if ($this->isSharedDatabase()) {
                $this->assertSharedImport999Fingerprint($post);
            }

            return $post;
        } finally {
            if ($lockAcquired) {
                $this->releaseAdvisoryLock();
            }
        }
    }

    public function isSharedDatabase(): bool
    {
        $configured = (string) config('database.connections.'.config('database.default').'.database');
        $live = (string) DB::connection()->getDatabaseName();

        return strcasecmp($configured, self::SHARED_DATABASE) === 0
            || strcasecmp($live, self::SHARED_DATABASE) === 0;
    }

    /**
     * @param  array<string, mixed>  $plan
     */
    public function assertSharedImport999Fingerprint(array $plan): void
    {
        if ((int) ($plan['import_id'] ?? 0) !== self::ALLOWED_IMPORT_ID) {
            throw new RuntimeException(
                'Shared-database backfill is limited to import '.self::ALLOWED_IMPORT_ID.'. Nothing was written.'
            );
        }

        if ((int) ($plan['application_count'] ?? 0) !== self::EXPECTED_APPLICATION_ROWS) {
            throw new RuntimeException(
                'Shared-database backfill aborted: expected '.self::EXPECTED_APPLICATION_ROWS
                .' courier remittance applications for import '.self::ALLOWED_IMPORT_ID
                .', found '.(int) ($plan['application_count'] ?? 0).'. Nothing was written.'
            );
        }

        $totals = $plan['cra_remittance_totals'] ?? null;
        if (! is_array($totals)) {
            throw new RuntimeException(
                'Shared-database backfill aborted: remittance totals are unavailable. Nothing was written.'
            );
        }

        $currencies = $totals['currencies'] ?? [];
        if ($currencies !== [self::EXPECTED_CURRENCY]
            && ! (count($currencies) === 1 && ($currencies[0] ?? null) === self::EXPECTED_CURRENCY)) {
            throw new RuntimeException(
                'Shared-database backfill aborted: expected currency '.self::EXPECTED_CURRENCY
                .' only. Nothing was written.'
            );
        }

        foreach (
            [
                'gross' => self::EXPECTED_GROSS,
                'charge' => self::EXPECTED_CHARGE,
                'net' => self::EXPECTED_NET,
            ] as $field => $expected
        ) {
            if (bccomp((string) ($totals[$field] ?? '0.00'), $expected, DecimalAmount::SCALE) !== 0) {
                throw new RuntimeException(
                    'Shared-database backfill aborted: CRA '.$field.' total mismatch for import '
                    .self::ALLOWED_IMPORT_ID.'. expected='.$expected
                    .' found='.(string) ($totals[$field] ?? '0.00').'. Nothing was written.'
                );
            }
        }
    }

    private function assertSchema(): void
    {
        foreach (
            [
                'courier_remittance_applications',
                'financial_payment_cycles',
                'financial_daily_summaries',
                'financial_summary_contributions',
                'orders',
            ] as $table
        ) {
            if (! Schema::hasTable($table)) {
                throw new RuntimeException('Required table '.$table.' is missing.');
            }
        }
    }

    /**
     * @param  list<int>  $applicationIds
     * @return array<int, array{income: ?object, courier: ?object}>
     */
    private function loadCourierContributionIndex(array $applicationIds): array
    {
        $index = [];
        foreach ($applicationIds as $id) {
            $index[$id] = ['income' => null, 'courier' => null];
        }

        if ($applicationIds === []) {
            return $index;
        }

        $rows = FinancialSummaryContribution::query()
            ->where('source_type', FinancialSummaryContribution::SOURCE_COURIER_REMITTANCE)
            ->whereIn('source_id', $applicationIds)
            ->whereIn('metric', [
                FinancialSummaryContribution::METRIC_INCOME,
                FinancialSummaryContribution::METRIC_COURIER,
            ])
            ->whereNull('voided_at')
            ->get();

        foreach ($rows as $row) {
            $sourceId = (int) $row->source_id;
            if ($row->metric === FinancialSummaryContribution::METRIC_INCOME) {
                $index[$sourceId]['income'] = $row;
            } elseif ($row->metric === FinancialSummaryContribution::METRIC_COURIER) {
                $index[$sourceId]['courier'] = $row;
            }
        }

        return $index;
    }

    /**
     * @param  \Illuminate\Support\Collection<int, Order>  $orders
     * @param  array<int, array{income: ?object, courier: ?object}>  $contributionIndex
     * @return array<string, mixed>
     */
    private function evaluateApplication(
        CourierRemittanceApplication $application,
        $orders,
        array $contributionIndex,
    ): array {
        $applicationId = (int) $application->id;
        $order = $orders->get((int) $application->order_id);
        $currency = $this->currencyCode(
            $application->currency_code
            ?? $order?->currency?->iso_code
            ?? $order?->market?->currency?->iso_code
        );
        $businessDate = $this->dateString($application->business_date);
        $marketId = (int) ($order?->market_id ?? 0);

        if ($order === null || $currency === null || $businessDate === null || $marketId <= 0) {
            return [
                'status' => 'blocked',
                'application_id' => $applicationId,
                'order_id' => $application->order_id !== null ? (int) $application->order_id : null,
                'reason' => $order === null
                    ? 'Order is missing for remittance application.'
                    : 'Currency, business date, or market is missing for remittance application.',
            ];
        }

        $income = $this->resolveExpectedIncome($order, $application);
        $charge = $this->nullableMoney($application->courier_charge_amount);
        $existingIncome = $contributionIndex[$applicationId]['income'] ?? null;
        $existingCourier = $contributionIndex[$applicationId]['courier'] ?? null;

        return [
            'status' => 'ok',
            'application_id' => $applicationId,
            'order_id' => (int) $order->id,
            'business_date' => $businessDate,
            'currency_code' => $currency,
            'market_id' => $marketId,
            'expected_income' => $income['amount'],
            'expected_income_present' => $income['present'],
            'expected_income_basis' => $income['basis'],
            'expected_courier' => $charge,
            'expected_courier_present' => $charge !== null,
            'income_present' => $existingIncome !== null,
            'courier_present' => $existingCourier !== null,
            'existing_income_amount' => $existingIncome !== null && $existingIncome->amount_present
                ? (string) $existingIncome->amount
                : null,
            'existing_courier_amount' => $existingCourier !== null && $existingCourier->amount_present
                ? (string) $existingCourier->amount
                : null,
        ];
    }

    /**
     * @return array{amount: ?string, present: bool, basis: string}
     */
    private function resolveExpectedIncome(Order $order, CourierRemittanceApplication $application): array
    {
        $eligible = $this->financialCalculator->resolveEligibleOrderAmount($order);

        if ($eligible['source'] === ResellerSettlementFinancialCalculator::ELIGIBLE_AMOUNT_SOURCE_BANK_TRANSFER
            && $eligible['calculable']
            && $eligible['amount'] !== null) {
            return [
                'amount' => $eligible['amount'],
                'present' => true,
                'basis' => ResellerSettlementFinancialCalculator::ELIGIBLE_AMOUNT_SOURCE_BANK_TRANSFER,
            ];
        }

        $gross = $this->nullableMoney($application->gross_remittance_amount);
        if ($gross !== null) {
            return [
                'amount' => $gross,
                'present' => true,
                'basis' => 'GROSS_REMITTANCE',
            ];
        }

        return [
            'amount' => null,
            'present' => false,
            'basis' => 'MISSING',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyDateCurrencyBucket(string $businessDate, string $currency): array
    {
        return [
            'business_date' => $businessDate,
            'currency_code' => $currency,
            'application_count' => 0,
            'expected_income' => '0.00',
            'expected_income_present_count' => 0,
            'expected_income_omitted_count' => 0,
            'expected_courier' => '0.00',
            'expected_courier_present_count' => 0,
            'expected_courier_omitted_count' => 0,
            'existing_income' => '0.00',
            'existing_income_count' => 0,
            'existing_courier' => '0.00',
            'existing_courier_count' => 0,
        ];
    }

    /**
     * @param  array<string, mixed>  $bucket
     * @param  array<string, mixed>  $evaluation
     */
    private function accumulateExpected(array &$bucket, array $evaluation): void
    {
        if ($evaluation['expected_income_present']) {
            $bucket['expected_income'] = bcadd(
                (string) $bucket['expected_income'],
                (string) $evaluation['expected_income'],
                DecimalAmount::SCALE
            );
            $bucket['expected_income_present_count']++;
        } else {
            $bucket['expected_income_omitted_count']++;
        }

        if ($evaluation['expected_courier_present']) {
            $bucket['expected_courier'] = bcadd(
                (string) $bucket['expected_courier'],
                (string) $evaluation['expected_courier'],
                DecimalAmount::SCALE
            );
            $bucket['expected_courier_present_count']++;
        } else {
            $bucket['expected_courier_omitted_count']++;
        }
    }

    /**
     * @param  array<string, mixed>  $bucket
     * @param  array<string, mixed>  $evaluation
     */
    private function accumulateExisting(array &$bucket, array $evaluation): void
    {
        if ($evaluation['income_present'] && $evaluation['existing_income_amount'] !== null) {
            $bucket['existing_income'] = bcadd(
                (string) $bucket['existing_income'],
                (string) $evaluation['existing_income_amount'],
                DecimalAmount::SCALE
            );
            $bucket['existing_income_count']++;
        } elseif ($evaluation['income_present']) {
            $bucket['existing_income_count']++;
        }

        if ($evaluation['courier_present'] && $evaluation['existing_courier_amount'] !== null) {
            $bucket['existing_courier'] = bcadd(
                (string) $bucket['existing_courier'],
                (string) $evaluation['existing_courier_amount'],
                DecimalAmount::SCALE
            );
            $bucket['existing_courier_count']++;
        } elseif ($evaluation['courier_present']) {
            $bucket['existing_courier_count']++;
        }
    }

    /**
     * @param  list<array<string, mixed>>  $buckets
     * @return array{expected_income: string, expected_courier: string, existing_income: string, existing_courier: string}
     */
    private function sumContributionTotals(array $buckets): array
    {
        $totals = [
            'expected_income' => '0.00',
            'expected_courier' => '0.00',
            'existing_income' => '0.00',
            'existing_courier' => '0.00',
        ];

        foreach ($buckets as $bucket) {
            $totals['expected_income'] = bcadd($totals['expected_income'], (string) $bucket['expected_income'], DecimalAmount::SCALE);
            $totals['expected_courier'] = bcadd($totals['expected_courier'], (string) $bucket['expected_courier'], DecimalAmount::SCALE);
            $totals['existing_income'] = bcadd($totals['existing_income'], (string) $bucket['existing_income'], DecimalAmount::SCALE);
            $totals['existing_courier'] = bcadd($totals['existing_courier'], (string) $bucket['existing_courier'], DecimalAmount::SCALE);
        }

        return $totals;
    }

    /**
     * @param  \Illuminate\Support\Collection<int, CourierRemittanceApplication>  $applications
     * @return array{rows: int, gross: string, charge: string, net: string, currencies: list<string>}
     */
    private function applicationRemittanceTotals($applications): array
    {
        $totals = [
            'rows' => 0,
            'gross' => '0.00',
            'charge' => '0.00',
            'net' => '0.00',
            'currencies' => [],
        ];
        $currencies = [];

        foreach ($applications as $application) {
            $currency = $this->currencyCode($application->currency_code);
            if ($currency !== null) {
                $currencies[$currency] = true;
            }
            $totals['rows']++;
            $totals['gross'] = bcadd($totals['gross'], $this->moneyOrZero($application->gross_remittance_amount), DecimalAmount::SCALE);
            $totals['charge'] = bcadd($totals['charge'], $this->moneyOrZero($application->courier_charge_amount), DecimalAmount::SCALE);
            $totals['net'] = bcadd($totals['net'], $this->moneyOrZero($application->net_remittance_amount), DecimalAmount::SCALE);
        }

        $totals['currencies'] = array_keys($currencies);
        sort($totals['currencies']);

        return $totals;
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
            'application_count' => $plan['application_count'] ?? 0,
            'already_complete_count' => $plan['already_complete_count'] ?? 0,
            'candidate_count' => $plan['candidate_count'] ?? 0,
            'missing_income_count' => $plan['missing_income_count'] ?? 0,
            'missing_courier_count' => $plan['missing_courier_count'] ?? 0,
            'blocked_count' => $plan['blocked_count'] ?? 0,
            'contribution_totals' => $plan['contribution_totals'] ?? [],
            'cra_remittance_totals' => $plan['cra_remittance_totals'] ?? [],
        ];
    }

    private function acquireAdvisoryLock(): bool
    {
        $result = DB::selectOne('SELECT GET_LOCK(?, 0) AS locked', [self::ADVISORY_LOCK_KEY]);

        return (int) ($result->locked ?? 0) === 1;
    }

    private function releaseAdvisoryLock(): void
    {
        DB::selectOne('SELECT RELEASE_LOCK(?) AS released', [self::ADVISORY_LOCK_KEY]);
    }

    private function nullableMoney(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return $this->money->tryNormalizeNonNegative($value)
                ?? (is_numeric($value) ? number_format((float) $value, 2, '.', '') : null);
        } catch (RuntimeException) {
            return null;
        }
    }

    private function moneyOrZero(mixed $value): string
    {
        return $this->nullableMoney($value) ?? '0.00';
    }

    private function currencyCode(mixed $code): ?string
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
}

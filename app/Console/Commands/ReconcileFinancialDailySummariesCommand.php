<?php

namespace App\Console\Commands;

use Feeder\Core\Models\CourierRemittanceApplication;
use Feeder\Core\Models\FinancialDailySummary;
use Feeder\Core\Models\FinancialSummaryContribution;
use Feeder\Core\Models\IntroducerBonusMonthlyBatch;
use Feeder\Core\Models\IntroducerBonusPayment;
use Feeder\Core\Models\ResellerPayment;
use Feeder\Core\Models\SupplierPayment;
use Feeder\Core\Support\DecimalAmount;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * Dry-run reconciliation of source ledgers vs persisted daily summary contributions.
 *
 * Detects missing contributions, duplicate active contribution rows for the same
 * (source_type, source_id, metric), and amount mismatches against the ledger.
 * Does not mutate historical financial records. Optional --repair is reserved and
 * refused until an explicitly authorized repair path is enabled.
 */
class ReconcileFinancialDailySummariesCommand extends Command
{
    protected $signature = 'finance:reconcile-daily-summaries
                            {--limit=200 : Max source rows to sample per family}
                            {--repair : Refused by default; no repair writes are performed}';

    protected $description = 'Dry-run compare remittance, payment, and introducer ledgers to daily summary contributions (no writes by default).';

    public function handle(): int
    {
        if (! Schema::hasTable('financial_daily_summaries')
            || ! Schema::hasTable('financial_summary_contributions')) {
            $this->warn('Summary tables are not available. Nothing to reconcile.');

            return self::SUCCESS;
        }

        if ((bool) $this->option('repair')) {
            $this->error('Repair is not enabled. Re-run without --repair for a dry-run report only.');

            return self::FAILURE;
        }

        $limit = max(1, (int) $this->option('limit'));
        $rows = [
            $this->reconcileRemittances($limit),
            $this->reconcilePayments(
                'Supplier payments',
                Schema::hasTable('supplier_payments'),
                SupplierPayment::class,
                FinancialSummaryContribution::SOURCE_SUPPLIER_PAYMENT,
                FinancialSummaryContribution::METRIC_SUPPLIER_PAYMENT,
                true,
                $limit,
            ),
            $this->reconcilePayments(
                'Reseller payments',
                Schema::hasTable('reseller_payments'),
                ResellerPayment::class,
                FinancialSummaryContribution::SOURCE_RESELLER_PAYMENT,
                FinancialSummaryContribution::METRIC_RESELLER_PAYMENT,
                true,
                $limit,
            ),
            $this->reconcileIntroducerBatches($limit),
            $this->reconcileIntroducerPayments($limit),
            $this->reconcileOrphanDuplicates($limit),
        ];

        $this->info('Dry-run only. No rows were written.');
        $this->table(
            ['Family', 'Sampled', 'Present', 'Missing', 'Duplicates', 'Mismatched', 'Notes'],
            array_map(static fn (array $row): array => [
                $row['family'],
                (string) $row['sampled'],
                (string) $row['present'],
                (string) $row['missing'],
                (string) $row['duplicates'],
                (string) $row['mismatched'],
                $row['notes'],
            ], $rows),
        );

        $this->line('Persisted daily summary rows: '.(string) FinancialDailySummary::query()->count());

        $anyIssue = collect($rows)->contains(
            static fn (array $row): bool => $row['missing'] > 0 || $row['duplicates'] > 0 || $row['mismatched'] > 0,
        );
        if ($anyIssue) {
            $this->warn('Reconciliation found missing, duplicate, and/or mismatched contributions. Backfill/repair requires explicit authorization and is not executed here.');
        }

        return self::SUCCESS;
    }

    /**
     * @return array{family: string, sampled: int, present: int, missing: int, duplicates: int, mismatched: int, notes: string}
     */
    private function reconcileRemittances(int $limit): array
    {
        if (! Schema::hasTable('courier_remittance_applications')) {
            return $this->skipped('Remittances', 'courier_remittance_applications missing');
        }

        $applications = CourierRemittanceApplication::query()
            ->orderByDesc('id')
            ->limit($limit)
            ->get(['id', 'gross_remittance_amount', 'courier_charge_amount']);

        $present = 0;
        $missing = 0;
        $duplicates = 0;
        $mismatched = 0;

        foreach ($applications as $application) {
            $incomeRows = $this->activeContributions(
                FinancialSummaryContribution::SOURCE_COURIER_REMITTANCE,
                (int) $application->id,
                FinancialSummaryContribution::METRIC_INCOME,
            );
            $courierRows = $this->activeContributions(
                FinancialSummaryContribution::SOURCE_COURIER_REMITTANCE,
                (int) $application->id,
                FinancialSummaryContribution::METRIC_COURIER,
            );

            if ($incomeRows->count() > 1) {
                $duplicates++;
            }
            if ($courierRows->count() > 1) {
                $duplicates++;
            }

            if ($incomeRows->isEmpty() || $courierRows->isEmpty()) {
                $missing++;

                continue;
            }

            $present++;

            $courierExpected = $this->normalizeMoney($application->courier_charge_amount);
            $courierActual = $courierRows->first()?->amount_present
                ? $this->normalizeMoney($courierRows->first()->amount)
                : null;

            // Income may use bank-transfer eligible amount instead of gross; courier
            // charge is always the remittance courier_charge_amount when present.
            if ($courierExpected !== null && $courierActual !== null
                && bccomp($courierExpected, $courierActual, DecimalAmount::SCALE) !== 0) {
                $mismatched++;
            } elseif ($courierExpected === null && ($courierRows->first()?->amount_present ?? false)) {
                $mismatched++;
            } elseif ($courierExpected !== null && ! ($courierRows->first()?->amount_present ?? false)) {
                $mismatched++;
            }
        }

        return [
            'family' => 'Remittances (income+courier)',
            'sampled' => $applications->count(),
            'present' => $present,
            'missing' => $missing,
            'duplicates' => $duplicates,
            'mismatched' => $mismatched,
            'notes' => 'Missing requires both metrics; courier amount mismatch checked; income basis may be bank transfer',
        ];
    }

    /**
     * @param  class-string  $modelClass
     * @return array{family: string, sampled: int, present: int, missing: int, duplicates: int, mismatched: int, notes: string}
     */
    private function reconcilePayments(
        string $family,
        bool $tableReady,
        string $modelClass,
        string $sourceType,
        string $metric,
        bool $signedReversals,
        int $limit,
    ): array {
        if (! $tableReady) {
            return $this->skipped($family, 'payment table missing');
        }

        $payments = $modelClass::query()
            ->orderByDesc('id')
            ->limit($limit)
            ->get(['id', 'amount', 'entry_type']);

        $present = 0;
        $missing = 0;
        $duplicates = 0;
        $mismatched = 0;

        foreach ($payments as $payment) {
            $rows = $this->activeContributions($sourceType, (int) $payment->id, $metric);

            if ($rows->count() > 1) {
                $duplicates++;
            }

            if ($rows->isEmpty()) {
                $missing++;

                continue;
            }

            $present++;

            $raw = $this->normalizeMoney($payment->amount);
            if ($raw === null) {
                if ($rows->first()?->amount_present) {
                    $mismatched++;
                }

                continue;
            }

            $entryType = strtoupper(trim((string) ($payment->entry_type ?? '')));
            $expected = ($signedReversals && $entryType === 'REVERSAL')
                ? bcmul($raw, '-1', DecimalAmount::SCALE)
                : $raw;

            $actual = $rows->first()?->amount_present
                ? $this->normalizeMoney($rows->first()->amount)
                : null;

            if ($actual === null || bccomp($expected, $actual, DecimalAmount::SCALE) !== 0) {
                $mismatched++;
            }
        }

        return [
            'family' => $family,
            'sampled' => $payments->count(),
            'present' => $present,
            'missing' => $missing,
            'duplicates' => $duplicates,
            'mismatched' => $mismatched,
            'notes' => 'Confirmed payment / reversal ledger rows; reversals expected negative in summary',
        ];
    }

    /**
     * @return array{family: string, sampled: int, present: int, missing: int, duplicates: int, mismatched: int, notes: string}
     */
    private function reconcileIntroducerBatches(int $limit): array
    {
        if (! Schema::hasTable('introducer_bonus_monthly_batches')) {
            return $this->skipped('Introducer reserve', 'introducer_bonus_monthly_batches missing');
        }

        $batches = IntroducerBonusMonthlyBatch::query()
            ->orderByDesc('id')
            ->limit($limit)
            ->get(['id', 'payable_total']);

        $present = 0;
        $missing = 0;
        $duplicates = 0;
        $mismatched = 0;

        foreach ($batches as $batch) {
            $rows = $this->activeContributions(
                FinancialSummaryContribution::SOURCE_INTRODUCER_BATCH,
                (int) $batch->id,
                FinancialSummaryContribution::METRIC_INTRODUCER_RESERVE,
            );

            if ($rows->count() > 1) {
                $duplicates++;
            }

            if ($rows->isEmpty()) {
                $missing++;

                continue;
            }

            $present++;

            $expected = $this->normalizeMoney($batch->payable_total);
            $actual = $rows->first()?->amount_present
                ? $this->normalizeMoney($rows->first()->amount)
                : null;

            if ($expected === null && ($rows->first()?->amount_present ?? false)) {
                $mismatched++;
            } elseif ($expected !== null && ($actual === null || bccomp($expected, $actual, DecimalAmount::SCALE) !== 0)) {
                $mismatched++;
            }
        }

        return [
            'family' => 'Introducer reserve',
            'sampled' => $batches->count(),
            'present' => $present,
            'missing' => $missing,
            'duplicates' => $duplicates,
            'mismatched' => $mismatched,
            'notes' => 'Generated monthly batch payable totals',
        ];
    }

    /**
     * @return array{family: string, sampled: int, present: int, missing: int, duplicates: int, mismatched: int, notes: string}
     */
    private function reconcileIntroducerPayments(int $limit): array
    {
        if (! Schema::hasTable('introducer_bonus_payments')) {
            return $this->skipped('Introducer paid', 'introducer_bonus_payments missing');
        }

        $payments = IntroducerBonusPayment::query()
            ->orderByDesc('id')
            ->limit($limit)
            ->get(['id', 'amount']);

        $present = 0;
        $missing = 0;
        $duplicates = 0;
        $mismatched = 0;

        foreach ($payments as $payment) {
            $rows = $this->activeContributions(
                FinancialSummaryContribution::SOURCE_INTRODUCER_PAYMENT,
                (int) $payment->id,
                FinancialSummaryContribution::METRIC_INTRODUCER_PAID,
            );

            if ($rows->count() > 1) {
                $duplicates++;
            }

            if ($rows->isEmpty()) {
                $missing++;

                continue;
            }

            $present++;

            $expected = $this->normalizeMoney($payment->amount);
            $actual = $rows->first()?->amount_present
                ? $this->normalizeMoney($rows->first()->amount)
                : null;

            if ($expected === null && ($rows->first()?->amount_present ?? false)) {
                $mismatched++;
            } elseif ($expected !== null && ($actual === null || bccomp($expected, $actual, DecimalAmount::SCALE) !== 0)) {
                $mismatched++;
            }
        }

        return [
            'family' => 'Introducer paid',
            'sampled' => $payments->count(),
            'present' => $present,
            'missing' => $missing,
            'duplicates' => $duplicates,
            'mismatched' => $mismatched,
            'notes' => 'paid_on cash rows',
        ];
    }

    /**
     * Independent scan for active contribution groups that violate source uniqueness.
     *
     * @return array{family: string, sampled: int, present: int, missing: int, duplicates: int, mismatched: int, notes: string}
     */
    private function reconcileOrphanDuplicates(int $limit): array
    {
        $groups = FinancialSummaryContribution::query()
            ->selectRaw('source_type, source_id, metric, COUNT(*) as active_count')
            ->whereNull('voided_at')
            ->groupBy('source_type', 'source_id', 'metric')
            ->havingRaw('COUNT(*) > 1')
            ->orderByDesc('active_count')
            ->limit($limit)
            ->get();

        return [
            'family' => 'Active contribution duplicates',
            'sampled' => $groups->count(),
            'present' => 0,
            'missing' => 0,
            'duplicates' => $groups->count(),
            'mismatched' => 0,
            'notes' => 'Independent GROUP BY over active contributions (should be blocked by unique index)',
        ];
    }

    /**
     * @return \Illuminate\Support\Collection<int, FinancialSummaryContribution>
     */
    private function activeContributions(string $sourceType, int $sourceId, string $metric)
    {
        return FinancialSummaryContribution::query()
            ->where('source_type', $sourceType)
            ->where('source_id', $sourceId)
            ->where('metric', $metric)
            ->whereNull('voided_at')
            ->get(['id', 'amount', 'amount_present']);
    }

    private function normalizeMoney(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_int($value) || is_float($value)) {
            $value = (string) $value;
        }

        if (! is_string($value) || preg_match('/^-?\d+(\.\d+)?$/', trim($value)) !== 1) {
            return null;
        }

        $trimmed = trim($value);
        $negative = str_starts_with($trimmed, '-');
        $normalized = bcadd($negative ? substr($trimmed, 1) : $trimmed, '0', DecimalAmount::SCALE);

        return $negative ? '-'.$normalized : $normalized;
    }

    /**
     * @return array{family: string, sampled: int, present: int, missing: int, duplicates: int, mismatched: int, notes: string}
     */
    private function skipped(string $family, string $notes): array
    {
        return [
            'family' => $family,
            'sampled' => 0,
            'present' => 0,
            'missing' => 0,
            'duplicates' => 0,
            'mismatched' => 0,
            'notes' => $notes,
        ];
    }
}

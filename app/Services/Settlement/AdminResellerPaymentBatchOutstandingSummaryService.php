<?php

namespace App\Services\Settlement;

use Feeder\Core\Models\ResellerSettlementBatch;
use Feeder\Core\Services\Settlement\ResellerSettlementDeductionEligibilityCollector;
use Feeder\Core\Services\Settlement\ResellerSettlementEligibilityCollector;
use Feeder\Core\Support\MoneyNormalizer;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Read-only outstanding Plus and Minus summaries for the Admin batches page.
 *
 * Plus counts persisted earning obligations that are not already on an invoice
 * line. Minus counts outstanding debt obligations that are not already on a
 * deduction line. Currencies are never added together. Neither summary creates
 * fines, invoices, or payments.
 */
class AdminResellerPaymentBatchOutstandingSummaryService
{
    public function __construct(
        private readonly AdminResellerSettlementManualGenerationService $markets,
        private readonly ResellerSettlementEligibilityCollector $earnings,
        private readonly ResellerSettlementDeductionEligibilityCollector $debts,
        private readonly MoneyNormalizer $money,
    ) {}

    /**
     * @return array{plus: array<string, mixed>, minus: array<string, mixed>}
     */
    public function summarize(): array
    {
        $timezone = (string) config('feeder.settlement.schedule_timezone', 'Asia/Colombo');

        if (! Schema::hasTable('reseller_earning_obligations') || ! Schema::hasTable('reseller_debt_obligations')) {
            return [
                'plus' => $this->emptySummary($timezone, ResellerSettlementBatch::REPORT_TYPE_PLUS),
                'minus' => $this->emptySummary($timezone, ResellerSettlementBatch::REPORT_TYPE_MINUS),
            ];
        }

        $plusOrders = [];
        $plusCount = 0;
        $plusTotals = [];
        $plusDates = [];
        $minusOrders = [];
        $minusCount = 0;
        $minusTotals = [];
        $minusDates = [];
        $plusErrors = [];
        $minusErrors = [];

        foreach ($this->markets->listEligibleMarkets() as $market) {
            try {
                $collected = $this->earnings->collectOutstanding($market);
            } catch (Throwable $exception) {
                report($exception);
                $plusErrors[] = strtoupper((string) $market->code).' earning eligibility could not be calculated.';
                $collected = null;
            }

            if (is_array($collected)) {
                foreach ($collected['payable_candidates'] as $candidate) {
                    $plusCount++;
                    $plusOrders[(int) $candidate['order_id']] = true;
                    $currency = strtoupper((string) ($candidate['currency_code'] ?? ''));
                    if ($currency !== '') {
                        $plusTotals[$currency] = $this->money->add(
                            $plusTotals[$currency] ?? '0.00',
                            (string) ($candidate['gross_reseller_profit'] ?? '0.00'),
                        );
                    }
                    $businessDate = (string) ($candidate['business_date'] ?? '');
                    if ($businessDate !== '') {
                        $plusDates[$businessDate] = true;
                    }
                }
            }

            try {
                $debts = $this->debts->collectOutstanding($market);
            } catch (Throwable $exception) {
                report($exception);
                $minusErrors[] = strtoupper((string) $market->code).' deduction eligibility could not be calculated.';
                $debts = null;
            }

            if (is_array($debts)) {
                foreach ($debts['candidates'] as $candidate) {
                    $minusCount++;
                    if (! empty($candidate['order_id'])) {
                        $minusOrders[(int) $candidate['order_id']] = true;
                    }
                    $currency = strtoupper((string) ($candidate['currency_code'] ?? ''));
                    if ($currency !== '') {
                        $minusTotals[$currency] = $this->money->add(
                            $minusTotals[$currency] ?? '0.00',
                            (string) ($candidate['outstanding_amount'] ?? '0.00'),
                        );
                    }
                    $effectiveDate = (string) ($candidate['effective_date'] ?? '');
                    if ($effectiveDate !== '') {
                        $minusDates[$effectiveDate] = true;
                    }
                }
            }
        }

        return [
            'plus' => $this->present(
                $timezone,
                ResellerSettlementBatch::REPORT_TYPE_PLUS,
                $plusCount,
                count($plusOrders),
                $plusTotals,
                array_keys($plusDates),
                $plusErrors,
            ),
            'minus' => $this->present(
                $timezone,
                ResellerSettlementBatch::REPORT_TYPE_MINUS,
                $minusCount,
                count($minusOrders),
                $minusTotals,
                array_keys($minusDates),
                $minusErrors,
            ),
        ];
    }

    /**
     * @param  array<string, string>  $totals
     * @param  list<string>  $businessDates
     * @param  list<string>  $errors
     * @return array<string, mixed>
     */
    private function present(
        string $timezone,
        string $reportType,
        int $recordCount,
        int $orderCount,
        array $totals,
        array $businessDates,
        array $errors,
    ): array {
        sort($businessDates);

        return [
            'eligible_record_count' => $recordCount,
            'eligible_order_count' => $orderCount,
            'totals_by_currency' => $this->presentTotals($totals),
            'business_dates' => $businessDates,
            'can_generate' => $recordCount > 0 && $errors === [],
            'last_automatic_generation_at' => $this->lastAutomaticGeneration($timezone, $reportType),
            'last_automatic_generation_timezone' => $timezone,
            'error' => $errors === [] ? null : implode(' ', $errors),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function emptySummary(string $timezone, string $reportType): array
    {
        return $this->present($timezone, $reportType, 0, 0, [], [], []);
    }

    /**
     * Latest persisted scheduled batch of this report type.
     *
     * A repeat run that only finds records already on an open batch does not
     * write a new timestamp. There is no separate generation-run table.
     */
    private function lastAutomaticGeneration(string $timezone, string $reportType): ?string
    {
        if (! Schema::hasTable('reseller_settlement_batches') || ! Schema::hasColumn('reseller_settlement_batches', 'report_type')) {
            return null;
        }

        $batch = ResellerSettlementBatch::query()
            ->where('generation_source', ResellerSettlementBatch::GENERATION_SOURCE_SCHEDULED)
            ->where('report_type', $reportType)
            ->whereNotNull('generated_at')
            ->orderByDesc('generated_at')
            ->orderByDesc('id')
            ->first();

        if ($batch === null || $batch->generated_at === null) {
            return null;
        }

        return $batch->generated_at->copy()->timezone($timezone)->format('Y-m-d H:i');
    }

    /**
     * @param  array<string, string>  $totals
     * @return list<array{currency: string, amount: string}>
     */
    private function presentTotals(array $totals): array
    {
        foreach (['LKR', 'MYR'] as $currency) {
            if (! array_key_exists($currency, $totals)) {
                $totals[$currency] = '0.00';
            }
        }

        uksort($totals, static function (string $left, string $right): int {
            $rank = ['LKR' => 0, 'MYR' => 1];

            return ($rank[$left] ?? 2) <=> ($rank[$right] ?? 2) ?: $left <=> $right;
        });

        $presented = [];

        foreach ($totals as $currency => $amount) {
            $presented[] = [
                'currency' => $currency,
                'amount' => $amount,
            ];
        }

        return $presented;
    }
}

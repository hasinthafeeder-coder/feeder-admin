<?php

namespace App\Services\Settlement;

use Feeder\Core\Models\SupplierSettlementBatch;
use Feeder\Core\Services\Settlement\SupplierSettlementPayableEligibilityEvaluator;
use Feeder\Core\Support\MoneyNormalizer;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Read-only outstanding supplier payable summary for the Admin batches page.
 *
 * Counts come from SupplierSettlementPayableEligibilityEvaluator. Payable
 * amounts use historical order_items.unit_cost_snapshot × quantity. Currencies
 * are never added together. Already invoiced items and returned references are
 * excluded by that evaluator.
 */
class AdminSupplierSettlementOutstandingSummaryService
{
    public function __construct(
        private readonly AdminSupplierSettlementManualGenerationService $markets,
        private readonly SupplierSettlementPayableEligibilityEvaluator $eligibility,
        private readonly MoneyNormalizer $money,
    ) {}

    /**
     * @return array{
     *     eligible_order_count: int,
     *     eligible_item_count: int,
     *     payable_totals_by_currency: list<array{currency: string, amount: string}>,
     *     business_dates: list<string>,
     *     can_generate: bool,
     *     last_automatic_generation_at: ?string,
     *     last_automatic_generation_timezone: string,
     *     error: ?string
     * }
     */
    public function summarize(): array
    {
        $timezone = (string) config('feeder.settlement.schedule_timezone', 'Asia/Colombo');
        $empty = $this->emptySummary($timezone);

        if (! Schema::hasTable('courier_receipt_import_rows') || ! Schema::hasTable('order_items')) {
            return $empty;
        }

        $orderIds = [];
        $itemCount = 0;
        $totals = [];
        $businessDates = [];
        $errors = [];

        foreach ($this->markets->listEligibleMarkets() as $market) {
            try {
                $collected = $this->eligibility->collectOutstandingPayableCandidates($market);
            } catch (Throwable $exception) {
                report($exception);
                $errors[] = strtoupper((string) $market->code).' eligibility could not be calculated.';

                continue;
            }

            foreach ($collected['candidates'] as $candidate) {
                $itemCount++;
                $orderIds[(int) $candidate['order']->id] = true;

                $currency = strtoupper((string) ($candidate['currency_code'] ?? ''));
                if ($currency !== '') {
                    $totals[$currency] = $this->money->add(
                        $totals[$currency] ?? '0.00',
                        (string) ($candidate['line_payable'] ?? '0.00'),
                    );
                }

                $businessDate = (string) ($candidate['receipt_business_date'] ?? '');
                if ($businessDate !== '') {
                    $businessDates[$businessDate] = true;
                }
            }
        }

        $dates = array_keys($businessDates);
        sort($dates);

        $automatic = $this->lastAutomaticGeneration($timezone);

        return [
            'eligible_order_count' => count($orderIds),
            'eligible_item_count' => $itemCount,
            'payable_totals_by_currency' => $this->presentTotals($totals),
            'business_dates' => $dates,
            'can_generate' => $itemCount > 0 && $errors === [],
            'last_automatic_generation_at' => $automatic,
            'last_automatic_generation_timezone' => $timezone,
            'error' => $errors === [] ? null : implode(' ', $errors),
        ];
    }

    /**
     * @return array{
     *     eligible_order_count: int,
     *     eligible_item_count: int,
     *     payable_totals_by_currency: list<array{currency: string, amount: string}>,
     *     business_dates: list<string>,
     *     can_generate: bool,
     *     last_automatic_generation_at: ?string,
     *     last_automatic_generation_timezone: string,
     *     error: ?string
     * }
     */
    private function emptySummary(string $timezone): array
    {
        return [
            'eligible_order_count' => 0,
            'eligible_item_count' => 0,
            'payable_totals_by_currency' => $this->presentTotals([]),
            'business_dates' => [],
            'can_generate' => false,
            'last_automatic_generation_at' => $this->lastAutomaticGeneration($timezone),
            'last_automatic_generation_timezone' => $timezone,
            'error' => null,
        ];
    }

    /**
     * Latest persisted scheduled batch creation time.
     *
     * Repeat runs that only rebuild an existing batch do not write a new
     * timestamp. There is no separate generation-run table.
     */
    private function lastAutomaticGeneration(string $timezone): ?string
    {
        if (! Schema::hasTable('supplier_settlement_batches')) {
            return null;
        }

        $batch = SupplierSettlementBatch::query()
            ->where('generation_source', SupplierSettlementBatch::GENERATION_SOURCE_SCHEDULED)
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

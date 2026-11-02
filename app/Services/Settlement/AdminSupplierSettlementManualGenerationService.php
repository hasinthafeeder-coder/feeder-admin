<?php

namespace App\Services\Settlement;

use Carbon\CarbonImmutable;
use Feeder\Core\Exceptions\SupplierSettlementException;
use Feeder\Core\Models\Market;
use Feeder\Core\Models\SupplierSettlementBatch;
use Feeder\Core\Models\SupplierSettlementInvoiceLine;
use Feeder\Core\Models\User;
use Feeder\Core\Services\Settlement\SupplierSettlementBatchService;
use Feeder\Core\Services\Settlement\SupplierSettlementGenerationService;
use Feeder\Core\Services\Settlement\SupplierSettlementPayableEligibilityEvaluator;
use Feeder\Core\Support\MarketBusinessDateResolver;
use Feeder\Core\Support\MoneyNormalizer;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Admin orchestration for manual supplier settlement preview and generation.
 *
 * Preview is read-only. Generation delegates batch create/rebuild and payable
 * persistence to feeder-core settlement services. Does not lock batches, prepare
 * bank exports, or mark suppliers as paid.
 */
class AdminSupplierSettlementManualGenerationService
{
    public const BATCH_TYPE_DAILY = SupplierSettlementBatch::KIND_DAILY;

    public const BATCH_TYPE_CATCH_UP = SupplierSettlementBatch::KIND_CATCH_UP;

    public function __construct(
        private readonly SupplierSettlementBatchService $batchService,
        private readonly SupplierSettlementGenerationService $generationService,
        private readonly SupplierSettlementPayableEligibilityEvaluator $eligibility,
        private readonly MarketBusinessDateResolver $businessDates,
        private readonly MoneyNormalizer $money,
    ) {}

    /**
     * Markets eligible for the Admin manual generation form.
     *
     * @return Collection<int, Market>
     */
    public function listEligibleMarkets(): Collection
    {
        $query = Market::query()->with('currency')->orderBy('code');

        if (Schema::hasColumn('markets', 'is_active')) {
            $query->where('is_active', true);
        }

        return $query->get()->filter(function (Market $market): bool {
            try {
                $this->businessDates->timezoneFor($market);

                return true;
            } catch (Throwable) {
                return false;
            }
        })->values();
    }

    /**
     * Read-only eligibility preview. Never creates batches, invoices, lines, or obligations.
     *
     * @return array{
     *     market_id: int,
     *     market_code: string,
     *     settlement_date: string,
     *     batch_type: string,
     *     timezone: string,
     *     eligible_item_count: int,
     *     eligible_order_count: int,
     *     supplier_count: int,
     *     suppliers: list<array<string, mixed>>,
     *     payable_totals_by_currency: list<array{currency: string, amount: string}>,
     *     skipped_candidate_count: int,
     *     is_empty: bool,
     *     rebuilds_open_daily_batch: bool,
     *     existing_open_daily_batch: ?array{uuid: string, batch_number: string, status: string},
     *     existing_non_open_daily_batch: ?array{uuid: string, batch_number: string, status: string},
     *     eligibility_note: string
     * }
     */
    public function preview(int $marketId, string $settlementDate, string $batchType): array
    {
        $resolved = $this->resolveGenerationRequest($marketId, $settlementDate, $batchType);
        $market = $resolved['market'];
        $settlementDate = $resolved['settlement_date'];
        $batchType = $resolved['batch_type'];
        $timezone = $resolved['timezone'];

        $existingDaily = $this->findExistingNonVoidedDailyBatch($market, $settlementDate);
        $rebuildsOpenDaily = $batchType === self::BATCH_TYPE_DAILY
            && $existingDaily !== null
            && $existingDaily->status === SupplierSettlementBatch::STATUS_OPEN;
        $existingNonOpenDaily = $batchType === self::BATCH_TYPE_DAILY
            && $existingDaily !== null
            && $existingDaily->status !== SupplierSettlementBatch::STATUS_OPEN
            ? $existingDaily
            : null;

        $probe = new SupplierSettlementBatch([
            'market_id' => $market->id,
            'settlement_date' => $settlementDate,
        ]);

        $collected = $this->eligibility->collectPayableCandidates($probe, $market);
        $summary = $this->summarizeCandidates($collected['candidates']);

        // OPEN daily rebuild clears that batch first, so its current lines become eligible again.
        // Include them in the read-only preview so operators see the rebuild outcome.
        if ($rebuildsOpenDaily && $existingDaily !== null) {
            $summary = $this->mergeOpenBatchLinesIntoPreviewSummary($summary, $existingDaily);
        }

        return [
            'market_id' => (int) $market->id,
            'market_code' => strtoupper((string) $market->code),
            'settlement_date' => $settlementDate,
            'batch_type' => $batchType,
            'timezone' => $timezone,
            'eligible_item_count' => $summary['eligible_item_count'],
            'eligible_order_count' => $summary['eligible_order_count'],
            'supplier_count' => $summary['supplier_count'],
            'suppliers' => $summary['suppliers'],
            'payable_totals_by_currency' => $summary['payable_totals_by_currency'],
            'skipped_candidate_count' => count($collected['exceptions']),
            'is_empty' => $summary['eligible_item_count'] === 0,
            'rebuilds_open_daily_batch' => $rebuildsOpenDaily,
            'existing_open_daily_batch' => $rebuildsOpenDaily && $existingDaily !== null
                ? [
                    'uuid' => (string) $existingDaily->uuid,
                    'batch_number' => (string) $existingDaily->batch_number,
                    'status' => (string) $existingDaily->status,
                ]
                : null,
            'existing_non_open_daily_batch' => $existingNonOpenDaily !== null
                ? [
                    'uuid' => (string) $existingNonOpenDaily->uuid,
                    'batch_number' => (string) $existingNonOpenDaily->batch_number,
                    'status' => (string) $existingNonOpenDaily->status,
                ]
                : null,
            'eligibility_note' => 'Eligibility is based on successful courier receipt confirmation for the selected market business date, not necessarily the order delivered_at date.',
        ];
    }

    /**
     * Confirm and generate a MANUAL settlement batch for the selected market/date/type.
     *
     * Revalidates eligibility server-side. Never trusts browser preview totals or IDs.
     * Does not mark suppliers as paid.
     *
     * @return array{
     *     ok: bool,
     *     message: string,
     *     batch: ?SupplierSettlementBatch
     * }
     */
    public function generate(
        int $marketId,
        string $settlementDate,
        string $batchType,
        User $actor,
    ): array {
        try {
            $resolved = $this->resolveGenerationRequest($marketId, $settlementDate, $batchType);
        } catch (ValidationException $exception) {
            throw $exception;
        }

        $market = $resolved['market'];
        $settlementDate = $resolved['settlement_date'];
        $batchType = $resolved['batch_type'];
        $at = $resolved['at'];

        $preview = $this->preview((int) $market->id, $settlementDate, $batchType);

        if ($preview['existing_non_open_daily_batch'] !== null) {
            $existing = $preview['existing_non_open_daily_batch'];

            return [
                'ok' => false,
                'message' => 'Cannot generate for this market and date: daily batch '
                    .$existing['batch_number'].' already exists with status '.$existing['status']
                    .'. LOCKED, CLOSED, and voided batches are never regenerated.',
                'batch' => null,
            ];
        }

        $wasExistingOpenDaily = $preview['rebuilds_open_daily_batch'] === true;

        // Allow OPEN daily rebuild even when exclusivity makes the pre-clear candidate set look empty.
        if ($preview['is_empty'] && ! $wasExistingOpenDaily) {
            return [
                'ok' => false,
                'message' => 'No eligible payable items were found for the selected market and settlement business date. A settlement batch was not created.',
                'batch' => null,
            ];
        }

        try {
            if ($batchType === self::BATCH_TYPE_DAILY) {
                $batch = $this->batchService->createOrGetDailyBatch(
                    $market,
                    $actor,
                    $at,
                    SupplierSettlementBatch::GENERATION_SOURCE_MANUAL,
                );
            } else {
                $batch = $this->batchService->createCatchUpBatch(
                    $market,
                    $actor,
                    CarbonImmutable::parse($settlementDate),
                    SupplierSettlementBatch::GENERATION_SOURCE_MANUAL,
                );
            }

            if ($batch->voided_at !== null) {
                return [
                    'ok' => false,
                    'message' => 'A voided settlement batch cannot be generated.',
                    'batch' => $batch,
                ];
            }

            if ($batch->status !== SupplierSettlementBatch::STATUS_OPEN) {
                return [
                    'ok' => false,
                    'message' => 'Only OPEN settlement batches can be generated or rebuilt. Batch '
                        .$batch->batch_number.' is '.$batch->status.'.',
                    'batch' => $batch,
                ];
            }

            $result = $this->generationService->generate($batch);
            $batch = $result['batch'];

            Log::info('supplier_settlement.admin_manual_generation.success', [
                'batch_id' => (int) $batch->id,
                'batch_number' => (string) $batch->batch_number,
                'market_id' => (int) $market->id,
                'market_code' => (string) $market->code,
                'settlement_date' => $settlementDate,
                'batch_type' => $batchType,
                'generation_source' => SupplierSettlementBatch::GENERATION_SOURCE_MANUAL,
                'actor_user_id' => (int) $actor->id,
                'invoice_count' => $result['invoice_count'],
                'payable_line_count' => $result['payable_line_count'],
                'payable_total' => $result['payable_total'],
                'rebuilt_open_daily' => $wasExistingOpenDaily,
            ]);

            $totalsLabel = $this->formatTotalsLabel($result['payable_totals_by_currency']);
            $rebuildNote = $wasExistingOpenDaily
                ? ' Existing OPEN daily batch '.$batch->batch_number.' was rebuilt from current eligibility.'
                : '';

            return [
                'ok' => true,
                'message' => 'Settlement batch '.$batch->batch_number.' generated successfully with '
                    .$result['invoice_count'].' supplier invoice(s) and '
                    .$result['payable_line_count'].' payable line(s)'
                    .($totalsLabel !== '' ? ' totaling '.$totalsLabel : '')
                    .'. Suppliers were not marked as paid.'
                    .$rebuildNote,
                'batch' => $batch,
            ];
        } catch (SupplierSettlementException $exception) {
            Log::warning('supplier_settlement.admin_manual_generation.failed', [
                'market_id' => (int) $market->id,
                'settlement_date' => $settlementDate,
                'batch_type' => $batchType,
                'actor_user_id' => (int) $actor->id,
                'error_code' => $exception->errorCode,
            ]);

            return [
                'ok' => false,
                'message' => $this->describeGenerationFailure($exception),
                'batch' => null,
            ];
        } catch (Throwable $exception) {
            Log::error('supplier_settlement.admin_manual_generation.unexpected', [
                'market_id' => (int) $market->id,
                'settlement_date' => $settlementDate,
                'batch_type' => $batchType,
                'actor_user_id' => (int) $actor->id,
                'exception_class' => $exception::class,
            ]);

            return [
                'ok' => false,
                'message' => 'Settlement generation could not be completed. Review eligibility and try again.',
                'batch' => null,
            ];
        }
    }

    /**
     * @return array{
     *     market: Market,
     *     settlement_date: string,
     *     batch_type: string,
     *     timezone: string,
     *     at: CarbonImmutable
     * }
     */
    private function resolveGenerationRequest(int $marketId, string $settlementDate, string $batchType): array
    {
        $batchType = strtoupper(trim($batchType));
        if (! in_array($batchType, [self::BATCH_TYPE_DAILY, self::BATCH_TYPE_CATCH_UP], true)) {
            throw ValidationException::withMessages([
                'batch_type' => ['Batch type must be DAILY or CATCH_UP.'],
            ]);
        }

        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $settlementDate)) {
            throw ValidationException::withMessages([
                'settlement_date' => ['Settlement business date must use YYYY-MM-DD format.'],
            ]);
        }

        try {
            $parsedDate = CarbonImmutable::createFromFormat('Y-m-d', $settlementDate);
            if ($parsedDate === false || $parsedDate->format('Y-m-d') !== $settlementDate) {
                throw ValidationException::withMessages([
                    'settlement_date' => ['Settlement business date is invalid.'],
                ]);
            }
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable) {
            throw ValidationException::withMessages([
                'settlement_date' => ['Settlement business date is invalid.'],
            ]);
        }

        $market = Market::query()->with('currency')->whereKey($marketId)->first();
        if ($market === null) {
            throw ValidationException::withMessages([
                'market_id' => ['Selected market was not found.'],
            ]);
        }

        if (Schema::hasColumn('markets', 'is_active') && $market->is_active === false) {
            throw ValidationException::withMessages([
                'market_id' => ['Selected market is not active.'],
            ]);
        }

        try {
            $timezone = $this->businessDates->timezoneFor($market);
        } catch (Throwable) {
            throw ValidationException::withMessages([
                'market_id' => ['Selected market has no configured business timezone.'],
            ]);
        }

        $at = CarbonImmutable::parse($settlementDate.' 12:00:00', $timezone);
        $resolvedBusinessDate = $this->businessDates->businessDateString($market, $at);
        if ($resolvedBusinessDate !== $settlementDate) {
            throw ValidationException::withMessages([
                'settlement_date' => ['Settlement business date could not be resolved in the market timezone.'],
            ]);
        }

        return [
            'market' => $market,
            'settlement_date' => $settlementDate,
            'batch_type' => $batchType,
            'timezone' => $timezone,
            'at' => $at,
        ];
    }

    private function findExistingNonVoidedDailyBatch(Market $market, string $settlementDate): ?SupplierSettlementBatch
    {
        return SupplierSettlementBatch::query()
            ->where('market_id', $market->id)
            ->whereDate('settlement_date', $settlementDate)
            ->where('kind', SupplierSettlementBatch::KIND_DAILY)
            ->whereNull('voided_at')
            ->first();
    }

    /**
     * @param  list<array<string, mixed>>  $candidates
     * @return array{
     *     eligible_item_count: int,
     *     eligible_order_count: int,
     *     supplier_count: int,
     *     suppliers: list<array<string, mixed>>,
     *     payable_totals_by_currency: list<array{currency: string, amount: string}>,
     *     order_item_ids: array<int, true>
     * }
     */
    private function summarizeCandidates(array $candidates): array
    {
        /** @var array<string, array<string, mixed>> $bySupplierCurrency */
        $bySupplierCurrency = [];
        $orderIds = [];
        $orderItemIds = [];
        $totalsByCurrency = [];

        foreach ($candidates as $candidate) {
            $companyId = (int) $candidate['supplier_company_id'];
            $currency = strtoupper((string) $candidate['currency_code']);
            $key = $companyId.':'.$currency;
            $orderId = (int) $candidate['order']->id;
            $orderItemId = (int) $candidate['order_item']->id;
            $orderIds[$orderId] = true;
            $orderItemIds[$orderItemId] = true;

            if (! isset($bySupplierCurrency[$key])) {
                $bySupplierCurrency[$key] = [
                    'supplier_company_id' => $companyId,
                    'supplier_company_name' => (string) $candidate['supplier_company_name'],
                    'currency_code' => $currency,
                    'item_count' => 0,
                    'order_ids' => [],
                    'payable_total' => '0.00',
                ];
            }

            $bySupplierCurrency[$key]['item_count']++;
            $bySupplierCurrency[$key]['order_ids'][$orderId] = true;
            $bySupplierCurrency[$key]['payable_total'] = $this->money->add(
                $bySupplierCurrency[$key]['payable_total'],
                (string) $candidate['line_payable'],
            );

            $totalsByCurrency[$currency] = $this->money->add(
                $totalsByCurrency[$currency] ?? '0.00',
                (string) $candidate['line_payable'],
            );
        }

        return $this->finalizePreviewSummary($bySupplierCurrency, $orderIds, $orderItemIds, $totalsByCurrency);
    }

    /**
     * @param  array{
     *     eligible_item_count: int,
     *     eligible_order_count: int,
     *     supplier_count: int,
     *     suppliers: list<array<string, mixed>>,
     *     payable_totals_by_currency: list<array{currency: string, amount: string}>,
     *     order_item_ids: array<int, true>
     * }  $summary
     * @return array{
     *     eligible_item_count: int,
     *     eligible_order_count: int,
     *     supplier_count: int,
     *     suppliers: list<array<string, mixed>>,
     *     payable_totals_by_currency: list<array{currency: string, amount: string}>,
     *     order_item_ids: array<int, true>
     * }
     */
    private function mergeOpenBatchLinesIntoPreviewSummary(array $summary, SupplierSettlementBatch $openBatch): array
    {
        $lines = SupplierSettlementInvoiceLine::query()
            ->select('supplier_settlement_invoice_lines.*')
            ->join(
                'supplier_settlement_invoices',
                'supplier_settlement_invoices.id',
                '=',
                'supplier_settlement_invoice_lines.invoice_id'
            )
            ->where('supplier_settlement_invoices.batch_id', $openBatch->id)
            ->with('invoice')
            ->orderBy('supplier_settlement_invoice_lines.id')
            ->get();

        if ($lines->isEmpty()) {
            return $summary;
        }

        $pseudoCandidates = [];
        foreach ($lines as $line) {
            $orderItemId = (int) $line->order_item_id;
            if (isset($summary['order_item_ids'][$orderItemId])) {
                continue;
            }

            $pseudoCandidates[] = [
                'supplier_company_id' => (int) $line->invoice->supplier_company_id,
                'supplier_company_name' => (string) $line->invoice->supplier_company_name_snapshot,
                'currency_code' => strtoupper((string) $line->currency_code_snapshot),
                'line_payable' => (string) $line->line_payable,
                'order' => (object) ['id' => (int) $line->order_id],
                'order_item' => (object) ['id' => $orderItemId],
            ];
        }

        if ($pseudoCandidates === []) {
            return $summary;
        }

        $openSummary = $this->summarizeCandidates($pseudoCandidates);

        /** @var array<string, array<string, mixed>> $bySupplierCurrency */
        $bySupplierCurrency = [];
        $orderIds = [];
        $orderItemIds = $summary['order_item_ids'];
        $totalsByCurrency = [];

        foreach (array_merge($summary['suppliers'], $openSummary['suppliers']) as $row) {
            $key = $row['supplier_company_id'].':'.$row['currency_code'];
            if (! isset($bySupplierCurrency[$key])) {
                $bySupplierCurrency[$key] = [
                    'supplier_company_id' => $row['supplier_company_id'],
                    'supplier_company_name' => $row['supplier_company_name'],
                    'currency_code' => $row['currency_code'],
                    'item_count' => 0,
                    'order_ids' => [],
                    'payable_total' => '0.00',
                ];
            }

            $bySupplierCurrency[$key]['item_count'] += (int) $row['item_count'];
            $bySupplierCurrency[$key]['payable_total'] = $this->money->add(
                $bySupplierCurrency[$key]['payable_total'],
                (string) $row['payable_total'],
            );
            for ($i = 0; $i < (int) $row['order_count']; $i++) {
                $token = $key.'-'.$i.'-'.$bySupplierCurrency[$key]['item_count'];
                $bySupplierCurrency[$key]['order_ids'][$token] = true;
                $orderIds[$token] = true;
            }
        }

        foreach ($openSummary['order_item_ids'] as $orderItemId => $flag) {
            $orderItemIds[$orderItemId] = $flag;
        }

        foreach (array_merge($summary['payable_totals_by_currency'], $openSummary['payable_totals_by_currency']) as $total) {
            $currency = $total['currency'];
            $totalsByCurrency[$currency] = $this->money->add(
                $totalsByCurrency[$currency] ?? '0.00',
                (string) $total['amount'],
            );
        }

        return $this->finalizePreviewSummary($bySupplierCurrency, $orderIds, $orderItemIds, $totalsByCurrency);
    }

    /**
     * @param  array<string, array<string, mixed>>  $bySupplierCurrency
     * @param  array<int|string, true>  $orderIds
     * @param  array<int, true>  $orderItemIds
     * @param  array<string, string>  $totalsByCurrency
     * @return array{
     *     eligible_item_count: int,
     *     eligible_order_count: int,
     *     supplier_count: int,
     *     suppliers: list<array<string, mixed>>,
     *     payable_totals_by_currency: list<array{currency: string, amount: string}>,
     *     order_item_ids: array<int, true>
     * }
     */
    private function finalizePreviewSummary(
        array $bySupplierCurrency,
        array $orderIds,
        array $orderItemIds,
        array $totalsByCurrency,
    ): array {
        $suppliers = [];
        foreach ($bySupplierCurrency as $row) {
            $suppliers[] = [
                'supplier_company_id' => $row['supplier_company_id'],
                'supplier_company_name' => $row['supplier_company_name'],
                'currency_code' => $row['currency_code'],
                'item_count' => $row['item_count'],
                'order_count' => count($row['order_ids']),
                'payable_total' => $row['payable_total'],
            ];
        }

        usort($suppliers, static function (array $left, array $right): int {
            $byName = strcmp($left['supplier_company_name'], $right['supplier_company_name']);
            if ($byName !== 0) {
                return $byName;
            }

            return strcmp($left['currency_code'], $right['currency_code']);
        });

        ksort($totalsByCurrency);
        $payableTotalsByCurrency = [];
        foreach ($totalsByCurrency as $currency => $amount) {
            $payableTotalsByCurrency[] = [
                'currency' => $currency,
                'amount' => $amount,
            ];
        }

        return [
            'eligible_item_count' => count($orderItemIds),
            'eligible_order_count' => count($orderIds),
            'supplier_count' => count(array_unique(array_column($suppliers, 'supplier_company_id'))),
            'suppliers' => $suppliers,
            'payable_totals_by_currency' => $payableTotalsByCurrency,
            'order_item_ids' => $orderItemIds,
        ];
    }

    /**
     * @param  array<string, string>  $payableTotalsByCurrency
     */
    private function formatTotalsLabel(array $payableTotalsByCurrency): string
    {
        if ($payableTotalsByCurrency === []) {
            return '';
        }

        ksort($payableTotalsByCurrency);
        $parts = [];
        foreach ($payableTotalsByCurrency as $currency => $amount) {
            $parts[] = strtoupper((string) $currency).' '.number_format((float) $amount, 2);
        }

        return implode(' · ', $parts);
    }

    private function describeGenerationFailure(SupplierSettlementException $exception): string
    {
        return match ($exception->errorCode) {
            'SETTLEMENT_BATCH_VOIDED' => 'A voided settlement batch cannot be generated.',
            'SETTLEMENT_BATCH_NOT_OPEN' => 'Only OPEN settlement batches can be generated or rebuilt. LOCKED and CLOSED batches remain protected.',
            'SETTLEMENT_BATCH_MARKET_MISMATCH' => 'Settlement batch market validation failed. Refresh and try again.',
            'SETTLEMENT_PAYABLE_CONFLICT' => 'Settlement generation conflicted with a concurrent update. Refresh eligibility and try again.',
            'SETTLEMENT_INVALID_GENERATION_SOURCE' => 'Unsupported settlement generation source.',
            default => 'Settlement generation could not be completed. Review eligibility and try again.',
        };
    }
}

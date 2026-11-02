<?php

namespace App\Services\Settlement;

use Carbon\CarbonImmutable;
use Feeder\Core\Exceptions\ResellerSettlementException;
use Feeder\Core\Models\Market;
use Feeder\Core\Models\ResellerSettlementBatch;
use Feeder\Core\Models\User;
use Feeder\Core\Services\Settlement\ResellerSettlementBatchService;
use Feeder\Core\Services\Settlement\ResellerSettlementEligibilityCollector;
use Feeder\Core\Services\Settlement\ResellerSettlementGenerationService;
use Feeder\Core\Support\MarketBusinessDateResolver;
use Feeder\Core\Support\MoneyNormalizer;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Admin orchestration for manual reseller settlement preview and generation.
 *
 * Preview is read-only. Generation delegates to feeder-core and allocates debt.
 */
class AdminResellerSettlementManualGenerationService
{
    public const BATCH_TYPE_DAILY = ResellerSettlementBatch::KIND_DAILY;

    public const BATCH_TYPE_CATCH_UP = ResellerSettlementBatch::KIND_CATCH_UP;

    public function __construct(
        private readonly ResellerSettlementBatchService $batchService,
        private readonly ResellerSettlementGenerationService $generationService,
        private readonly ResellerSettlementEligibilityCollector $eligibility,
        private readonly MarketBusinessDateResolver $businessDates,
        private readonly MoneyNormalizer $money,
    ) {}

    /**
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
     * @return array<string, mixed>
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
            && $existingDaily->status === ResellerSettlementBatch::STATUS_OPEN;
        $existingNonOpenDaily = $batchType === self::BATCH_TYPE_DAILY
            && $existingDaily !== null
            && $existingDaily->status !== ResellerSettlementBatch::STATUS_OPEN
            ? $existingDaily
            : null;

        $probe = new ResellerSettlementBatch([
            'id' => $rebuildsOpenDaily ? $existingDaily->id : null,
            'market_id' => $market->id,
            'settlement_date' => $settlementDate,
        ]);

        $collected = $this->eligibility->collect($probe, $market, $rebuildsOpenDaily);
        $summary = $this->summarizeCandidates($collected['payable_candidates']);

        return [
            'market_id' => (int) $market->id,
            'market_code' => (string) $market->code,
            'settlement_date' => $settlementDate,
            'batch_type' => $batchType,
            'timezone' => $timezone,
            'eligible_earning_count' => count($collected['payable_candidates']),
            'review_item_count' => count($collected['review_candidates']),
            'skipped_already_allocated_count' => $collected['skipped_already_allocated_count'],
            'skipped_currency_mismatch_count' => $collected['skipped_currency_mismatch_count'] ?? 0,
            'reseller_count' => $summary['reseller_count'],
            'resellers' => $summary['resellers'],
            'gross_totals_by_currency' => $summary['gross_totals_by_currency'],
            'is_empty' => $collected['payable_candidates'] === [] && $collected['review_candidates'] === [],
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
            'eligibility_note' => 'Eligibility uses persisted reseller earning obligations for the selected market business date and market currency only. Preview never allocates debt or creates invoices. Negative gross profit is flagged for review and excluded from payouts. LKR and MYR are never mixed.',
        ];
    }

    /**
     * @return array{ok: bool, message: string, batch: ?ResellerSettlementBatch}
     */
    public function generate(int $marketId, string $settlementDate, string $batchType, User $actor): array
    {
        try {
            $resolved = $this->resolveGenerationRequest($marketId, $settlementDate, $batchType);
            $market = $resolved['market'];
            $settlementDate = $resolved['settlement_date'];
            $batchType = $resolved['batch_type'];
            $at = $resolved['at'];

            if ($batchType === self::BATCH_TYPE_DAILY) {
                $existing = $this->findExistingNonVoidedDailyBatch($market, $settlementDate);
                if ($existing !== null && $existing->status !== ResellerSettlementBatch::STATUS_OPEN) {
                    return [
                        'ok' => false,
                        'message' => 'A non-OPEN daily reseller batch already exists for this market and date ('.$existing->batch_number.'). Use Catch-up for additional runs, or open the existing batch.',
                        'batch' => $existing,
                    ];
                }

                $batch = $this->batchService->createOrGetDailyBatch(
                    $market,
                    $actor,
                    $at,
                    ResellerSettlementBatch::GENERATION_SOURCE_MANUAL,
                );
            } else {
                $batch = $this->batchService->createCatchUpBatch(
                    $market,
                    $actor,
                    $at,
                    ResellerSettlementBatch::GENERATION_SOURCE_MANUAL,
                );
            }

            $result = $this->generationService->generate($batch);

            $message = sprintf(
                'Reseller payment batch %s generated: %d invoice(s), %d earning line(s), %d review item(s). Debt was allocated atomically for this settlement. Invoices are unpaid until payment is recorded.',
                $result['batch']->batch_number,
                $result['invoice_count'],
                $result['earning_line_count'],
                $result['review_item_count'],
            );

            return [
                'ok' => true,
                'message' => $message,
                'batch' => $result['batch'],
            ];
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (ResellerSettlementException $exception) {
            return [
                'ok' => false,
                'message' => $exception->getMessage(),
                'batch' => null,
            ];
        } catch (Throwable $exception) {
            report($exception);

            return [
                'ok' => false,
                'message' => 'Reseller settlement generation failed unexpectedly. No partial settlement was committed.',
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
    public function resolveGenerationRequest(int $marketId, string $settlementDate, string $batchType): array
    {
        $market = Market::query()->with('currency')->find($marketId);
        if ($market === null) {
            throw ValidationException::withMessages([
                'market_id' => ['Select a valid market.'],
            ]);
        }

        $batchType = strtoupper(trim($batchType));
        if (! in_array($batchType, [self::BATCH_TYPE_DAILY, self::BATCH_TYPE_CATCH_UP], true)) {
            throw ValidationException::withMessages([
                'batch_type' => ['Batch type must be DAILY or CATCH_UP.'],
            ]);
        }

        $timezone = $this->businessDates->timezoneFor($market);
        $at = CarbonImmutable::parse($settlementDate.' 12:00:00', $timezone);
        $resolvedDate = $this->businessDates->businessDateString($market, $at);

        if ($resolvedDate !== $settlementDate) {
            throw ValidationException::withMessages([
                'settlement_date' => ['Settlement date must be a valid calendar date for the market timezone.'],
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

    private function findExistingNonVoidedDailyBatch(Market $market, string $settlementDate): ?ResellerSettlementBatch
    {
        return ResellerSettlementBatch::query()
            ->where('market_id', $market->id)
            ->whereDate('settlement_date', $settlementDate)
            ->where('kind', ResellerSettlementBatch::KIND_DAILY)
            ->whereNull('voided_at')
            ->first();
    }

    /**
     * @param  list<array<string, mixed>>  $candidates
     * @return array{
     *     reseller_count: int,
     *     resellers: list<array<string, mixed>>,
     *     gross_totals_by_currency: list<array{currency: string, amount: string}>
     * }
     */
    private function summarizeCandidates(array $candidates): array
    {
        /** @var array<string, array<string, mixed>> $byReseller */
        $byReseller = [];
        /** @var array<string, string> $byCurrency */
        $byCurrency = [];

        foreach ($candidates as $candidate) {
            $resellerId = (int) $candidate['reseller_id'];
            $currency = (string) $candidate['currency_code'];
            $key = $resellerId.':'.$currency;

            if (! isset($byReseller[$key])) {
                $byReseller[$key] = [
                    'reseller_id' => $resellerId,
                    'reseller_name' => (string) $candidate['reseller_name'],
                    'currency' => $currency,
                    'earning_count' => 0,
                    'gross_total' => '0.00',
                ];
            }

            $byReseller[$key]['earning_count']++;
            $byReseller[$key]['gross_total'] = $this->money->add(
                $byReseller[$key]['gross_total'],
                (string) $candidate['gross_reseller_profit'],
            );

            $byCurrency[$currency] = $this->money->add(
                $byCurrency[$currency] ?? '0.00',
                (string) $candidate['gross_reseller_profit'],
            );
        }

        ksort($byCurrency);

        return [
            'reseller_count' => count(array_unique(array_column($candidates, 'reseller_id'))),
            'resellers' => array_values($byReseller),
            'gross_totals_by_currency' => collect($byCurrency)
                ->map(static fn (string $amount, string $currency): array => [
                    'currency' => $currency,
                    'amount' => $amount,
                ])
                ->values()
                ->all(),
        ];
    }
}

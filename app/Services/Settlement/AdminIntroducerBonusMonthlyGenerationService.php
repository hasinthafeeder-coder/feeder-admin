<?php

namespace App\Services\Settlement;

use Carbon\CarbonImmutable;
use Feeder\Core\Models\IntroducerBonusLine;
use Feeder\Core\Models\IntroducerBonusMonthlyBatch;
use Feeder\Core\Models\Market;
use Feeder\Core\Models\User;
use Feeder\Core\Services\IntroducerBonus\IntroducerBonusMonthlySettlementService;
use Feeder\Core\Support\MarketBusinessDateResolver;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Admin and scheduled monthly introducer bonus run.
 *
 * generate() calls IntroducerBonusMonthlySettlementService::generate for each
 * eligible market and the previous completed market-local month. It does not
 * rebuild batches, record payments, or call supplier or reseller settlement
 * processors. The Artisan command settlement:process-monthly-introducer-bonus
 * uses this same method.
 */
class AdminIntroducerBonusMonthlyGenerationService
{
    public const LOCK_NAME = 'feeder:settlement:monthly-introducer-bonus-generation';

    public const LOCK_SECONDS = 10800;

    public function __construct(
        private readonly IntroducerBonusMonthlySettlementService $settlements,
        private readonly MarketBusinessDateResolver $businessDates,
        private readonly AdminSettlementGenerationGate $gate,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function describe(): array
    {
        $markets = [];
        $totals = [];
        $eligibleIntroducers = 0;
        $directChildOrders = 0;

        foreach ($this->eligibleMarkets() as $market) {
            [$year, $month] = $this->applicablePeriod($market);
            $summary = 'Eligibility summary is unavailable.';
            $existingBatch = null;
            $existing = 'Unknown';
            $error = null;
            $preview = null;

            try {
                $preview = $this->settlements->preview($market, $year, $month);
                $summary = $this->summarizePreview($preview);
            } catch (ValidationException $exception) {
                $error = collect($exception->errors())->flatten()->implode(' ');
            } catch (Throwable $exception) {
                report($exception);
                $error = $exception->getMessage();
            }

            try {
                $existingBatch = $this->findExistingBatch($market, $year, $month);
                $existing = $this->existingLabel($existingBatch);
            } catch (Throwable $exception) {
                report($exception);
                $existing = 'Unknown';
                $error ??= $exception->getMessage();
            }

            $presented = $this->presentMarketPreview($market, $year, $month, $preview, $existingBatch, $summary, $existing, $error);
            $eligibleIntroducers += (int) $presented['eligible_introducer_count'];
            $directChildOrders += (int) $presented['direct_child_order_count'];
            $currency = (string) $presented['currency_code'];

            if ($currency !== '') {
                $totals[$currency] = $this->addMoney(
                    $totals[$currency] ?? '0.00',
                    (string) $presented['payable_total'],
                );
            }

            $markets[] = $presented;
        }

        return [
            'generation_type' => 'Monthly introducer bonus',
            'invocation' => IntroducerBonusMonthlySettlementService::class.'::generate',
            'schedule' => 'settlement:process-monthly-introducer-bonus runs at 00:20 on the 1st and 2nd in the latest configured market timezone. The 2nd is an idempotent retry. OS cron must run schedule:run every minute. This page does not start the scheduler.',
            'warning' => 'The target month is the previous completed month in each market business timezone. Generate Monthly Bonuses calls the existing introducer bonus service for that period only. An existing batch is left unchanged. Generation does not record a payment and does not run supplier or reseller settlement.',
            'monthly_target' => $this->settlements->ownOrderTarget(),
            'eligible_introducer_count' => $eligibleIntroducers,
            'direct_child_order_count' => $directChildOrders,
            'totals_by_currency' => $this->currencyTotals($totals),
            'last_automatic_generation' => $this->lastAutomaticGeneration(),
            'markets' => $markets,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function generate(
        User $actor,
        string $generationSource = IntroducerBonusMonthlyBatch::GENERATION_SOURCE_MANUAL,
    ): array {
        if (! in_array($generationSource, [
            IntroducerBonusMonthlyBatch::GENERATION_SOURCE_MANUAL,
            IntroducerBonusMonthlyBatch::GENERATION_SOURCE_SCHEDULED,
        ], true)) {
            return $this->failed('Unsupported introducer bonus generation source.');
        }

        return $this->gate->attempt(self::LOCK_NAME, self::LOCK_SECONDS, function () use ($actor, $generationSource): array {
            $rows = [];
            $success = 0;
            $failed = 0;
            $skipped = 0;
            $generatedBatches = 0;
            $introducerCount = 0;
            $lineCount = 0;
            $totals = [];

            try {
                $markets = $this->eligibleMarkets();
            } catch (Throwable $exception) {
                report($exception);

                return $this->failed($exception->getMessage());
            }

            foreach ($markets as $market) {
                [$year, $month] = $this->applicablePeriod($market);
                $period = $this->periodLabel($year, $month);
                $code = strtoupper((string) $market->code);

                try {
                    $batch = $this->settlements->generate($market, $year, $month, $actor, $generationSource);
                    $success++;
                    $generatedBatches++;
                    $lines = (int) $batch->line_count;
                    $lineCount += $lines;
                    $introducers = $this->countIntroducers($batch);
                    if ($introducers !== null) {
                        $introducerCount += $introducers;
                    }
                    $currency = (string) $batch->currency_code_snapshot;
                    $totals[$currency] = $this->addMoney($totals[$currency] ?? '0.00', (string) $batch->payable_total);
                    $rows[] = [
                        'market_code' => $code,
                        'period' => $period,
                        'status' => 'success',
                        'detail' => sprintf(
                            'batch %s, introducers %s, lines %d, payable %s %s, status %s, source %s',
                            (string) $batch->batch_number,
                            $introducers === null ? 'unavailable' : (string) $introducers,
                            $lines,
                            (string) $batch->payable_total,
                            $currency,
                            (string) $batch->status,
                            (string) ($batch->generation_source ?? ''),
                        ),
                        'exceptions' => [],
                        'error_code' => '',
                        'error_message' => '',
                    ];
                } catch (ValidationException $exception) {
                    $classified = $this->classifyValidation($exception);

                    if ($classified['status'] === 'skipped') {
                        $skipped++;
                    } else {
                        $failed++;
                    }

                    $rows[] = [
                        'market_code' => $code,
                        'period' => $period,
                        'status' => $classified['status'],
                        'detail' => $classified['message'],
                        'exceptions' => [],
                        'error_code' => $classified['error_code'],
                        'error_message' => $classified['message'],
                    ];
                } catch (Throwable $exception) {
                    report($exception);
                    $failed++;
                    $rows[] = [
                        'market_code' => $code,
                        'period' => $period,
                        'status' => 'failed',
                        'detail' => $exception->getMessage(),
                        'exceptions' => [],
                        'error_code' => 'INTRODUCER_BONUS_UNEXPECTED',
                        'error_message' => $exception->getMessage(),
                    ];
                }
            }

            $result = [
                'outcome' => $this->outcome($success, $failed, $skipped),
                'message' => $this->resultMessage($generatedBatches, $introducerCount, $lineCount, $totals, $success, $skipped, $failed),
                'success_market_count' => $success,
                'failed_market_count' => $failed,
                'skipped_market_count' => $skipped,
                'generated_batch_count' => $generatedBatches,
                'eligible_introducer_count' => $introducerCount,
                'bonus_line_count' => $lineCount,
                'totals_by_currency' => $this->currencyTotals($totals),
                'generation_source' => $generationSource,
                'markets' => $rows,
            ];

            Log::info('introducer_bonus.admin_monthly_generation.completed', [
                'actor_user_id' => $actor->id,
                'outcome' => $result['outcome'],
                'success_market_count' => $success,
                'failed_market_count' => $failed,
                'skipped_market_count' => $skipped,
            ]);

            return $result;
        });
    }

    public function lockName(): string
    {
        return self::LOCK_NAME;
    }

    /**
     * @return array{0: int, 1: int}
     */
    public function applicablePeriod(Market $market): array
    {
        $period = $this->businessDates->resolve($market)->startOfMonth()->subMonth();

        return [(int) $period->year, (int) $period->month];
    }

    /**
     * @return Collection<int, Market>
     */
    protected function eligibleMarkets(): Collection
    {
        $query = Market::query()->with('currency')->orderBy('id');

        if ($this->marketsHaveIsActiveColumn()) {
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

    protected function findExistingBatch(Market $market, int $year, int $month): ?IntroducerBonusMonthlyBatch
    {
        return IntroducerBonusMonthlyBatch::query()
            ->where('market_id', $market->id)
            ->where('period_year', $year)
            ->where('period_month', $month)
            ->first();
    }

    /**
     * @param  array<string, mixed>  $preview
     */
    private function summarizePreview(array $preview): string
    {
        return sprintf(
            '%d eligible introducers, %d below target, %d already on a batch, %d payable lines, %s %s',
            count(is_array($preview['eligible_introducers'] ?? null) ? $preview['eligible_introducers'] : []),
            count(is_array($preview['ineligible_introducers'] ?? null) ? $preview['ineligible_introducers'] : []),
            count(is_array($preview['already_generated_introducer_ids'] ?? null) ? $preview['already_generated_introducer_ids'] : []),
            (int) ($preview['line_count'] ?? 0),
            (string) ($preview['payable_total'] ?? '0.00'),
            (string) ($preview['currency_code'] ?? ''),
        );
    }

    private function existingLabel(?IntroducerBonusMonthlyBatch $batch): string
    {
        if ($batch === null) {
            return 'None';
        }

        $settlement = $batch->status === IntroducerBonusMonthlyBatch::STATUS_PAID
            ? 'paid'
            : 'generated and unpaid';

        return $batch->batch_number.' ('.$settlement.', left unchanged if generation runs)';
    }

    /**
     * @param  array<string, mixed>|null  $preview
     * @return array<string, mixed>
     */
    private function presentMarketPreview(
        Market $market,
        int $year,
        int $month,
        ?array $preview,
        ?IntroducerBonusMonthlyBatch $existingBatch,
        string $summary,
        string $existing,
        ?string $error,
    ): array {
        $eligible = is_array($preview['eligible_introducers'] ?? null) ? $preview['eligible_introducers'] : [];
        $currency = strtoupper((string) ($preview['currency_code'] ?? $market->currency?->iso_code ?? ''));
        $rate = (string) ($preview['bonus_rate'] ?? '');
        $introducers = [];
        $knownOrders = false;
        $orderCount = 0;
        $knownAmounts = false;
        $payable = '0.00';

        foreach ($eligible as $row) {
            if (! is_array($row)) {
                continue;
            }

            if (array_key_exists('team_order_count', $row)) {
                $knownOrders = true;
                $orderCount += (int) $row['team_order_count'];
            }

            if (array_key_exists('amount', $row)) {
                $knownAmounts = true;
                $payable = $this->addMoney($payable, (string) $row['amount']);
            }

            $introducers[] = $this->presentIntroducer($row, $market, $rate, $currency, $existingBatch);
        }

        if (! $knownOrders) {
            $orderCount = (int) ($preview['line_count'] ?? 0);
        }

        if (! $knownAmounts) {
            $payable = $this->money($preview['payable_total'] ?? '0.00');
        }

        $batchStatus = 'No batch';
        $paymentStatus = 'Not generated';

        if ($existingBatch !== null) {
            $batchStatus = (string) $existingBatch->status;
            $paymentStatus = $existingBatch->status === IntroducerBonusMonthlyBatch::STATUS_PAID
                ? 'Paid'
                : 'Generated, unpaid';
        }

        return [
            'market_code' => strtoupper((string) $market->code),
            'market_name' => (string) ($preview['market_name'] ?? $market->name ?? $market->code),
            'timezone' => $this->businessDates->timezoneFor($market),
            'period' => $this->periodLabel($year, $month),
            'period_year' => $year,
            'period_month' => $month,
            'summary' => $summary,
            'existing' => $existing,
            'error' => $error,
            'currency_code' => $currency,
            'bonus_rate' => $rate,
            'eligible_introducer_count' => count($introducers),
            'below_target_count' => count(is_array($preview['ineligible_introducers'] ?? null) ? $preview['ineligible_introducers'] : []),
            'direct_child_order_count' => $orderCount,
            'payable_total' => $payable,
            'batch_number' => $existingBatch?->batch_number,
            'batch_status' => $batchStatus,
            'payment_status' => $paymentStatus,
            'introducers' => $introducers,
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function presentIntroducer(
        array $row,
        Market $market,
        string $rate,
        string $currency,
        ?IntroducerBonusMonthlyBatch $existingBatch,
    ): array {
        $own = (int) ($row['own_qualifying_order_count'] ?? 0);
        $exception = (bool) ($row['target_exception_applied'] ?? false);
        $target = $this->settlements->ownOrderTarget();
        $meetsTarget = $own >= $target;

        if ($meetsTarget) {
            $eligibility = 'Met the '.number_format($target).' own-order target';
        } elseif ($exception) {
            $eligibility = 'Target exception applied';
        } else {
            $eligibility = 'Below the '.number_format($target).' own-order target';
        }

        return [
            'introducer_user_id' => (int) ($row['introducer_user_id'] ?? 0),
            'introducer_name' => (string) ($row['introducer_name'] ?? ('#'.($row['introducer_user_id'] ?? ''))),
            'market_code' => strtoupper((string) $market->code),
            'own_qualifying_order_count' => $own,
            'monthly_target' => $target,
            'target_exception_applied' => $exception,
            'target_eligibility' => $eligibility,
            'direct_child_order_count' => (int) ($row['team_order_count'] ?? 0),
            'bonus_rate' => (string) ($row['bonus_rate'] ?? $rate),
            'amount' => $this->money($row['amount'] ?? '0.00'),
            'currency_code' => (string) ($row['currency_code'] ?? $currency),
            'batch_status' => $existingBatch === null ? 'No batch' : (string) $existingBatch->status,
            'payment_status' => $existingBatch === null
                ? 'Not generated'
                : ($existingBatch->status === IntroducerBonusMonthlyBatch::STATUS_PAID ? 'Paid' : 'Generated, unpaid'),
        ];
    }

    private function countIntroducers(IntroducerBonusMonthlyBatch $batch): ?int
    {
        if (! $batch->exists || $batch->id === null || ! $this->linesTableExists()) {
            return null;
        }

        return (int) IntroducerBonusLine::query()
            ->where('batch_id', $batch->id)
            ->distinct()
            ->count('introducer_user_id');
    }

    /**
     * @return array{generated_at: string, timezone: string, batch_number: string}|null
     */
    private function lastAutomaticGeneration(): ?array
    {
        if (! $this->batchesTableExists()) {
            return null;
        }

        try {
            $batch = IntroducerBonusMonthlyBatch::query()
                ->where('generation_source', IntroducerBonusMonthlyBatch::GENERATION_SOURCE_SCHEDULED)
                ->whereNotNull('generated_at')
                ->orderByDesc('generated_at')
                ->orderByDesc('id')
                ->first();
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }

        if ($batch === null || $batch->generated_at === null) {
            return null;
        }

        $timezone = (string) ($batch->timezone_snapshot ?: 'UTC');

        try {
            $timestamp = $batch->generated_at->timezone($timezone)->format('Y-m-d H:i');
        } catch (Throwable) {
            $timezone = 'UTC';
            $timestamp = $batch->generated_at->timezone('UTC')->format('Y-m-d H:i');
        }

        return [
            'generated_at' => $timestamp,
            'timezone' => $timezone,
            'batch_number' => (string) $batch->batch_number,
        ];
    }

    /**
     * @param  array<string, string>  $totals
     */
    private function resultMessage(
        int $generatedBatches,
        int $introducerCount,
        int $lineCount,
        array $totals,
        int $success,
        int $skipped,
        int $failed,
    ): string {
        $totalsLabel = $this->totalsLabel($totals);

        if ($generatedBatches === 0) {
            return sprintf(
                'No monthly introducer bonus batch was generated. Markets: success=%d, skipped=%d, failed=%d.',
                $success,
                $skipped,
                $failed,
            );
        }

        return sprintf(
            'Generated %d monthly %s, %d eligible %s, and %d bonus %s. Totals: %s. Markets: success=%d, skipped=%d, failed=%d.',
            $generatedBatches,
            $generatedBatches === 1 ? 'batch' : 'batches',
            $introducerCount,
            $introducerCount === 1 ? 'introducer' : 'introducers',
            $lineCount,
            $lineCount === 1 ? 'line' : 'lines',
            $totalsLabel === '' ? 'none' : $totalsLabel,
            $success,
            $skipped,
            $failed,
        );
    }

    /**
     * @param  array<string, string>  $totals
     * @return list<array{currency: string, amount: string}>
     */
    private function currencyTotals(array $totals): array
    {
        ksort($totals);
        $rows = [];

        foreach ($totals as $currency => $amount) {
            if ($currency === '') {
                continue;
            }

            $rows[] = [
                'currency' => $currency,
                'amount' => $this->money($amount),
            ];
        }

        return $rows;
    }

    /**
     * @param  array<string, string>  $totals
     */
    private function totalsLabel(array $totals): string
    {
        return collect($this->currencyTotals($totals))
            ->map(static fn (array $total): string => $total['currency'].' '.$total['amount'])
            ->implode(', ');
    }

    private function addMoney(string $left, string $right): string
    {
        return $this->money(((float) $left) + ((float) $right));
    }

    private function money(mixed $amount): string
    {
        return number_format((float) $amount, 2, '.', '');
    }

    private function batchesTableExists(): bool
    {
        try {
            return Schema::hasTable('introducer_bonus_monthly_batches');
        } catch (Throwable) {
            return false;
        }
    }

    private function linesTableExists(): bool
    {
        try {
            return Schema::hasTable('introducer_bonus_lines');
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @return array{status: string, message: string, error_code: string}
     */
    private function classifyValidation(ValidationException $exception): array
    {
        $errors = $exception->errors();
        $message = collect($errors)->flatten()->implode(' ');
        $batchText = collect($errors['batch'] ?? [])->implode(' ');
        $periodText = collect($errors['period'] ?? [])->implode(' ');

        if (str_contains($batchText, 'already exists')) {
            return [
                'status' => 'skipped',
                'message' => 'An introducer bonus batch already exists for this market and month. It was left unchanged.',
                'error_code' => 'INTRODUCER_BONUS_SKIPPED',
            ];
        }

        if (str_contains($periodText, 'No payable introducer bonus lines')) {
            return [
                'status' => 'skipped',
                'message' => 'No payable introducer bonus lines were found for this market and month. No batch was generated.',
                'error_code' => 'INTRODUCER_BONUS_SKIPPED',
            ];
        }

        return [
            'status' => 'failed',
            'message' => $message,
            'error_code' => 'INTRODUCER_BONUS_REJECTED',
        ];
    }

    private function periodLabel(int $year, int $month): string
    {
        return CarbonImmutable::create($year, $month, 1, 0, 0, 0, 'UTC')->format('F Y');
    }

    private function outcome(int $success, int $failed, int $skipped): string
    {
        if ($failed > 0 && $success === 0 && $skipped === 0) {
            return 'failed';
        }

        if ($failed > 0) {
            return 'partial';
        }

        if ($success === 0 && $skipped > 0) {
            return 'skipped';
        }

        return 'success';
    }

    /**
     * @return array<string, mixed>
     */
    private function failed(string $message): array
    {
        return [
            'outcome' => 'failed',
            'message' => $message,
            'success_market_count' => 0,
            'failed_market_count' => 1,
            'skipped_market_count' => 0,
            'markets' => [],
        ];
    }

    private function marketsHaveIsActiveColumn(): bool
    {
        try {
            return Schema::hasColumn('markets', 'is_active');
        } catch (Throwable) {
            return false;
        }
    }
}

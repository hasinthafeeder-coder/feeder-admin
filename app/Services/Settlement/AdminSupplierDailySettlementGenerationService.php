<?php

namespace App\Services\Settlement;

use Feeder\Core\Models\SupplierSettlementBatch;
use Feeder\Core\Models\User;
use Feeder\Core\Services\Settlement\SupplierSettlementDailyBatchProcessor;
use Feeder\Core\Support\MarketBusinessDateResolver;
use Feeder\Core\Support\MoneyNormalizer;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Admin page for the daily supplier settlement run.
 *
 * POST calls SupplierSettlementDailyBatchProcessor, the same service used by
 * settlement:process-daily-supplier-batches. It does not calculate payables,
 * lock batches, prepare bank exports, record payments, or call reseller or
 * introducer bonus generation.
 */
class AdminSupplierDailySettlementGenerationService
{
    public const COMMAND = 'settlement:process-daily-supplier-batches';

    /**
     * Shared Cache::lock name for Admin HTTP generation and the scheduled
     * settlement:process-daily-supplier-batches withoutOverlapping mutex
     * (see routes/console.php createMutexNameUsing).
     */
    public const LOCK_NAME = 'feeder:settlement:daily-supplier-generation';

    public const LOCK_SECONDS = 10800;

    public function __construct(
        private readonly SupplierSettlementDailyBatchProcessor $processor,
        private readonly AdminSupplierSettlementManualGenerationService $previews,
        private readonly MarketBusinessDateResolver $businessDates,
        private readonly AdminSettlementGenerationGate $gate,
        private readonly MoneyNormalizer $money,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function describe(): array
    {
        $markets = [];

        foreach ($this->previews->listEligibleMarkets() as $market) {
            $businessDate = $this->businessDates->businessDateString($market);
            $timezone = $this->businessDates->timezoneFor($market);
            $summary = 'Eligibility summary is unavailable.';
            $existing = 'Unknown';
            $error = null;

            try {
                $preview = $this->previews->preview(
                    (int) $market->id,
                    $businessDate,
                    AdminSupplierSettlementManualGenerationService::BATCH_TYPE_DAILY,
                );
                $summary = $this->summarizePreview($preview);
                $existing = $this->existingLabel($preview);
            } catch (ValidationException $exception) {
                $error = collect($exception->errors())->flatten()->implode(' ');
            } catch (Throwable $exception) {
                report($exception);
                $error = $exception->getMessage();
            }

            $markets[] = [
                'market_code' => strtoupper((string) $market->code),
                'timezone' => $timezone,
                'period' => $businessDate,
                'summary' => $summary,
                'existing' => $existing,
                'error' => $error,
            ];
        }

        return [
            'generation_type' => 'Supplier daily settlement',
            'invocation' => self::COMMAND,
            'schedule' => sprintf(
                'Daily at %s (%s) when the server runs schedule:run.',
                (string) config('feeder.settlement.schedule_time', '23:30'),
                (string) config('feeder.settlement.schedule_timezone', 'Asia/Colombo'),
            ),
            'warning' => 'Generate Now uses each market business date at the moment you submit. It runs the daily supplier processor only. It does not lock batches, prepare bank exports, record payments, or run reseller or introducer bonus generation.',
            'markets' => $markets,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function generate(User $actor): array
    {
        return $this->gate->attempt($this->lockName(), self::LOCK_SECONDS, function () use ($actor): array {
            try {
                $summary = $this->processor->process($actor);
            } catch (Throwable $exception) {
                report($exception);
                Log::error('supplier_settlement.admin_daily_generation.failed', [
                    'actor_user_id' => $actor->id,
                    'exception_class' => $exception::class,
                    'exception_message' => $exception->getMessage(),
                ]);

                return $this->failed(
                    'Supplier settlement batch generation failed unexpectedly. The previous run has stopped; you can try again. '.$exception->getMessage(),
                );
            }

            $result = $this->present(is_array($summary) ? $summary : []);

            Log::info('supplier_settlement.admin_daily_generation.completed', [
                'actor_user_id' => $actor->id,
                'outcome' => $result['outcome'],
                'success_market_count' => $result['success_market_count'],
                'failed_market_count' => $result['failed_market_count'],
                'skipped_market_count' => $result['skipped_market_count'],
            ]);

            return $result;
        });
    }

    /**
     * Manual batches-page generation. Uses the daily processor so the result
     * matches the scheduled command, including outstanding prior business dates.
     * Attribution is MANUAL so a click does not look like an automatic run.
     *
     * @return array<string, mixed>
     */
    public function generateEligible(User $actor): array
    {
        return $this->gate->attempt($this->lockName(), self::LOCK_SECONDS, function () use ($actor): array {
            try {
                $summary = $this->processor->process(
                    $actor,
                    null,
                    null,
                    SupplierSettlementBatch::GENERATION_SOURCE_MANUAL,
                );
            } catch (Throwable $exception) {
                report($exception);
                Log::error('supplier_settlement.admin_eligible_generation.failed', [
                    'actor_user_id' => $actor->id,
                    'exception_class' => $exception::class,
                    'exception_message' => $exception->getMessage(),
                ]);

                return $this->failedEligible(
                    'Supplier settlement batch generation failed unexpectedly. The previous run has stopped; you can try again. '.$exception->getMessage(),
                );
            }

            $result = $this->presentEligible(is_array($summary) ? $summary : []);

            Log::info('supplier_settlement.admin_eligible_generation.completed', [
                'actor_user_id' => $actor->id,
                'outcome' => $result['outcome'],
                'batches_generated' => $result['batches_generated'],
                'eligible_items_processed' => $result['eligible_items_processed'],
            ]);

            return $result;
        });
    }

    public function lockName(): string
    {
        return self::LOCK_NAME;
    }

    /**
     * @param  array<string, mixed>  $preview
     */
    private function summarizePreview(array $preview): string
    {
        $totals = $this->formatTotals($preview['payable_totals_by_currency'] ?? []);

        return sprintf(
            '%d payable items, %d orders, %d suppliers, %d skipped, totals %s',
            (int) ($preview['eligible_item_count'] ?? 0),
            (int) ($preview['eligible_order_count'] ?? 0),
            (int) ($preview['supplier_count'] ?? 0),
            (int) ($preview['skipped_candidate_count'] ?? 0),
            $totals,
        );
    }

    /**
     * @param  array<string, mixed>  $preview
     */
    private function existingLabel(array $preview): string
    {
        $nonOpen = $preview['existing_non_open_daily_batch'] ?? null;
        if (is_array($nonOpen)) {
            return $nonOpen['batch_number'].' ('.$nonOpen['status'].', generation will skip)';
        }

        $open = $preview['existing_open_daily_batch'] ?? null;
        if (is_array($open)) {
            return $open['batch_number'].' ('.$open['status'].', generation will fill this open batch)';
        }

        return 'None';
    }

    /**
     * @param  array<string, mixed>  $summary
     * @return array<string, mixed>
     */
    private function present(array $summary): array
    {
        $success = (int) ($summary['success_market_count'] ?? 0);
        $failed = (int) ($summary['failed_market_count'] ?? 0);
        $skipped = (int) ($summary['skipped_market_count'] ?? 0);
        $markets = [];

        foreach ($summary['markets'] ?? [] as $market) {
            if (! is_array($market)) {
                continue;
            }

            $status = (string) ($market['status'] ?? 'unknown');
            $markets[] = [
                'market_code' => strtoupper((string) ($market['market_code'] ?? $market['market_id'] ?? '?')),
                'period' => (string) ($market['settlement_date'] ?? ''),
                'status' => $status,
                'detail' => $this->detail($market, $status),
                'exceptions' => $this->exceptionLines($market['generation_exceptions'] ?? []),
                'error_code' => (string) ($market['error_code'] ?? ''),
                'error_message' => (string) ($market['error_message'] ?? ''),
            ];
        }

        return [
            'outcome' => $this->outcome($success, $failed, $skipped),
            'message' => sprintf('Markets: success=%d, skipped=%d, failed=%d.', $success, $skipped, $failed),
            'success_market_count' => $success,
            'failed_market_count' => $failed,
            'skipped_market_count' => $skipped,
            'markets' => $markets,
        ];
    }

    /**
     * @param  array<string, mixed>  $market
     */
    private function detail(array $market, string $status): string
    {
        if ($status === 'skipped') {
            return trim(sprintf(
                'batch %s status %s. %s',
                (string) ($market['batch_number'] ?? $market['batch_id'] ?? 'n/a'),
                (string) ($market['batch_status'] ?? 'n/a'),
                (string) ($market['reason'] ?? 'skipped'),
            ));
        }

        if ($status === 'failed') {
            $detail = trim((string) ($market['error_code'] ?? '').' '.(string) ($market['error_message'] ?? ''));
            $extra = $market['error_details'] ?? null;

            if (is_array($extra) && $extra !== []) {
                $encoded = json_encode($extra, JSON_UNESCAPED_UNICODE);
                $detail .= ' '.($encoded === false ? '' : $encoded);
            }

            return trim($detail);
        }

        return sprintf(
            'batch %s, invoices %d, payable lines %d, totals %s, skipped %d',
            (string) ($market['batch_number'] ?? $market['batch_id'] ?? 'n/a'),
            (int) ($market['invoice_count'] ?? 0),
            (int) ($market['payable_line_count'] ?? 0),
            $this->formatTotals($market['payable_totals_by_currency'] ?? []),
            (int) ($market['skipped_candidate_count'] ?? 0),
        );
    }

    /**
     * @return list<string>
     */
    private function exceptionLines(mixed $exceptions): array
    {
        if (! is_array($exceptions)) {
            return [];
        }

        $lines = [];

        foreach ($exceptions as $exception) {
            if (! is_array($exception)) {
                $lines[] = (string) $exception;

                continue;
            }

            $code = (string) ($exception['reason_code'] ?? $exception['error_code'] ?? 'EXCEPTION');
            $text = (string) ($exception['reason_detail'] ?? $exception['error_message'] ?? $exception['message'] ?? '');
            $lines[] = trim($code.($text !== '' ? ': '.$text : ''));
        }

        return $lines;
    }

    private function formatTotals(mixed $totals): string
    {
        if (! is_array($totals) || $totals === []) {
            return 'none';
        }

        $parts = [];

        foreach ($totals as $key => $value) {
            if (is_array($value)) {
                $parts[] = trim((string) ($value['currency'] ?? '').' '.(string) ($value['amount'] ?? ''));

                continue;
            }

            $parts[] = trim((string) $key.' '.(string) $value);
        }

        return $parts === [] ? 'none' : implode(', ', $parts);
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
     * @param  array<string, mixed>  $summary
     * @return array<string, mixed>
     */
    private function presentEligible(array $summary): array
    {
        $failed = (int) ($summary['failed_market_count'] ?? 0);
        $batches = 0;
        $items = 0;
        $totals = [];
        $failures = [];

        foreach ($summary['markets'] ?? [] as $market) {
            if (! is_array($market)) {
                continue;
            }

            if (($market['status'] ?? '') === 'success') {
                $lineCount = (int) ($market['payable_line_count'] ?? 0);
                $items += $lineCount;
                if ($lineCount > 0) {
                    $batches++;
                }

                foreach ($market['payable_totals_by_currency'] ?? [] as $currency => $amount) {
                    if (! is_string($currency) && ! is_int($currency)) {
                        continue;
                    }

                    $code = strtoupper((string) $currency);
                    if ($code === '') {
                        continue;
                    }

                    $totals[$code] = $this->money->add($totals[$code] ?? '0.00', (string) $amount);
                }

                continue;
            }

            if (($market['status'] ?? '') === 'failed') {
                $failures[] = trim(strtoupper((string) ($market['market_code'] ?? '?')).' '
                    .(string) ($market['error_code'] ?? '').' '
                    .(string) ($market['error_message'] ?? ''));
            }
        }

        $totalsText = $this->formatEligibleTotals($totals);

        if ($items === 0 && $failed === 0) {
            return [
                'outcome' => 'empty',
                'flash' => 'warning',
                'message' => 'No eligible supplier payable items were found. No supplier settlement batch was generated.',
                'batches_generated' => 0,
                'eligible_items_processed' => 0,
                'payable_totals_by_currency' => [],
                'success_market_count' => (int) ($summary['success_market_count'] ?? 0),
                'failed_market_count' => 0,
                'skipped_market_count' => (int) ($summary['skipped_market_count'] ?? 0),
                'markets' => [],
            ];
        }

        if ($items === 0 && $failed > 0) {
            return [
                'outcome' => 'failed',
                'flash' => 'error',
                'message' => 'Supplier settlement batch generation failed. '.implode(' ', $failures),
                'batches_generated' => 0,
                'eligible_items_processed' => 0,
                'payable_totals_by_currency' => [],
                'success_market_count' => (int) ($summary['success_market_count'] ?? 0),
                'failed_market_count' => $failed,
                'skipped_market_count' => (int) ($summary['skipped_market_count'] ?? 0),
                'markets' => [],
            ];
        }

        $message = sprintf(
            'Generated %d supplier settlement %s and %d eligible %s. Totals: %s.',
            $batches,
            $batches === 1 ? 'batch' : 'batches',
            $items,
            $items === 1 ? 'item' : 'items',
            $totalsText,
        );

        if ($failed > 0) {
            $message .= ' '.$failed.' market '.($failed === 1 ? 'run' : 'runs').' failed: '.implode(' ', $failures);
        }

        return [
            'outcome' => $failed > 0 ? 'partial' : 'success',
            'flash' => $failed > 0 ? 'error' : 'success',
            'message' => $message,
            'batches_generated' => $batches,
            'eligible_items_processed' => $items,
            'payable_totals_by_currency' => $this->totalsList($totals),
            'success_market_count' => (int) ($summary['success_market_count'] ?? 0),
            'failed_market_count' => $failed,
            'skipped_market_count' => (int) ($summary['skipped_market_count'] ?? 0),
            'markets' => [],
        ];
    }

    /**
     * @param  array<string, string>  $totals
     */
    private function formatEligibleTotals(array $totals): string
    {
        $list = $this->totalsList($totals);

        if ($list === []) {
            return 'none';
        }

        return implode(', ', array_map(
            static fn (array $total): string => $total['currency'].' '.$total['amount'],
            $list,
        ));
    }

    /**
     * @param  array<string, string>  $totals
     * @return list<array{currency: string, amount: string}>
     */
    private function totalsList(array $totals): array
    {
        ksort($totals);
        $list = [];

        foreach ($totals as $currency => $amount) {
            $list[] = [
                'currency' => $currency,
                'amount' => $amount,
            ];
        }

        return $list;
    }

    /**
     * @return array<string, mixed>
     */
    private function failedEligible(string $message): array
    {
        return [
            'outcome' => 'failed',
            'flash' => 'error',
            'message' => $message,
            'batches_generated' => 0,
            'eligible_items_processed' => 0,
            'payable_totals_by_currency' => [],
            'success_market_count' => 0,
            'failed_market_count' => 1,
            'skipped_market_count' => 0,
            'markets' => [],
        ];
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
}

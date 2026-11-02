<?php

namespace App\Services\Settlement;

use Feeder\Core\Models\ResellerSettlementBatch;
use Feeder\Core\Models\User;
use Feeder\Core\Services\Settlement\ResellerSettlementDailyBatchProcessor;
use Feeder\Core\Support\MarketBusinessDateResolver;
use Feeder\Core\Support\MoneyNormalizer;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Admin page for the daily reseller settlement run.
 *
 * POST calls ResellerSettlementDailyBatchProcessor, the same service used by
 * settlement:process-daily-reseller-batches. It does not calculate earnings,
 * lock batches, record payments, or call supplier or introducer bonus generation.
 */
class AdminResellerDailySettlementGenerationService
{
    public const COMMAND = 'settlement:process-daily-reseller-batches';

    public const LOCK_SECONDS = 10800;

    public function __construct(
        private readonly ResellerSettlementDailyBatchProcessor $processor,
        private readonly AdminResellerSettlementManualGenerationService $previews,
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
                    AdminResellerSettlementManualGenerationService::BATCH_TYPE_DAILY,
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
            'generation_type' => 'Reseller daily settlement',
            'invocation' => self::COMMAND,
            'schedule' => sprintf(
                'Daily at %s (%s) when the server runs schedule:run.',
                (string) config('feeder.settlement.schedule_time', '23:30'),
                (string) config('feeder.settlement.schedule_timezone', 'Asia/Colombo'),
            ),
            'warning' => 'Generate Now uses each market business date at the moment you submit. It runs the daily reseller processor only. It does not lock batches, record payments, or run supplier or introducer bonus generation.',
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

                return $this->failed($exception->getMessage());
            }

            $result = $this->present(is_array($summary) ? $summary : []);

            Log::info('reseller_settlement.admin_daily_generation.completed', [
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
     * Manual batches-page generation for one report type. Uses the daily
     * processor so the result matches the scheduled command. Attribution is
     * MANUAL. The other report type is not generated.
     *
     * @return array<string, mixed>
     */
    public function generateReport(User $actor, string $reportType): array
    {
        return $this->gate->attempt($this->lockName(), self::LOCK_SECONDS, function () use ($actor, $reportType): array {
            try {
                $summary = $this->processor->process(
                    $actor,
                    null,
                    null,
                    ResellerSettlementBatch::GENERATION_SOURCE_MANUAL,
                    $reportType,
                );
            } catch (Throwable $exception) {
                report($exception);

                return $this->failedReport($exception->getMessage());
            }

            $result = $this->presentReport(is_array($summary) ? $summary : [], $reportType);

            Log::info('reseller_settlement.admin_report_generation.completed', [
                'actor_user_id' => $actor->id,
                'report_type' => $reportType,
                'outcome' => $result['outcome'],
                'batches_generated' => $result['batches_generated'],
                'records_created' => $result['records_created'],
            ]);

            return $result;
        });
    }

    public function lockName(): string
    {
        foreach (app(Schedule::class)->events() as $event) {
            if (str_contains((string) ($event->command ?? ''), self::COMMAND)) {
                return $event->mutexName();
            }
        }

        return 'feeder:settlement:daily-reseller-generation';
    }

    /**
     * @param  array<string, mixed>  $preview
     */
    private function summarizePreview(array $preview): string
    {
        return sprintf(
            '%d payable earnings, %d review items, %d resellers, %d already allocated, %d currency mismatches, gross %s',
            (int) ($preview['eligible_earning_count'] ?? 0),
            (int) ($preview['review_item_count'] ?? 0),
            (int) ($preview['reseller_count'] ?? 0),
            (int) ($preview['skipped_already_allocated_count'] ?? 0),
            (int) ($preview['skipped_currency_mismatch_count'] ?? 0),
            $this->formatTotals($preview['gross_totals_by_currency'] ?? []),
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
                'exceptions' => [],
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
            '%s batch %s, invoices %d, earning lines %d, deductions %d, review %d, net %s, skipped allocated %d',
            (string) ($market['report_type'] ?? ResellerSettlementBatch::REPORT_TYPE_COMBINED),
            (string) ($market['batch_number'] ?? $market['batch_id'] ?? 'n/a'),
            (int) ($market['invoice_count'] ?? 0),
            (int) ($market['earning_line_count'] ?? 0),
            (int) ($market['deduction_line_count'] ?? 0),
            (int) ($market['review_item_count'] ?? 0),
            $this->formatTotals($market['payable_totals_by_currency'] ?? []),
            (int) ($market['skipped_already_allocated_count'] ?? 0),
        );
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
     * @return array<string, mixed>
     */
    /**
     * @param  array<string, mixed>  $summary
     * @return array<string, mixed>
     */
    private function presentReport(array $summary, string $reportType): array
    {
        $failed = (int) ($summary['failed_market_count'] ?? 0);
        $batches = 0;
        $records = 0;
        $totals = [];
        $failures = [];
        $label = $reportType === ResellerSettlementBatch::REPORT_TYPE_MINUS ? 'Minus Report' : 'Plus Report';

        foreach ($summary['markets'] ?? [] as $market) {
            if (! is_array($market) || ($market['report_type'] ?? $reportType) !== $reportType) {
                continue;
            }

            if (($market['status'] ?? '') === 'success') {
                $recordCount = $reportType === ResellerSettlementBatch::REPORT_TYPE_MINUS
                    ? (int) ($market['deduction_line_count'] ?? 0)
                    : (int) ($market['earning_line_count'] ?? 0) + (int) ($market['review_item_count'] ?? 0);

                $records += $recordCount;
                if ($recordCount > 0) {
                    $batches++;
                }

                foreach ($market['payable_totals_by_currency'] ?? [] as $currency => $amount) {
                    if (is_array($amount)) {
                        $code = strtoupper((string) ($amount['currency'] ?? ''));
                        $value = (string) ($amount['amount'] ?? '0.00');
                    } else {
                        $code = strtoupper((string) $currency);
                        $value = (string) $amount;
                    }

                    if ($code === '') {
                        continue;
                    }

                    $totals[$code] = $this->money->add($totals[$code] ?? '0.00', $value);
                }

                continue;
            }

            if (($market['status'] ?? '') === 'failed') {
                $failures[] = trim(strtoupper((string) ($market['market_code'] ?? '?')).' '
                    .(string) ($market['error_code'] ?? '').' '
                    .(string) ($market['error_message'] ?? ''));
            }
        }

        $totalsText = $this->formatTotals($totals);

        if ($records === 0 && $failed === 0) {
            return [
                'outcome' => 'empty',
                'message' => 'No eligible '.$label.' records were found. No '.$label.' batch was generated.',
                'batches_generated' => 0,
                'records_created' => 0,
                'payable_totals_by_currency' => $this->totalsList($totals),
                'success_market_count' => (int) ($summary['success_market_count'] ?? 0),
                'failed_market_count' => 0,
                'skipped_market_count' => (int) ($summary['skipped_market_count'] ?? 0),
                'markets' => [],
            ];
        }

        if ($records === 0 && $failed > 0) {
            return [
                'outcome' => 'failed',
                'message' => $label.' generation failed. '.implode(' ', $failures),
                'batches_generated' => 0,
                'records_created' => 0,
                'payable_totals_by_currency' => [],
                'success_market_count' => (int) ($summary['success_market_count'] ?? 0),
                'failed_market_count' => $failed,
                'skipped_market_count' => (int) ($summary['skipped_market_count'] ?? 0),
                'markets' => [],
            ];
        }

        $message = sprintf(
            'Generated %d %s %s and %d eligible %s. Totals: %s. This does not mark resellers as paid.',
            $batches,
            $label,
            $batches === 1 ? 'batch' : 'batches',
            $records,
            $records === 1 ? 'record' : 'records',
            $totalsText,
        );

        if ($failed > 0) {
            $message .= ' '.$failed.' run'.($failed === 1 ? '' : 's').' failed: '.implode(' ', $failures);
        }

        return [
            'outcome' => $failed > 0 ? 'partial' : 'success',
            'message' => $message,
            'batches_generated' => $batches,
            'records_created' => $records,
            'payable_totals_by_currency' => $this->totalsList($totals),
            'success_market_count' => (int) ($summary['success_market_count'] ?? 0),
            'failed_market_count' => $failed,
            'skipped_market_count' => (int) ($summary['skipped_market_count'] ?? 0),
            'markets' => [],
        ];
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
    private function failedReport(string $message): array
    {
        return [
            'outcome' => 'failed',
            'message' => $message,
            'batches_generated' => 0,
            'records_created' => 0,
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

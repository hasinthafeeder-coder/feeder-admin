<?php

namespace App\Services\Dashboard;

use Carbon\CarbonImmutable;
use Closure;
use Feeder\Core\Enums\CourierReceiptImportStatus;
use Feeder\Core\Enums\OrderStatus;
use Feeder\Core\Models\Market;
use Feeder\Core\Models\ResellerPayment;
use Feeder\Core\Models\ResellerSettlementInvoice;
use Feeder\Core\Services\Finance\FinancialOverviewIncomeAmount;
use Feeder\Core\Services\IntroducerBonus\IntroducerBonusMonthlySettlementService;
use Feeder\Core\Services\Order\SupplierReturnScanService;
use Feeder\Core\Support\DecimalAmount;
use Feeder\Core\Support\MarketBusinessDateResolver;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Daily figures of the Admin dashboard Orders Overview and Today Total Sale cards.
 *
 * Only Sri Lanka market orders are read, by orders.market_id. An order belongs to one
 * market and its products must match it, so no order amount needs splitting.
 *
 * Days are Sri Lanka calendar days, the same basis as the stored business dates.
 * "Yesterday" is the previous calendar day, not the last 24 hours.
 *
 * A figure that cannot be calculated has a null value and a note. It is never shown
 * as zero. Amounts in different currencies are never added together.
 */
class AdminDashboardDailyMetricsService
{
    public const MARKET_CODE = 'lk';

    public const PAID_ORDERS_VALUE = 'paid_orders_value';

    public const PAID_ORDERS_COUNT = 'paid_orders_count';

    public const MONEY_RECEIVED_ORDERS = 'money_received_orders';

    public const RETURN_ORDERS = 'return_orders';

    public const COMPANY_BONUS = 'company_bonus';

    public const COLLECTED_SERVICE_CHARGE = 'collected_service_charge';

    public const TODAY_SALES = 'today_sales';

    public const TODAY_ORDERS = 'today_orders';

    private const UNAVAILABLE_NOTE = 'This figure could not be loaded.';

    public function __construct(
        private readonly MarketBusinessDateResolver $businessDates,
        private readonly IntroducerBonusMonthlySettlementService $introducerBonus,
    ) {}

    /**
     * @return array<string, array{value: string|null, note: string|null}>
     */
    public function metrics(): array
    {
        $market = Market::query()->with('currency')->where('code', self::MARKET_CODE)->first();

        if ($market === null) {
            return array_fill_keys([
                self::PAID_ORDERS_VALUE,
                self::PAID_ORDERS_COUNT,
                self::MONEY_RECEIVED_ORDERS,
                self::RETURN_ORDERS,
                self::COMPANY_BONUS,
                self::COLLECTED_SERVICE_CHARGE,
                self::TODAY_SALES,
                self::TODAY_ORDERS,
            ], $this->metric(null, 'The Sri Lanka market is not set up.'));
        }

        $today = $this->businessDates->resolve($market);
        $yesterday = $today->subDay();

        return [
            ...$this->guard(
                [self::PAID_ORDERS_VALUE, self::PAID_ORDERS_COUNT],
                fn (): array => $this->paidOrders($market, $yesterday),
            ),
            ...$this->guard([self::MONEY_RECEIVED_ORDERS], fn (): array => [
                self::MONEY_RECEIVED_ORDERS => $this->statusEvents($market, OrderStatus::DELIVERED, $yesterday),
            ]),
            ...$this->guard([self::RETURN_ORDERS], fn (): array => [
                self::RETURN_ORDERS => $this->statusEvents(
                    $market,
                    OrderStatus::RETURNED,
                    $yesterday,
                    SupplierReturnScanService::HISTORY_REASON_COURIER_REPORT,
                ),
            ]),
            ...$this->guard([self::COMPANY_BONUS], fn (): array => [
                self::COMPANY_BONUS => $this->companyBonus($market, $today),
            ]),
            ...$this->guard([self::COLLECTED_SERVICE_CHARGE], fn (): array => [
                self::COLLECTED_SERVICE_CHARGE => $this->collectedServiceCharge($market, $today),
            ]),
            ...$this->guard(
                [self::TODAY_SALES, self::TODAY_ORDERS],
                fn (): array => $this->todaySales($market, $today),
            ),
        ];
    }

    /**
     * Orders settled by the courier on the day. Each order has at most one remittance,
     * worth either its single approved bank transfer or its COD gross, never both.
     *
     * @return array<string, array{value: string|null, note: string|null}>
     */
    private function paidOrders(Market $market, CarbonImmutable $day): array
    {
        $amount = FinancialOverviewIncomeAmount::sqlExpression();
        $currency = "UPPER(TRIM(COALESCE(NULLIF(TRIM(src.currency_code), ''), orders.currency_code_snapshot)))";

        $query = DB::table('courier_remittance_applications as src')
            ->join('orders', 'orders.id', '=', 'src.order_id')
            ->where('orders.market_id', $market->id)
            ->where('orders.status', OrderStatus::DELIVERED->value)
            ->where(function (Builder $dates) use ($day): void {
                // Older remittances have no business date and belong to the day they were applied.
                $dates->where('src.business_date', $day->toDateString())
                    ->orWhere(function (Builder $undated) use ($day): void {
                        $undated->whereNull('src.business_date');
                        $this->withinDay($undated, 'src.applied_at', $day);
                    });
            })
            ->selectRaw($currency.' as currency')
            ->selectRaw('CAST(SUM('.$amount.') AS CHAR) as total')
            ->selectRaw('COUNT(CASE WHEN '.$amount.' > 0 THEN 1 END) as paid_count')
            ->selectRaw('COUNT(*) - COUNT('.$amount.') as missing_count')
            // Grouped by alias: MariaDB does not match the repeated expression under ONLY_FULL_GROUP_BY.
            ->groupBy('currency');
        FinancialOverviewIncomeAmount::applySingleApprovedBankTransferJoin($query);

        $rows = $query->get();
        $missing = (int) $rows->sum('missing_count');
        $note = $missing > 0
            ? number_format($missing).' settled '.($missing === 1 ? 'order has' : 'orders have').' no recorded amount and '
                .($missing === 1 ? 'is' : 'are').' not included.'
            : null;

        return [
            self::PAID_ORDERS_VALUE => $this->metric($this->money($rows, $market), $note),
            self::PAID_ORDERS_COUNT => $this->metric(number_format((int) $rows->sum('paid_count')), $note),
        ];
    }

    /**
     * Orders moved to the status on the day, by the time the change was recorded. A
     * reason limits the count to one origin, such as courier reports.
     *
     * @return array{value: string|null, note: string|null}
     */
    private function statusEvents(Market $market, OrderStatus $status, CarbonImmutable $day, ?string $reason = null): array
    {
        $query = DB::table('order_status_histories as histories')
            ->join('orders', 'orders.id', '=', 'histories.order_id')
            ->where('orders.market_id', $market->id)
            ->where('histories.to_status', $status->value);
        $this->withinDay($query, 'histories.created_at', $day);

        if ($reason !== null) {
            $query->where('histories.reason', $reason);
        }

        return $this->metric(number_format($query->distinct()->count('histories.order_id')));
    }

    /**
     * Introducer bonus earned by orders whose bonus business date is today. Eligibility,
     * rate and dates come from the monthly settlement preview, which writes nothing.
     *
     * @return array{value: string|null, note: string|null}
     */
    private function companyBonus(Market $market, CarbonImmutable $day): array
    {
        // The bonus date is the courier import confirmation date, so a day without a
        // confirmed import has no bonus and the monthly preview is not needed.
        $imports = DB::table('courier_receipt_imports')
            ->where('status', CourierReceiptImportStatus::CONFIRMED->value);
        $this->withinDay($imports, 'confirmed_at', $day);

        if (! $imports->exists()) {
            return $this->metric($this->money(new Collection, $market));
        }

        try {
            $statement = $this->introducerBonus->preview($market, $day->year, $day->month);
        } catch (ValidationException $exception) {
            return $this->metric(null, (string) collect($exception->errors())->flatten()->first());
        }

        $total = '0.00';

        foreach ($statement['lines'] as $line) {
            if ($line['business_date'] === $day->toDateString()) {
                $total = bcadd($total, (string) $line['amount'], DecimalAmount::SCALE);
            }
        }

        return $this->metric($this->money(
            new Collection([(object) ['currency' => $statement['currency_code'], 'total' => $total]]),
            $market,
        ));
    }

    /**
     * Service charge is withheld from the reseller's earnings, so it is collected when
     * the invoice carrying it is fully paid. Its date is the payment that completed the
     * invoice. Partly paid and reversed invoices are not fully paid and are left out.
     *
     * An invoice has one effective payment and an order has one invoice line, so the
     * joins cannot repeat a charge.
     *
     * @return array{value: string|null, note: string|null}
     */
    private function collectedServiceCharge(Market $market, CarbonImmutable $day): array
    {
        $query = DB::table('reseller_payments as payments')
            ->join('reseller_settlement_invoices as invoices', 'invoices.effective_payment_id', '=', 'payments.id')
            ->join('reseller_settlement_batches as batches', 'batches.id', '=', 'invoices.batch_id')
            ->join('reseller_settlement_invoice_lines as invoice_lines', 'invoice_lines.invoice_id', '=', 'invoices.id')
            ->join('orders', 'orders.id', '=', 'invoice_lines.order_id')
            ->where('orders.market_id', $market->id)
            ->where('payments.entry_type', ResellerPayment::ENTRY_TYPE_PAYMENT)
            ->whereIn('invoices.payment_status', [
                ResellerSettlementInvoice::PAYMENT_STATUS_PAID,
                ResellerSettlementInvoice::PAYMENT_STATUS_OFFSET_AND_PAID,
            ])
            ->where('invoices.instruction_status', ResellerSettlementInvoice::INSTRUCTION_STATUS_ACTIVE)
            ->whereNull('batches.voided_at')
            ->selectRaw('UPPER(TRIM(invoice_lines.currency_code_snapshot)) as currency')
            ->selectRaw('CAST(SUM(invoice_lines.service_charge_snapshot) AS CHAR) as total')
            ->groupByRaw('UPPER(TRIM(invoice_lines.currency_code_snapshot))');
        $this->withinDay($query, 'payments.confirmed_at', $day);

        return $this->metric($this->money($query->get(), $market));
    }

    /**
     * Every order created on the day, whatever its status. Read from orders alone.
     *
     * @return array<string, array{value: string|null, note: string|null}>
     */
    private function todaySales(Market $market, CarbonImmutable $day): array
    {
        $query = DB::table('orders')
            ->where('market_id', $market->id)
            ->selectRaw('UPPER(TRIM(currency_code_snapshot)) as currency')
            ->selectRaw('CAST(SUM(customer_payable_amount) AS CHAR) as total')
            ->selectRaw('COUNT(*) as order_count')
            ->groupByRaw('UPPER(TRIM(currency_code_snapshot))');
        $this->withinDay($query, 'created_at', $day);

        $rows = $query->get();

        return [
            self::TODAY_SALES => $this->metric($this->money($rows, $market)),
            self::TODAY_ORDERS => $this->metric(number_format((int) $rows->sum('order_count'))),
        ];
    }

    /**
     * Limits a stored timestamp to one market-local calendar day, end exclusive.
     */
    private function withinDay(Builder $query, string $column, CarbonImmutable $day): void
    {
        $storageTimezone = (string) config('app.timezone', 'UTC');

        $query->where($column, '>=', $day->setTimezone($storageTimezone)->toDateTimeString())
            ->where($column, '<', $day->addDay()->setTimezone($storageTimezone)->toDateTimeString());
    }

    /**
     * @param  Collection<int, object>  $rows  currency and total per row; a null total has no recorded amount
     */
    private function money(Collection $rows, Market $market): ?string
    {
        if ($rows->isEmpty()) {
            return trim(strtoupper((string) $market->currency?->iso_code).' '.DecimalAmount::format('0'));
        }

        $amounts = $rows
            ->filter(static fn (object $row): bool => $row->total !== null)
            ->sortBy('currency')
            ->map(static fn (object $row): string => trim($row->currency.' '.DecimalAmount::format((string) $row->total)));

        return $amounts->isEmpty() ? null : $amounts->implode(' + ');
    }

    /**
     * Keeps a failing source from hiding the other figures.
     *
     * @param  list<string>  $keys
     * @param  Closure(): array<string, array{value: string|null, note: string|null}>  $load
     * @return array<string, array{value: string|null, note: string|null}>
     */
    private function guard(array $keys, Closure $load): array
    {
        try {
            return $load();
        } catch (QueryException|RuntimeException $exception) {
            report($exception);

            return array_fill_keys($keys, $this->metric(null, self::UNAVAILABLE_NOTE));
        }
    }

    /**
     * @return array{value: string|null, note: string|null}
     */
    private function metric(?string $value, ?string $note = null): array
    {
        return ['value' => $value, 'note' => $note];
    }
}

<?php

namespace App\Services\Order;

use Feeder\Core\Enums\OrderStatus;
use Feeder\Core\Models\Order;
use Feeder\Core\Models\User;
use Feeder\Core\Support\CurrencyDisplay;

/**
 * Display values for the Admin All Orders table.
 *
 * Reads only relations that are already loaded. Missing shipments, couriers,
 * suppliers, markets, and currencies stay empty instead of querying.
 */
class AdminOrderListFormatter
{
    public function orderNumber(Order $order): string
    {
        return filled($order->order_number) ? (string) $order->order_number : '—';
    }

    public function legacyOrderNumber(Order $order): ?string
    {
        return filled($order->legacy_order_number) ? (string) $order->legacy_order_number : null;
    }

    public function orderDate(Order $order): ?string
    {
        return $order->created_at?->timezone(config('app.timezone'))->format('M j, Y · g:i A');
    }

    public function customerName(Order $order): ?string
    {
        return filled($order->customer_name_snapshot) ? (string) $order->customer_name_snapshot : null;
    }

    public function resellerName(Order $order): ?string
    {
        $company = $this->loaded($order, 'resellerCompany');
        if ($company !== null && filled($company->name)) {
            return (string) $company->name;
        }

        return $this->partyName($this->loaded($order, 'reseller'));
    }

    public function supplierName(Order $order): ?string
    {
        $supplier = $this->loaded($order, 'supplier');
        if (! $supplier instanceof User) {
            return null;
        }

        $company = $this->loaded($supplier, 'company');
        if ($company !== null && filled($company->name)) {
            return (string) $company->name;
        }

        return $this->partyName($supplier);
    }

    public function partyName(?User $user): ?string
    {
        if ($user === null) {
            return null;
        }

        $profile = $this->loaded($user, 'profile');
        $name = trim((string) (($profile?->first_name ?? '').' '.($profile?->last_name ?? '')));

        return $name !== '' ? $name : null;
    }

    public function marketLabel(Order $order): ?string
    {
        $market = $this->loaded($order, 'market');
        $marketName = $market !== null && filled($market->name) ? (string) $market->name : null;
        $marketCode = filled($order->market_code_snapshot)
            ? strtoupper((string) $order->market_code_snapshot)
            : null;
        $currency = $this->loaded($order, 'currency');
        $currencyCode = $currency !== null && filled($currency->iso_code)
            ? (string) $currency->iso_code
            : (filled($order->currency_code_snapshot) ? strtoupper((string) $order->currency_code_snapshot) : null);

        $marketText = $marketName ?? $marketCode;

        if ($marketText !== null && $currencyCode !== null) {
            return $marketText.' · '.$currencyCode;
        }

        return $marketText ?? $currencyCode;
    }

    public function amountLabel(Order $order): ?string
    {
        if ($order->customer_payable_amount === null) {
            return null;
        }

        $currency = $this->loaded($order, 'currency');
        if ($currency !== null && filled($currency->iso_code)) {
            return CurrencyDisplay::formatAmount($currency, $order->customer_payable_amount);
        }

        $formatted = number_format((float) $order->customer_payable_amount, 2, '.', ',');
        $code = filled($order->currency_code_snapshot)
            ? strtoupper((string) $order->currency_code_snapshot)
            : null;

        return $code !== null ? $code.' '.$formatted : $formatted;
    }

    public function statusLabel(Order $order): string
    {
        $status = $order->status instanceof OrderStatus
            ? $order->status
            : OrderStatus::tryFrom((string) $order->status);

        return $status?->label() ?? (filled($order->status) ? (string) $order->status : '—');
    }

    public function statusValue(Order $order): string
    {
        $status = $order->status instanceof OrderStatus
            ? $order->status
            : OrderStatus::tryFrom((string) $order->status);

        return $status?->value ?? (string) $order->status;
    }

    public function courierName(Order $order): ?string
    {
        $shipment = $this->loaded($order, 'shipment');
        if ($shipment !== null) {
            $courier = $this->loaded($shipment, 'courier');
            if ($courier !== null && filled($courier->name)) {
                return (string) $courier->name;
            }
        }

        $draft = $this->loaded($order, 'draftCourier');
        if ($draft !== null && filled($draft->name)) {
            return (string) $draft->name;
        }

        return null;
    }

    public function waybill(Order $order): ?string
    {
        $shipment = $this->loaded($order, 'shipment');
        if ($shipment === null || ! filled($shipment->tracking_number)) {
            return null;
        }

        return (string) $shipment->tracking_number;
    }

    /**
     * @param  array{
     *     search: string,
     *     status: string,
     *     market_id: string,
     *     reseller_id: string,
     *     supplier_id: string
     * }  $filters
     * @return array<string, string>
     */
    public function preservedQuery(array $filters, ?string $status = null): array
    {
        return array_filter([
            'search' => $filters['search'],
            'market_id' => $filters['market_id'],
            'reseller_id' => $filters['reseller_id'],
            'supplier_id' => $filters['supplier_id'],
            'status' => $status ?? '',
        ], static fn (string $value): bool => $value !== '');
    }

    private function loaded(object $model, string $relation): mixed
    {
        if (! method_exists($model, 'relationLoaded') || ! $model->relationLoaded($relation)) {
            return null;
        }

        return $model->getRelation($relation);
    }
}

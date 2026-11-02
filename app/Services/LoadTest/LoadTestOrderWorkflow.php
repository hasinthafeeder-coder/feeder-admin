<?php

namespace App\Services\LoadTest;

use Feeder\Core\Enums\OrderSource;
use Feeder\Core\Enums\OrderStatus;
use Feeder\Core\Models\Courier;
use Feeder\Core\Models\CourierCity;
use Feeder\Core\Models\CourierService;
use Feeder\Core\Models\Market;
use Feeder\Core\Models\Order;
use Feeder\Core\Models\ProductVariant;
use Feeder\Core\Models\User;
use Feeder\Core\Services\Courier\CourierBookingAdapterResolver;
use Feeder\Core\Services\Courier\Testing\LocalTestCourierBookingAdapter;
use Feeder\Core\Services\Order\DraftOrderCourierBookingService;
use Feeder\Core\Services\Order\OrderPaymentReviewService;
use Feeder\Core\Services\Order\OrderService;
use Feeder\Core\Services\Order\OrderStatusService;
use Feeder\Core\Services\Order\SupplierFulfillmentService;
use Feeder\Core\Services\Order\SupplierReturnScanService;
use Feeder\Core\Support\MarketBusinessDateResolver;
use Illuminate\Http\UploadedFile;
use RuntimeException;

/**
 * Advances one planned order through the existing order and fulfillment services.
 *
 * A rerun continues an order that already carries this run's marker when its
 * current status is still on the planned path. It does not rewrite a finished order.
 */
final class LoadTestOrderWorkflow
{
    public function __construct(
        private readonly LoadTestOrderPlan $plan,
        private readonly LoadTestClock $clock,
        private readonly OrderService $orders,
        private readonly OrderStatusService $statuses,
        private readonly DraftOrderCourierBookingService $booking,
        private readonly OrderPaymentReviewService $payments,
        private readonly SupplierFulfillmentService $fulfillment,
        private readonly SupplierReturnScanService $returns,
        private readonly CourierBookingAdapterResolver $adapters,
        private readonly MarketBusinessDateResolver $businessDates,
        private readonly LoadTestActiveAccountGuard $accounts,
    ) {}

    /**
     * @param  array<string, mixed>  $spec
     * @param  array<string, User>  $resellers
     * @param  array<string, array{courier: Courier, service: CourierService, city: CourierCity}>  $couriers
     */
    public function advance(array $spec, array $resellers, array $couriers, Market $market, User $admin, string $runId): Order
    {
        $reseller = $resellers[(string) $spec['reseller_key']] ?? null;
        if (! $reseller instanceof User) {
            throw new RuntimeException('Load-test reseller '.$spec['reseller_key'].' was not provisioned.');
        }

        $existing = Order::query()->where('legacy_order_number', $spec['marker'])->first();
        if ($existing instanceof Order && $this->reached($existing, $spec)) {
            return $existing;
        }

        $supplier = User::query()->find((int) $spec['supplier_id']);
        if (! $supplier instanceof User) {
            throw new RuntimeException('Supplier '.$spec['supplier_id'].' no longer exists.');
        }

        if (! $existing instanceof Order) {
            $this->accounts->assertEligibleForNewOrder($spec, $reseller, $supplier, $market);
        }

        $timezone = $this->businessDates->timezoneFor($market);
        $date = (string) $spec['business_date'];
        $order = $existing instanceof Order
            ? $existing
            : $this->clock->at($timezone, $date, '09:00:00', fn (): Order => $this->create($spec, $reseller, $supplier, $market, $couriers));

        foreach ($this->plan->stepsFor($spec) as $step) {
            $order = $order->fresh(['items', 'shipment', 'paymentSubmissions']);
            if ($this->stepDone($order, $step, $spec)) {
                continue;
            }

            $time = $this->stepTime($step);
            $order = $this->clock->at($timezone, $date, $time, function () use ($step, $order, $spec, $reseller, $supplier, $couriers, $admin, $runId): Order {
                return $this->runStep($step, $order, $spec, $reseller, $supplier, $couriers, $admin, $runId);
            });
        }

        $order = $order->fresh();
        $actual = $order->status instanceof OrderStatus ? $order->status->value : (string) $order->status;
        $expected = $spec['status'] === 'DELIVERED' ? OrderStatus::DISPATCHED->value : (string) $spec['status'];
        if ($actual !== $expected && $actual !== (string) $spec['status']) {
            throw new RuntimeException('Order '.$order->order_number.' is '.$actual.' after the planned steps for '.$spec['marker'].'.');
        }

        return $order;
    }

    /**
     * @param  array<string, mixed>  $spec
     * @param  array<string, array{courier: Courier, service: CourierService, city: CourierCity}>  $couriers
     */
    private function create(array $spec, User $reseller, User $supplier, Market $market, array $couriers): Order
    {
        $variants = ProductVariant::query()->whereIn('id', $spec['variant_ids'])->get()->keyBy('id');
        $items = [];
        foreach ($spec['variant_ids'] as $variantId) {
            $variant = $variants->get($variantId);
            if (! $variant instanceof ProductVariant) {
                throw new RuntimeException('Variant '.$variantId.' no longer exists.');
            }
            $items[] = [
                'product_variant_id' => (int) $variant->id,
                'quantity' => (int) $spec['quantity'],
                'unit_selling_price' => $spec['selling_price'] !== null
                    ? (float) $spec['selling_price']
                    : (float) $variant->selling_price,
            ];
        }

        $courier = is_string($spec['courier']) ? ($couriers[$spec['courier']] ?? null) : null;
        $sequence = (int) $spec['sequence'];
        $name = $spec['marker'].' customer';
        $payload = [
            'source' => OrderSource::MANUAL,
            'market_id' => (int) $market->id,
            'reseller_id' => (int) $reseller->id,
            'reseller_company_id' => (int) $reseller->company_id,
            'supplier_id' => (int) $supplier->id,
            'created_by' => (int) $reseller->id,
            'duplicate_warning_shown' => true,
            'duplicate_warning_overridden' => true,
            'after_hours_warning_shown' => true,
            'discount_amount' => 0,
            'courier_fee_amount' => 0,
            'customer' => [
                'display_name' => $name,
                'primary_country_id' => (int) $market->country_id,
                'primary_phone' => $this->plan->customerPhone((string) $spec['market'], $sequence),
                'primary_phone_country_id' => (int) $market->country_id,
            ],
            'address' => [
                'recipient_name' => $name,
                'line1' => 'No. '.$sequence.', Load Test Lane',
                'city_name' => (string) ($courier['city']->city_name ?? 'Colombo'),
                'district_name' => (string) ($courier['city']->district_name ?? 'Colombo'),
                'postal_code' => '00100',
                'country_id' => (int) $market->country_id,
                'full_address_text' => 'No. '.$sequence.', Load Test Lane',
            ],
            'items' => $items,
        ];

        if ($courier !== null) {
            $payload['draft_courier_id'] = (int) $courier['service']->courier_id;
            $payload['draft_courier_service_id'] = (int) $courier['service']->id;
            $payload['draft_courier_city_id'] = (int) $courier['city']->id;
        }

        $order = $this->orders->create($payload);
        $order->update(['legacy_order_number' => $spec['marker']]);

        return $order->fresh();
    }

    /**
     * @param  array<string, mixed>  $spec
     * @param  array<string, array{courier: Courier, service: CourierService, city: CourierCity}>  $couriers
     */
    private function runStep(
        string $step,
        Order $order,
        array $spec,
        User $reseller,
        User $supplier,
        array $couriers,
        User $admin,
        string $runId,
    ): Order {
        $courier = is_string($spec['courier']) ? $couriers[$spec['courier']] : null;

        if ($step === 'status:1ST_ATTEMPT' || $step === 'status:2ND_ATTEMPT' || $step === 'status:3RD_ATTEMPT' || $step === 'status:HOLD') {
            return $this->statuses->transition(
                $order,
                OrderStatus::from(substr($step, 7)),
                (int) $reseller->id,
                (int) $reseller->company_id,
                $spec['marker'].' call center',
                (int) $reseller->company_id,
            );
        }

        if ($step === 'cancel') {
            return $this->statuses->transition(
                $order,
                OrderStatus::CANCELLED,
                (int) $reseller->id,
                (int) $reseller->company_id,
                $spec['marker'].' cancelled before dispatch',
                (int) $reseller->company_id,
            );
        }

        if ($step === 'bank_submit') {
            $this->registerAdapter($spec, $runId);
            $slip = UploadedFile::fake()->create('loadtest-'.$spec['sequence'].'.pdf', 20, 'application/pdf');
            $this->payments->submitBankTransfer(
                $order,
                $reseller,
                $slip,
                'LT-'.$runId.'-'.$spec['sequence'],
                $spec['payment'] === 'bank_approved' ? '100000.00' : '1500.00',
                $spec['marker'].' bank transfer',
                (int) $reseller->company_id,
            );

            return $order->fresh();
        }

        if ($step === 'bank_approve') {
            $this->registerAdapter($spec, $runId);
            $submission = $order->paymentSubmissions()->latest('id')->first();
            if ($submission === null) {
                throw new RuntimeException('Order '.$spec['marker'].' has no bank-transfer submission to approve.');
            }
            $this->payments->approve($submission, $admin);

            return $order->fresh();
        }

        if ($step === 'book_confirm') {
            if ($courier === null) {
                throw new RuntimeException('Order '.$spec['marker'].' has no courier for booking.');
            }
            $this->registerAdapter($spec, $runId);
            $this->booking->book(
                $order,
                (int) $courier['service']->courier_id,
                (int) $courier['service']->id,
                (int) $courier['city']->id,
                (int) $reseller->id,
                (int) $reseller->company_id,
            );

            return $this->statuses->transition(
                $order->fresh(),
                OrderStatus::CONFIRMED,
                (int) $reseller->id,
                (int) $reseller->company_id,
                $spec['marker'].' confirmed after synthetic booking',
                (int) $reseller->company_id,
            );
        }

        $supplierId = (int) $supplier->id;
        if ($step === 'print') {
            $this->fulfillment->sendToPrint($order, $supplierId, $supplierId);

            return $order->fresh();
        }
        if ($step === 'printed') {
            $this->fulfillment->markPrinted($order, $supplierId, $supplierId);

            return $order->fresh();
        }
        if ($step === 'packing') {
            $this->fulfillment->sendToPackaging($order, $supplierId, $supplierId);

            return $order->fresh();
        }
        if ($step === 'dispatch') {
            $order->load(['items.variant', 'fulfillment.items']);
            foreach ($order->items as $item) {
                $packed = (int) ($order->fulfillment?->items->firstWhere('order_item_id', $item->id)?->packed_quantity ?? 0);
                $barcode = trim((string) ($item->variant?->barcode ?? $item->barcode_snapshot ?? ''));
                for ($scan = $packed; $scan < (int) $item->quantity; $scan++) {
                    $this->fulfillment->incrementPackedByBarcode($order->fresh(), $barcode, $supplierId, $supplierId);
                }
            }
            $this->fulfillment->completePackaging($order->fresh(), $supplierId, $supplierId);

            return $order->fresh();
        }
        if ($step === 'return') {
            $tracking = trim((string) ($order->shipment?->tracking_number ?? ''));
            $this->returns->markReturnedByTrackingNumber(
                $supplierId,
                $tracking,
                $supplierId,
                false,
            );

            return $order->fresh();
        }

        throw new RuntimeException('Unknown load-test step '.$step.'.');
    }

    /**
     * @param  array<string, mixed>  $spec
     */
    private function registerAdapter(array $spec, string $runId): void
    {
        $courier = (string) $spec['courier'];
        $tracking = $spec['tracking_number'] ?? null;
        $adapter = new LocalTestCourierBookingAdapter(
            $runId,
            is_string($tracking) && $tracking !== '' ? $tracking : null,
        );
        $this->adapters->register($courier, $adapter);
        $resolved = $this->adapters->resolve(new Courier(['code' => $courier]));
        if (! $resolved instanceof LocalTestCourierBookingAdapter) {
            throw new RuntimeException('Refusing to book '.$courier.' because the local test adapter is not registered.');
        }
    }

    /**
     * @param  array<string, mixed>  $spec
     */
    private function reached(Order $order, array $spec): bool
    {
        $actual = $order->status instanceof OrderStatus ? $order->status->value : (string) $order->status;
        if ($spec['status'] === 'DELIVERED') {
            return in_array($actual, [OrderStatus::DISPATCHED->value, OrderStatus::DELIVERED->value], true);
        }

        return $actual === (string) $spec['status'];
    }

    private function stepDone(Order $order, string $step, array $spec): bool
    {
        $actual = $order->status instanceof OrderStatus ? $order->status->value : (string) $order->status;

        if ($step === 'bank_submit') {
            return $order->paymentSubmissions()->exists();
        }
        if ($step === 'bank_approve' || $step === 'book_confirm') {
            return in_array($actual, [
                OrderStatus::CONFIRMED->value,
                OrderStatus::PRINT->value,
                OrderStatus::PRINTED->value,
                OrderStatus::PACKING->value,
                OrderStatus::DISPATCHED->value,
                OrderStatus::DELIVERED->value,
                OrderStatus::RETURNED->value,
                OrderStatus::CANCELLED->value,
            ], true);
        }
        if (str_starts_with($step, 'status:')) {
            return $actual === substr($step, 7) || $actual === OrderStatus::CANCELLED->value;
        }

        return match ($step) {
            'print' => in_array($actual, [OrderStatus::PRINT->value, OrderStatus::PRINTED->value, OrderStatus::PACKING->value, OrderStatus::DISPATCHED->value, OrderStatus::RETURNED->value, OrderStatus::CANCELLED->value], true),
            'printed' => in_array($actual, [OrderStatus::PRINTED->value, OrderStatus::PACKING->value, OrderStatus::DISPATCHED->value, OrderStatus::RETURNED->value, OrderStatus::CANCELLED->value], true),
            'packing' => in_array($actual, [OrderStatus::PACKING->value, OrderStatus::DISPATCHED->value, OrderStatus::RETURNED->value, OrderStatus::CANCELLED->value], true),
            'dispatch' => in_array($actual, [OrderStatus::DISPATCHED->value, OrderStatus::DELIVERED->value, OrderStatus::RETURNED->value], true),
            'return' => $actual === OrderStatus::RETURNED->value,
            'cancel' => $actual === OrderStatus::CANCELLED->value,
            default => false,
        };
    }

    private function stepTime(string $step): string
    {
        return match ($step) {
            'bank_submit' => '09:20:00',
            'bank_approve', 'book_confirm' => '10:00:00',
            'print' => '11:00:00',
            'printed' => '12:00:00',
            'packing' => '13:00:00',
            'dispatch' => '14:00:00',
            'return', 'cancel' => '15:00:00',
            default => '09:40:00',
        };
    }
}

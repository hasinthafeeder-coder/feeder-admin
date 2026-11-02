<?php

namespace App\Services\Settlement\ManualSettlement;

use Carbon\CarbonImmutable;
use Feeder\Core\Enums\OrderSource;
use Feeder\Core\Enums\OrderStatus;
use Feeder\Core\Models\Courier;
use Feeder\Core\Models\Market;
use Feeder\Core\Models\Order;
use Feeder\Core\Models\OrderPaymentSubmission;
use Feeder\Core\Models\ProductVariant;
use Feeder\Core\Models\User;
use Feeder\Core\Services\Courier\CourierBookingAdapterResolver;
use Feeder\Core\Services\Courier\Testing\LocalTestCourierBookingAdapter;
use Feeder\Core\Services\Order\AfterHoursDeterminationService;
use Feeder\Core\Services\Order\DraftOrderCourierBookingService;
use Feeder\Core\Services\Order\OrderPaymentReviewService;
use Feeder\Core\Services\Order\OrderService;
use Feeder\Core\Services\Order\OrderStatusService;
use Feeder\Core\Services\Order\SupplierFulfillmentService;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Moves one planned order through the existing order, booking, payment, and
 * supplier fulfillment services. Delivery is never confirmed here.
 */
class ManualSettlementOrderWorkflow
{
    public function __construct(
        private readonly ManualSettlementScenarioCatalog $catalog,
        private readonly OrderService $orders,
        private readonly OrderStatusService $statuses,
        private readonly DraftOrderCourierBookingService $booking,
        private readonly OrderPaymentReviewService $payments,
        private readonly SupplierFulfillmentService $fulfillment,
        private readonly CourierBookingAdapterResolver $adapterResolver,
    ) {}

    /**
     * @param  array<string, mixed>  $spec
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function create(array $spec, array $context, string $runId): array
    {
        $reseller = $context['users'][$spec['reseller_key']];
        $supplier = $context['users'][$spec['supplier_key']];
        $market = $context['markets'][$spec['market']];
        $variant = $context['variants'][$spec['supplier_key']][(int) $spec['variant_slot']] ?? null;
        if (! $reseller instanceof User || ! $supplier instanceof User || ! $market instanceof Market || ! $variant instanceof ProductVariant) {
            throw new RuntimeException('Planned order '.$spec['key'].' is missing its reseller, supplier, market, or variant.');
        }

        $courierCode = $spec['courier'] ?? null;
        $courierContext = is_string($courierCode) && $courierCode !== ''
            ? $context['couriers'][$courierCode]
            : null;
        $tracking = $spec['tracking_number'] ?? null;
        if (is_string($tracking) && $tracking !== '' && is_string($courierCode)) {
            $this->registerLocalAdapter($courierCode, $runId, $tracking);
        }

        $order = $this->orders->create($this->payload($spec, $runId, $reseller, $supplier, $market, $variant, $courierContext));
        $order->update([
            'legacy_order_number' => $this->catalog->marker($runId),
        ]);

        $limitation = null;
        $outcome = (string) $spec['outcome'];

        try {
            if ($outcome === 'cancel') {
                $order = $this->statuses->transition(
                    $order->fresh(),
                    OrderStatus::CANCELLED,
                    (int) $reseller->id,
                    (int) $reseller->company_id,
                    $this->catalog->marker($runId).' cancelled before dispatch',
                    (int) $reseller->company_id,
                );
            } elseif ($outcome === 'bank_pending') {
                $this->submitBankTransfer($order, $reseller, (string) $spec['pending_amount'], $runId);
                $order = $order->fresh();
            } elseif ($outcome === 'deliver' && ($spec['payment'] ?? '') === 'bank_approved') {
                $submission = $this->submitBankTransfer($order, $reseller, (string) $spec['approved_amount'], $runId);
                $this->payments->approve($submission, $context['admin']);
                $order = $this->dispatchBookedOrder($order->fresh(), $supplier, $variant);
            } elseif ($this->catalog->requiresShipment($outcome)) {
                $this->book($order, $reseller, $courierContext);
                $order = $this->statuses->transition(
                    $order->fresh(),
                    OrderStatus::CONFIRMED,
                    (int) $reseller->id,
                    (int) $reseller->company_id,
                    $this->catalog->marker($runId).' confirmed after synthetic booking',
                    (int) $reseller->company_id,
                );
                $order = $this->dispatchBookedOrder($order, $supplier, $variant);
            }
        } catch (ValidationException $exception) {
            $limitation = $this->validationMessage($exception);
            if ($outcome !== 'bank_pending' && ! $order->fresh()->hasPendingPaymentApproval()) {
                $current = $order->fresh();
                $status = $current->status instanceof OrderStatus
                    ? $current->status
                    : OrderStatus::tryFrom((string) $current->status);
                if ($status !== null && $status->canCancel()) {
                    $order = $this->statuses->transition(
                        $current,
                        OrderStatus::CANCELLED,
                        (int) $reseller->id,
                        (int) $reseller->company_id,
                        $this->catalog->marker($runId).' stopped: '.$limitation,
                        (int) $reseller->company_id,
                    );
                }
            }
        }

        $order = $order->fresh(['items', 'shipment']);
        $actualStatus = $order->status instanceof OrderStatus
            ? $order->status->value
            : (string) $order->status;

        if ($limitation === null && $actualStatus !== (string) $spec['intended_status']) {
            throw new RuntimeException(
                'Order '.$order->order_number.' is '.$actualStatus.', expected '.$spec['intended_status'].'.'
            );
        }

        if ($actualStatus === OrderStatus::DELIVERED->value) {
            throw new RuntimeException('Order '.$order->order_number.' was marked DELIVERED during generation.');
        }

        $item = $order->items->first();
        $shipment = $order->shipment;

        return [
            ...$spec,
            'order_id' => (int) $order->id,
            'order_number' => (string) $order->order_number,
            'shipment_id' => $shipment?->id !== null ? (int) $shipment->id : null,
            'tracking_number' => $shipment?->tracking_number !== null ? (string) $shipment->tracking_number : ($spec['tracking_number'] ?? null),
            'intended_status' => $actualStatus,
            'creation_limitation' => $limitation,
            'snapshots' => [
                'unit_cost_snapshot' => $item?->unit_cost_snapshot,
                'unit_company_commission_snapshot' => $item?->unit_company_commission_snapshot,
                'reseller_service_charge_snapshot' => $order->reseller_service_charge_snapshot,
                'reseller_courier_charge_snapshot' => $order->reseller_courier_charge_snapshot,
                'customer_payable_amount' => $order->customer_payable_amount,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $spec
     * @param  array<string, mixed>|null  $courierContext
     * @return array<string, mixed>
     */
    private function payload(
        array $spec,
        string $runId,
        User $reseller,
        User $supplier,
        Market $market,
        ProductVariant $variant,
        ?array $courierContext,
    ): array {
        $timezone = app(AfterHoursDeterminationService::class)->resolveTimezone($market);
        $sequence = (int) $spec['sequence'];
        $phone = $this->customerPhone((string) $spec['market'], $sequence);
        $name = $this->catalog->marker($runId).' customer '.$sequence;
        $city = $courierContext['city'] ?? null;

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
            'evaluated_at' => CarbonImmutable::now($timezone)->setTime(10, 30, 0),
            'discount_amount' => 0,
            'courier_fee_amount' => 0,
            'customer' => [
                'display_name' => $name,
                'primary_country_id' => (int) $market->country_id,
                'primary_phone' => $phone,
                'primary_phone_country_id' => (int) $market->country_id,
            ],
            'address' => [
                'recipient_name' => $name,
                'line1' => 'No. '.$sequence.', Manual Settlement Lane',
                'line2' => 'Local settlement fixture',
                'city_name' => (string) ($city->city_name ?? 'Colombo'),
                'district_name' => (string) ($city->district_name ?? 'Colombo'),
                'postal_code' => '00100',
                'country_id' => (int) $market->country_id,
                'full_address_text' => 'No. '.$sequence.', Manual Settlement Lane',
            ],
            'items' => [[
                'product_variant_id' => (int) $variant->id,
                'quantity' => 1,
                'unit_selling_price' => (float) $variant->selling_price,
            ]],
        ];

        if ($courierContext !== null) {
            $payload['draft_courier_id'] = (int) $courierContext['service']->courier_id;
            $payload['draft_courier_service_id'] = (int) $courierContext['service']->id;
            $payload['draft_courier_city_id'] = (int) $courierContext['city']->id;
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $courierContext
     */
    private function book(Order $order, User $reseller, array $courierContext): void
    {
        $this->payments->assertCourierReadyForBooking($order->fresh());
        $this->booking->book(
            $order->fresh(['shipment']),
            (int) $courierContext['service']->courier_id,
            (int) $courierContext['service']->id,
            (int) $courierContext['city']->id,
            (int) $reseller->id,
            (int) $reseller->company_id,
        );
    }

    private function dispatchBookedOrder(Order $order, User $supplier, ProductVariant $variant): Order
    {
        $supplierId = (int) $supplier->id;
        $this->fulfillment->sendToPrint($order->fresh(), $supplierId, $supplierId);
        $this->fulfillment->markPrinted($order->fresh(['shipment', 'fulfillment']), $supplierId, $supplierId);
        $this->fulfillment->sendToPackaging($order->fresh(), $supplierId, $supplierId);
        $this->fulfillment->incrementPackedByBarcode(
            $order->fresh(),
            trim((string) $variant->barcode),
            $supplierId,
            $supplierId,
        );
        $this->fulfillment->completePackaging($order->fresh(), $supplierId, $supplierId);

        return $order->fresh(['items', 'shipment', 'fulfillment']);
    }

    private function submitBankTransfer(Order $order, User $reseller, string $amount, string $runId): OrderPaymentSubmission
    {
        $slip = UploadedFile::fake()->create('mansettle-'.$runId.'-slip.pdf', 20, 'application/pdf');

        return $this->payments->submitBankTransfer(
            $order->fresh(),
            $reseller,
            $slip,
            'MS-'.$runId.'-'.$order->id,
            $amount,
            $this->catalog->marker($runId).' bank transfer',
            (int) $reseller->company_id,
        );
    }

    private function registerLocalAdapter(string $courierCode, string $runId, string $trackingNumber): void
    {
        $adapter = new LocalTestCourierBookingAdapter($runId, $trackingNumber);
        $this->adapterResolver->register($courierCode, $adapter);
        $resolved = $this->adapterResolver->resolve(new Courier(['code' => $courierCode]));
        if (! $resolved instanceof LocalTestCourierBookingAdapter) {
            throw new RuntimeException('Refusing to book '.$courierCode.' because the local test adapter is not registered.');
        }
    }

    private function customerPhone(string $market, int $sequence): string
    {
        $suffix = str_pad((string) $sequence, 4, '0', STR_PAD_LEFT);

        return $market === 'MY' ? '011940'.$suffix : '070940'.$suffix;
    }

    private function validationMessage(ValidationException $exception): string
    {
        $messages = [];
        foreach ($exception->errors() as $errors) {
            foreach ($errors as $error) {
                $messages[] = (string) $error;
            }
        }

        return $messages === [] ? $exception->getMessage() : implode(' ', $messages);
    }
}

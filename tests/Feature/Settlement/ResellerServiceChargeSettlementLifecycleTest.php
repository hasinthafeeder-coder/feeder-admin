<?php

namespace Tests\Feature\Settlement;

use Feeder\Core\Models\Order;
use Feeder\Core\Models\ResellerEarningObligation;
use Feeder\Core\Models\User;
use Feeder\Core\Services\ResellerServiceChargeService;
use Feeder\Core\Services\Settlement\ResellerEarningObligationService;
use Tests\Support\SetsUpMarketData;
use Tests\Support\UsesMysqlTestDatabase;
use Tests\TestCase;

/**
 * Service-charge capture into order/earning snapshots for the settlement lifecycle.
 * Uses the shared dropshipping DB inside a rolled-back transaction.
 */
class ResellerServiceChargeSettlementLifecycleTest extends TestCase
{
    use SetsUpMarketData;
    use UsesMysqlTestDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpMysqlTestDatabase();
        $this->seedMarketLookups();
        app(ResellerServiceChargeService::class)->setDefaultCharge('lk', '75.00');
    }

    protected function tearDown(): void
    {
        $this->tearDownMysqlTestDatabase();
        parent::tearDown();
    }

    public function test_default_lkr_75_is_applied_once_when_order_snapshot_missing(): void
    {
        $order = $this->lkOrderWithReseller();
        $order->forceFill(['reseller_service_charge_snapshot' => null])->save();

        $this->ensureServiceChargeSnapshot($order->fresh(['market']));
        $this->assertSame('75.00', (string) $order->fresh()->reseller_service_charge_snapshot);

        app(ResellerServiceChargeService::class)->setDefaultCharge('lk', '40.00');
        $this->ensureServiceChargeSnapshot($order->fresh(['market']));
        $this->assertSame('75.00', (string) $order->fresh()->reseller_service_charge_snapshot);
    }

    public function test_reseller_zero_override_is_snapshotted_and_not_rewritten_after_default_change(): void
    {
        $order = $this->lkOrderWithReseller();
        $reseller = User::query()->findOrFail((int) $order->reseller_id);
        $charges = app(ResellerServiceChargeService::class);
        $charges->setResellerOverride($reseller->fresh(['company.allowedMarkets']), 'lk', '0.00');

        $order->forceFill(['reseller_service_charge_snapshot' => null])->save();
        $this->ensureServiceChargeSnapshot($order->fresh(['market']));
        $this->assertSame('0.00', (string) $order->fresh()->reseller_service_charge_snapshot);

        $charges->setDefaultCharge('lk', '99.00');
        $charges->setResellerOverride($reseller->fresh(['company.allowedMarkets']), 'lk', '40.00');
        $this->ensureServiceChargeSnapshot($order->fresh(['market']));
        $this->assertSame('0.00', (string) $order->fresh()->reseller_service_charge_snapshot);
    }

    public function test_removed_market_default_applies_zero_without_affecting_myr(): void
    {
        $charges = app(ResellerServiceChargeService::class);
        $charges->clearDefaultCharge('lk');

        $this->assertSame('0.00', $charges->getDefaultCharge('lk'));
        $this->assertSame('15.00', $charges->getDefaultCharge('my'));

        $order = $this->lkOrderWithReseller();
        $order->forceFill(['reseller_service_charge_snapshot' => null])->save();
        $this->ensureServiceChargeSnapshot($order->fresh(['market']));

        $this->assertSame('0.00', (string) $order->fresh()->reseller_service_charge_snapshot);
        $this->assertSame('15.00', $charges->getDefaultCharge('my'));
    }

    public function test_existing_earning_obligation_service_charge_snapshot_is_not_rewritten_on_retry(): void
    {
        $obligation = ResellerEarningObligation::query()
            ->where('currency_code_snapshot', 'LKR')
            ->whereNotNull('service_charge_snapshot')
            ->orderByDesc('id')
            ->first();

        if ($obligation === null) {
            $this->markTestSkipped('No LKR earning obligation exists in the local database.');
        }

        $original = number_format((float) $obligation->service_charge_snapshot, 2, '.', '');
        $order = Order::query()->with(['items', 'market', 'currency', 'shipment', 'paymentSubmissions'])
            ->findOrFail((int) $obligation->order_id);

        $import = $obligation->courier_receipt_import_id !== null
            ? \Feeder\Core\Models\CourierReceiptImport::query()->find((int) $obligation->courier_receipt_import_id)
            : null;
        $row = $obligation->courier_receipt_import_row_id !== null
            ? \Feeder\Core\Models\CourierReceiptImportRow::query()->find((int) $obligation->courier_receipt_import_row_id)
            : null;

        if ($import === null || $row === null) {
            $this->markTestSkipped('Earning obligation is missing remittance evidence references.');
        }

        app(ResellerServiceChargeService::class)->setDefaultCharge('lk', '12.00');

        $result = app(ResellerEarningObligationService::class)->recordEarningForConfirmedDelivery(
            $order,
            $import,
            $row,
            null,
        );

        $this->assertFalse($result['created']);
        $this->assertSame($obligation->id, $result['obligation']?->id);
        $this->assertSame(
            $original,
            number_format((float) $result['obligation']->service_charge_snapshot, 2, '.', ''),
        );
        $this->assertSame(
            1,
            ResellerEarningObligation::query()->where('order_id', $order->id)->count(),
        );
    }

    private function lkOrderWithReseller(): Order
    {
        $order = Order::query()
            ->where('market_id', $this->marketByCode('lk')->id)
            ->whereNotNull('reseller_id')
            ->orderByDesc('id')
            ->first();

        if ($order === null) {
            $this->markTestSkipped('No Sri Lanka order with a reseller exists in the local database.');
        }

        return $order;
    }

    private function ensureServiceChargeSnapshot(Order $order): void
    {
        $method = new \ReflectionMethod(ResellerEarningObligationService::class, 'ensureOrderServiceChargeSnapshot');
        $method->setAccessible(true);
        $method->invoke(app(ResellerEarningObligationService::class), $order);
    }
}

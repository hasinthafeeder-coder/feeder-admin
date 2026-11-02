<?php

namespace App\Services\Settlement\ManualSettlement;

use Feeder\Core\Models\Courier;
use Feeder\Core\Models\CourierCity;
use Feeder\Core\Models\CourierService;
use Feeder\Core\Models\Order;
use Feeder\Core\Services\Courier\Testing\LocalTestCourierBookingAdapter;
use InvalidArgumentException;
use RuntimeException;

/**
 * Allocates synthetic waybills through LocalTestCourierBookingAdapter.
 *
 * The adapter's own sequence uses the STLRA / STLBG / STLAPI prefixes already
 * present on SETTLETEST shipments. This factory forces a MANSETTLE prefix so
 * those waybills are never reused. No courier HTTP call is made.
 */
class ManualSettlementWaybillFactory
{
    /** @var array<string, string> */
    private const PREFIX = [
        'ROYAL' => 'MSRA',
        'TRANSEXPRESS' => 'MSTX',
        'FARDAR' => 'MSFD',
    ];

    /** @var list<string> */
    private const FORBIDDEN_PREFIXES = [
        'STL',
        'SETTLETEST',
        'STLRAR',
        'STLBGR',
        'STLAPI',
        'STLRA',
        'STLBG',
    ];

    /**
     * @param  list<array<string, mixed>>  $orders
     * @return array{orders: list<array<string, mixed>>, unknown_by_courier: array<string, string>}
     */
    public function assign(array $orders, string $runId): array
    {
        $sequence = [];
        foreach (ManualSettlementScenarioCatalog::COURIER_CODES as $code) {
            $sequence[$code] = 0;
        }

        $assigned = [];
        foreach ($orders as $order) {
            $courier = $order['courier'] ?? null;
            if (! is_string($courier) || $courier === '') {
                $order['tracking_number'] = null;
                $assigned[] = $order;

                continue;
            }

            $outcome = (string) $order['outcome'];
            if (! in_array($outcome, ['deliver', 'return_candidate', 'non_delivered'], true)) {
                $order['tracking_number'] = null;
                $assigned[] = $order;

                continue;
            }

            $sequence[$courier] = ($sequence[$courier] ?? 0) + 1;
            $order['tracking_number'] = $this->trackingNumber($courier, $runId, $sequence[$courier]);
            $assigned[] = $order;
        }

        $unknown = [];
        foreach (ManualSettlementScenarioCatalog::COURIER_CODES as $code) {
            $unknown[$code] = $this->unknownTrackingNumber($code, $runId);
        }

        return [
            'orders' => $assigned,
            'unknown_by_courier' => $unknown,
        ];
    }

    public function trackingNumber(string $courierCode, string $runId, int $sequence): string
    {
        $composed = $this->compose($courierCode, $runId, $sequence, false);
        $issued = $this->issueThroughAdapter($courierCode, $runId, $composed);
        $this->assertAllowed($issued);

        return $issued;
    }

    public function unknownTrackingNumber(string $courierCode, string $runId): string
    {
        $issued = $this->compose($courierCode, $runId, 1, true);
        $this->assertAllowed($issued);

        return $issued;
    }

    public function assertAllowed(string $trackingNumber): void
    {
        $upper = strtoupper(trim($trackingNumber));
        if ($upper === '') {
            throw new InvalidArgumentException('Tracking number is empty.');
        }

        foreach (self::FORBIDDEN_PREFIXES as $prefix) {
            if (str_starts_with($upper, $prefix)) {
                throw new RuntimeException(
                    'Refusing tracking number "'.$trackingNumber.'". It uses reserved prefix '.$prefix.'.'
                );
            }
        }
    }

    private function issueThroughAdapter(string $courierCode, string $runId, string $trackingNumber): string
    {
        $adapter = new LocalTestCourierBookingAdapter($runId, $trackingNumber);
        $result = $adapter->book(
            new Order,
            new Courier(['code' => $courierCode]),
            new CourierService,
            new CourierCity,
            null,
            1.0,
            0.0,
        );

        $issued = (string) ($result['tracking_number'] ?? '');
        if ($issued !== $trackingNumber) {
            throw new RuntimeException('Local test booking adapter did not return the forced tracking number.');
        }

        $reference = (string) ($result['external_booking_ref'] ?? '');
        if (! str_contains($reference, LocalTestCourierBookingAdapter::MARKER)) {
            throw new RuntimeException('Local test booking adapter did not tag the booking as synthetic.');
        }

        return $issued;
    }

    private function compose(string $courierCode, string $runId, int $sequence, bool $unknown): string
    {
        $prefix = self::PREFIX[$courierCode] ?? null;
        if ($prefix === null) {
            throw new InvalidArgumentException('No manual-settlement waybill prefix for courier "'.$courierCode.'".');
        }

        if ($unknown) {
            $prefix = match ($courierCode) {
                'ROYAL' => 'MSUNR',
                'TRANSEXPRESS' => 'MSUNT',
                'FARDAR' => 'MSUNF',
                default => throw new InvalidArgumentException('Unsupported courier "'.$courierCode.'".'),
            };
        }

        $slug = substr(preg_replace('/[^A-Za-z0-9]/', '', $runId) ?? '', 0, 8);
        if ($slug === '') {
            $slug = 'RUN';
        }

        return $prefix.$slug.str_pad((string) $sequence, 5, '0', STR_PAD_LEFT);
    }
}

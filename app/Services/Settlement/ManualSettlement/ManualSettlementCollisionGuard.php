<?php

namespace App\Services\Settlement\ManualSettlement;

use Feeder\Core\Models\Order;
use Feeder\Core\Models\ReferralCode;
use Feeder\Core\Models\Shipment;
use Feeder\Core\Models\User;
use Feeder\Core\Services\Courier\Testing\LocalTestCourierBookingAdapter;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Read-only collision checks. Refuses a run that would touch existing orders,
 * waybills, referral codes, phones, or a previous MANSETTLE / SETTLETEST run.
 */
class ManualSettlementCollisionGuard
{
    public function __construct(
        private readonly ManualSettlementScenarioCatalog $catalog,
    ) {}

    /**
     * @param  list<string>  $trackingNumbers
     * @param  list<string>  $phones
     * @param  list<string>  $emails
     */
    public function assertClear(string $runId, array $trackingNumbers, array $phones, array $emails): void
    {
        $failures = $this->failures($runId, $trackingNumbers, $phones, $emails);
        if ($failures !== []) {
            throw new RuntimeException(
                'Refusing to run "'.$runId.'" because of existing data: '.implode(' ', $failures)
            );
        }
    }

    /**
     * @param  list<string>  $trackingNumbers
     * @param  list<string>  $phones
     * @param  list<string>  $emails
     * @return list<string>
     */
    public function failures(string $runId, array $trackingNumbers, array $phones, array $emails): array
    {
        if (! Schema::hasTable('orders')) {
            return ['Orders table is not available, so collisions cannot be verified.'];
        }

        $failures = [];
        $marker = $this->catalog->marker($runId);
        $legacyMarkers = [$marker, 'SETTLETEST:'.$runId];

        if (Schema::hasColumn('orders', 'legacy_order_number')) {
            $existing = Order::query()->whereIn('legacy_order_number', $legacyMarkers)->count();
            if ($existing > 0) {
                $failures[] = 'Run id already exists on '.$existing.' order(s) ('.$marker.' or SETTLETEST:'.$runId.').';
            }
        }

        if (Schema::hasTable('shipments') && Schema::hasColumn('shipments', 'external_booking_ref')) {
            $refs = [
                LocalTestCourierBookingAdapter::MARKER.':'.$runId,
                $marker,
            ];
            $bookings = Shipment::query()->whereIn('external_booking_ref', $refs)->count();
            if ($bookings > 0) {
                $failures[] = 'Run id already exists on '.$bookings.' shipment booking reference(s).';
            }
        }

        $trackingNumbers = array_values(array_unique(array_filter($trackingNumbers, static fn ($value): bool => is_string($value) && $value !== '')));
        if ($trackingNumbers !== [] && Schema::hasTable('shipments') && Schema::hasColumn('shipments', 'tracking_number')) {
            foreach (array_chunk($trackingNumbers, 400) as $chunk) {
                $hit = Shipment::query()->whereIn('tracking_number', $chunk)->value('tracking_number');
                if (is_string($hit) && $hit !== '') {
                    $failures[] = 'Tracking number "'.$hit.'" already exists.';
                    break;
                }
            }
        }

        if (Schema::hasTable('referral_codes') && Schema::hasColumn('referral_codes', 'code')) {
            $reservedCode = 'MS'.$runId;
            $reserved = ReferralCode::query()->whereRaw('UPPER(code) = ?', [strtoupper($reservedCode)])->value('code');
            if (is_string($reserved) && $reserved !== '') {
                $failures[] = 'Referral code "'.$reserved.'" already exists.';
            }
        }

        if (Schema::hasTable('users')) {
            foreach (array_chunk($phones, 400) as $chunk) {
                if ($chunk === [] || ! Schema::hasColumn('users', 'phone')) {
                    break;
                }
                $phone = User::query()->whereIn('phone', $chunk)->value('phone');
                if (is_string($phone) && $phone !== '') {
                    $failures[] = 'Phone "'.$phone.'" already belongs to a user.';
                    break;
                }
            }

            foreach (array_chunk($emails, 400) as $chunk) {
                if ($chunk === [] || ! Schema::hasColumn('users', 'email')) {
                    break;
                }
                $email = User::query()->whereIn('email', $chunk)->value('email');
                if (is_string($email) && $email !== '') {
                    $failures[] = 'Email "'.$email.'" already belongs to a user.';
                    break;
                }
            }
        }

        return $failures;
    }
}

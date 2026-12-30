<?php

namespace App\Services\Report;

use Feeder\Core\Models\Market;
use Feeder\Core\Services\Courier\Performance\CourierPerformanceScope;
use Feeder\Core\Services\Courier\Performance\CourierPerformanceService;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Courier delivery performance across all resellers for one active market.
 * Test orders (CourierPerformanceScope::TEST_ORDER_MARKER_PREFIXES) are excluded.
 */
class DeliveryServicesReportService
{
    public const PERMISSION = 'reports.delivery-services';

    public function __construct(
        private readonly CourierPerformanceService $performance,
    ) {}

    /**
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function report(?int $marketId, ?int $courierId): array
    {
        $markets = $this->activeMarkets();

        if ($markets->isEmpty()) {
            return ['available' => false, 'markets' => [], 'market' => null];
        }

        $market = $this->resolveMarket($markets, $marketId);

        return [
            'available' => true,
            'markets' => $markets
                ->map(static fn (Market $candidate): array => self::marketPayload($candidate))
                ->values()
                ->all(),
            'market' => self::marketPayload($market),
        ] + $this->performance->report(CourierPerformanceScope::acrossResellers((int) $market->id), $courierId);
    }

    /**
     * @return Collection<int, Market>
     */
    private function activeMarkets(): Collection
    {
        return Market::query()
            ->where('is_active', true)
            ->orderBy('id')
            ->get(['id', 'code', 'name']);
    }

    /**
     * @param  Collection<int, Market>  $markets
     *
     * @throws ValidationException
     */
    private function resolveMarket(Collection $markets, ?int $marketId): Market
    {
        if ($marketId === null) {
            return $markets->first();
        }

        $market = $markets->first(static fn (Market $candidate): bool => (int) $candidate->id === $marketId);

        if ($market === null) {
            throw ValidationException::withMessages([
                'market_id' => ['Select an active market.'],
            ]);
        }

        return $market;
    }

    /**
     * @return array{id: int, code: string, name: string}
     */
    private static function marketPayload(Market $market): array
    {
        return [
            'id' => (int) $market->id,
            'code' => (string) $market->code,
            'name' => (string) $market->name,
        ];
    }
}

<?php

namespace App\Services\Finance;

use Carbon\CarbonImmutable;
use Feeder\Core\Models\IntroducerBonusMonthlyBatch;
use Feeder\Core\Models\Market;
use Feeder\Core\Services\IntroducerBonus\IntroducerBonusMonthlySettlementService;
use Feeder\Core\Support\DecimalAmount;
use Feeder\Core\Support\MarketBusinessDateResolver;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Company Bonus card: introducer bonus still payable after the last successful generation.
 *
 * Eligibility, the own-order target, the bonus rate and the already-generated filter all
 * come from IntroducerBonusMonthlySettlementService::preview(). This class only chooses
 * which months to preview and adds the results per currency. It never generates,
 * rebuilds or pays a batch, and it does not depend on the Latest Details / Next Payment mode.
 */
class FinancialOverviewBonusService
{
    public const MAX_MONTHS = 12;

    private const CURRENCIES = ['LKR', 'MYR'];

    public function __construct(
        private readonly IntroducerBonusMonthlySettlementService $settlement,
        private readonly MarketBusinessDateResolver $businessDates,
    ) {}

    /**
     * @return array{own_order_target: int, currencies: array<string, array<string, mixed>>}
     */
    public function summarize(): array
    {
        $result = [
            'own_order_target' => $this->settlement->ownOrderTarget(),
            'currencies' => [],
        ];

        try {
            $markets = Market::query()->with('currency')->where('is_active', true)->orderBy('id')->get();
        } catch (QueryException $exception) {
            report($exception);

            foreach (self::CURRENCIES as $code) {
                $result['currencies'][$code] = $this->unavailable('Markets are not available, so the bonus cannot be previewed.');
            }

            return $result;
        }

        $byCurrency = [];

        foreach ($markets as $market) {
            $code = strtoupper(trim((string) ($market->currency?->iso_code ?? '')));

            if (in_array($code, self::CURRENCIES, true)) {
                $byCurrency[$code][] = $market;
            }
        }

        foreach (self::CURRENCIES as $code) {
            $result['currencies'][$code] = isset($byCurrency[$code])
                ? $this->forCurrency($byCurrency[$code])
                : $this->unavailable('No active '.$code.' market is stored.');
        }

        return $result;
    }

    /**
     * @param  list<Market>  $markets
     * @return array<string, mixed>
     */
    private function forCurrency(array $markets): array
    {
        $amount = '0.00';
        $orders = 0;
        $introducers = [];
        $since = null;

        try {
            foreach ($markets as $market) {
                foreach ($this->monthsToPreview($market) as [$year, $month]) {
                    $statement = $this->settlement->preview($market, $year, $month);

                    foreach ($statement['eligible_introducers'] as $introducer) {
                        $lines = $introducer['lines'] ?? null;
                        $orders += is_array($lines) ? count($lines) : (int) $introducer['team_order_count'];
                        $amount = bcadd($amount, (string) $introducer['amount'], DecimalAmount::SCALE);
                        $introducers[$market->id.':'.$introducer['introducer_user_id']] = true;
                    }

                    $label = sprintf('%04d-%02d', $year, $month);
                    $since = $since === null || $label < $since ? $label : $since;
                }
            }
        } catch (ValidationException $exception) {
            return $this->unavailable((string) collect($exception->errors())->flatten()->first());
        } catch (RuntimeException|QueryException $exception) {
            report($exception);

            return $this->unavailable('The introducer bonus preview could not be loaded.');
        }

        return [
            'available' => true,
            'amount' => $amount,
            'introducer_count' => count($introducers),
            'order_count' => $orders,
            'since_month' => $since,
            'reason' => null,
        ];
    }

    /**
     * From the month of the last successful batch (its already-generated introducers are
     * hidden by preview) up to the current market month. Without a batch, the latest
     * MAX_MONTHS months are previewed.
     *
     * @return list<array{0: int, 1: int}>
     */
    private function monthsToPreview(Market $market): array
    {
        $now = CarbonImmutable::now($this->businessDates->timezoneFor($market));
        $current = $now->startOfMonth();
        $last = IntroducerBonusMonthlyBatch::query()
            ->where('market_id', $market->id)
            ->whereIn('status', [IntroducerBonusMonthlyBatch::STATUS_GENERATED, IntroducerBonusMonthlyBatch::STATUS_PAID])
            ->orderByDesc('period_year')
            ->orderByDesc('period_month')
            ->first();

        $earliest = $current->subMonthsNoOverflow(self::MAX_MONTHS - 1);
        $start = $last === null
            ? $earliest
            : CarbonImmutable::create((int) $last->period_year, (int) $last->period_month, 1, 0, 0, 0, $now->timezone);

        if ($start->greaterThan($current)) {
            $start = $current;
        }

        if ($start->lessThan($earliest)) {
            $start = $earliest;
        }

        $months = [];

        for ($cursor = $start; $cursor->lessThanOrEqualTo($current); $cursor = $cursor->addMonthNoOverflow()) {
            $months[] = [(int) $cursor->year, (int) $cursor->month];
        }

        return $months;
    }

    /**
     * @return array<string, mixed>
     */
    private function unavailable(string $reason): array
    {
        return [
            'available' => false,
            'amount' => null,
            'introducer_count' => null,
            'order_count' => null,
            'since_month' => null,
            'reason' => $reason !== '' ? $reason : 'The introducer bonus is not available.',
        ];
    }
}

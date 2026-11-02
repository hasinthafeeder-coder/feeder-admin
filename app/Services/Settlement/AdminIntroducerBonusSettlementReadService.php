<?php

namespace App\Services\Settlement;

use Feeder\Core\Models\IntroducerBonusEvent;
use Feeder\Core\Models\IntroducerBonusLine;
use Feeder\Core\Models\IntroducerBonusMonthlyBatch;
use Feeder\Core\Models\User;
use Feeder\Core\Services\IntroducerBonus\IntroducerBonusMonthlySettlementService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Read model for introducer bonus settlements.
 *
 * Totals come from persisted bonus lines and batch payment status.
 * LKR and MYR are never added together. This service does not generate
 * batches or record payments.
 */
class AdminIntroducerBonusSettlementReadService
{
    public const RESELLER_PAGE_NAME = 'resellers_page';

    public const LINE_PAGE_NAME = 'lines_page';

    public const PER_PAGE = 20;

    /**
     * @return array{
     *     rows: LengthAwarePaginator<int, array<string, mixed>>,
     *     totals_by_currency: list<array{currency: string, generated: string, paid: string, outstanding: string}>
     * }
     */
    public function resellerOverview(string $search): array
    {
        $paginator = $this->groupedResellerQuery($search)
            ->orderByRaw('MAX((batches.period_year * 100) + batches.period_month) DESC')
            ->orderBy('introducer_bonus_lines.introducer_user_id')
            ->orderBy('batches.currency_code_snapshot')
            ->paginate(self::PER_PAGE, ['*'], self::RESELLER_PAGE_NAME)
            ->withQueryString();

        $paginator->through(fn (object $row): array => $this->presentResellerRow($row));

        return [
            'rows' => $paginator,
            'totals_by_currency' => $this->currencyTotals($search),
        ];
    }

    /**
     * @return array{
     *     batches: list<array<string, mixed>>,
     *     lines: LengthAwarePaginator<int, IntroducerBonusLine>,
     *     totals_by_currency: list<array{currency: string, generated: string, paid: string, outstanding: string}>
     * }
     */
    public function resellerDetail(User $reseller): array
    {
        $batches = IntroducerBonusMonthlyBatch::query()
            ->with('payment')
            ->whereHas('lines', function ($query) use ($reseller): void {
                $query->where('introducer_user_id', $reseller->id);
            })
            ->orderByDesc('period_year')
            ->orderByDesc('period_month')
            ->orderByDesc('id')
            ->get();

        $batchIds = $batches->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $aggregates = $this->lineAggregatesForIntroducer((int) $reseller->id, $batchIds);
        $eligibility = $this->eligibilityForBatches($batchIds);
        $rows = [];
        $totals = [];

        foreach ($batches as $batch) {
            $aggregate = $aggregates->get($batch->id);
            $meta = $eligibility[(int) $batch->id][(int) $reseller->id] ?? null;
            $amount = $this->money($aggregate->amount ?? '0.00');
            $currency = (string) ($aggregate->currency_code_snapshot ?? $batch->currency_code_snapshot);
            $paid = $batch->status === IntroducerBonusMonthlyBatch::STATUS_PAID ? $amount : '0.00';
            $outstanding = $batch->status === IntroducerBonusMonthlyBatch::STATUS_PAID ? '0.00' : $amount;
            $totals[$currency]['generated'] = $this->addMoney($totals[$currency]['generated'] ?? '0.00', $amount);
            $totals[$currency]['paid'] = $this->addMoney($totals[$currency]['paid'] ?? '0.00', $paid);
            $totals[$currency]['outstanding'] = $this->addMoney($totals[$currency]['outstanding'] ?? '0.00', $outstanding);

            $rows[] = [
                'batch_uuid' => (string) $batch->uuid,
                'batch_number' => (string) $batch->batch_number,
                'period' => sprintf('%04d-%02d', (int) $batch->period_year, (int) $batch->period_month),
                'market_code' => (string) $batch->market_code_snapshot,
                'generated_at' => $batch->generated_at?->timezone((string) ($batch->timezone_snapshot ?: 'UTC'))->format('Y-m-d H:i'),
                'generation_timezone' => (string) ($batch->timezone_snapshot ?: 'UTC'),
                'generation_source' => $this->sourceLabel((string) $batch->generation_source),
                'own_qualifying_order_count' => $meta['own_qualifying_order_count'] ?? null,
                'target_eligibility' => $this->targetEligibility($meta),
                'direct_child_order_count' => (int) ($aggregate->direct_child_order_count ?? 0),
                'bonus_rate' => $this->money($aggregate->bonus_rate_snapshot ?? $batch->bonus_rate_snapshot),
                'amount' => $amount,
                'currency_code' => $currency,
                'batch_status' => (string) $batch->status,
                'payment_status' => $this->batchPaymentLabel($batch),
                'paid_on' => $batch->payment?->paid_on?->format('Y-m-d'),
                'payment_reference' => $batch->payment?->reference,
                'payment_amount' => $batch->payment === null ? null : $this->money($batch->payment->amount),
            ];
        }

        $lines = IntroducerBonusLine::query()
            ->with('batch.payment')
            ->where('introducer_user_id', $reseller->id)
            ->orderByDesc('id')
            ->paginate(50, ['*'], self::LINE_PAGE_NAME)
            ->withQueryString();

        return [
            'batches' => $rows,
            'lines' => $lines,
            'totals_by_currency' => $this->presentCurrencyTotals($totals),
        ];
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function batchIntroducers(IntroducerBonusMonthlyBatch $batch): Collection
    {
        $aggregates = IntroducerBonusLine::query()
            ->where('batch_id', $batch->id)
            ->select('introducer_user_id')
            ->selectRaw('COUNT(*) as direct_child_order_count')
            ->selectRaw('SUM(amount) as amount')
            ->selectRaw('MIN(bonus_rate_snapshot) as bonus_rate_snapshot')
            ->selectRaw('MAX(currency_code_snapshot) as currency_code_snapshot')
            ->groupBy('introducer_user_id')
            ->orderBy('introducer_user_id')
            ->get();

        $users = User::withTrashed()
            ->with('profile')
            ->whereIn('id', $aggregates->pluck('introducer_user_id')->all())
            ->get()
            ->keyBy('id');

        $eligibility = $this->eligibilityForBatches([(int) $batch->id]);
        $batchEligibility = $eligibility[(int) $batch->id] ?? [];

        return $aggregates->map(function (object $aggregate) use ($users, $batchEligibility, $batch): array {
            $userId = (int) $aggregate->introducer_user_id;
            $user = $users->get($userId);
            $meta = $batchEligibility[$userId] ?? null;

            return [
                'introducer_user_id' => $userId,
                'uuid' => (string) ($user->uuid ?? ''),
                'name' => $this->displayName($user, $userId),
                'email' => (string) ($user->email ?? ''),
                'own_qualifying_order_count' => $meta['own_qualifying_order_count'] ?? null,
                'target_eligibility' => $this->targetEligibility($meta),
                'direct_child_order_count' => (int) $aggregate->direct_child_order_count,
                'bonus_rate' => $this->money($aggregate->bonus_rate_snapshot ?? $batch->bonus_rate_snapshot),
                'amount' => $this->money($aggregate->amount),
                'currency_code' => (string) ($aggregate->currency_code_snapshot ?: $batch->currency_code_snapshot),
                'payment_status' => $this->batchPaymentLabel($batch),
            ];
        })->values();
    }

    public function sourceLabel(string $source): string
    {
        return match ($source) {
            IntroducerBonusMonthlyBatch::GENERATION_SOURCE_SCHEDULED => 'Automatic',
            IntroducerBonusMonthlyBatch::GENERATION_SOURCE_MANUAL => 'Manual',
            default => $source !== '' ? $source : 'Not recorded',
        };
    }

    public function batchPaymentLabel(IntroducerBonusMonthlyBatch $batch): string
    {
        return $batch->status === IntroducerBonusMonthlyBatch::STATUS_PAID
            ? 'Paid'
            : 'Generated, unpaid';
    }

    private function groupedResellerQuery(string $search): Builder
    {
        $query = DB::table('introducer_bonus_lines')
            ->join('introducer_bonus_monthly_batches as batches', 'batches.id', '=', 'introducer_bonus_lines.batch_id')
            ->join('users', 'users.id', '=', 'introducer_bonus_lines.introducer_user_id')
            ->leftJoin('user_profiles', 'user_profiles.user_id', '=', 'users.id')
            ->select([
                'introducer_bonus_lines.introducer_user_id',
                'users.uuid as reseller_uuid',
                'users.email as reseller_email',
                'user_profiles.first_name',
                'user_profiles.last_name',
                'batches.market_id',
                'batches.market_code_snapshot',
                'batches.currency_code_snapshot',
            ])
            ->selectRaw('SUM(introducer_bonus_lines.amount) as generated_amount')
            ->selectRaw(
                'SUM(CASE WHEN batches.status = ? THEN introducer_bonus_lines.amount ELSE 0 END) as paid_amount',
                [IntroducerBonusMonthlyBatch::STATUS_PAID],
            )
            ->selectRaw(
                'SUM(CASE WHEN batches.status = ? THEN introducer_bonus_lines.amount ELSE 0 END) as outstanding_amount',
                [IntroducerBonusMonthlyBatch::STATUS_GENERATED],
            )
            ->selectRaw('COUNT(DISTINCT batches.id) as batch_count')
            ->selectRaw('COUNT(introducer_bonus_lines.id) as line_count')
            ->selectRaw('MAX((batches.period_year * 100) + batches.period_month) as latest_period_key')
            ->groupBy([
                'introducer_bonus_lines.introducer_user_id',
                'users.uuid',
                'users.email',
                'user_profiles.first_name',
                'user_profiles.last_name',
                'batches.market_id',
                'batches.market_code_snapshot',
                'batches.currency_code_snapshot',
            ]);

        $this->applyResellerSearch($query, $search);

        return $query;
    }

    /**
     * @return list<array{currency: string, generated: string, paid: string, outstanding: string}>
     */
    private function currencyTotals(string $search): array
    {
        $query = DB::table('introducer_bonus_lines')
            ->join('introducer_bonus_monthly_batches as batches', 'batches.id', '=', 'introducer_bonus_lines.batch_id')
            ->join('users', 'users.id', '=', 'introducer_bonus_lines.introducer_user_id')
            ->leftJoin('user_profiles', 'user_profiles.user_id', '=', 'users.id')
            ->select('batches.currency_code_snapshot')
            ->selectRaw('SUM(introducer_bonus_lines.amount) as generated_amount')
            ->selectRaw(
                'SUM(CASE WHEN batches.status = ? THEN introducer_bonus_lines.amount ELSE 0 END) as paid_amount',
                [IntroducerBonusMonthlyBatch::STATUS_PAID],
            )
            ->selectRaw(
                'SUM(CASE WHEN batches.status = ? THEN introducer_bonus_lines.amount ELSE 0 END) as outstanding_amount',
                [IntroducerBonusMonthlyBatch::STATUS_GENERATED],
            )
            ->groupBy('batches.currency_code_snapshot')
            ->orderBy('batches.currency_code_snapshot');

        $this->applyResellerSearch($query, $search);

        $totals = [];

        foreach ($query->get() as $row) {
            $currency = strtoupper((string) $row->currency_code_snapshot);
            $totals[$currency] = [
                'generated' => $this->money($row->generated_amount),
                'paid' => $this->money($row->paid_amount),
                'outstanding' => $this->money($row->outstanding_amount),
            ];
        }

        return $this->presentCurrencyTotals($totals);
    }

    private function applyResellerSearch(Builder $query, string $search): void
    {
        $search = trim($search);

        if ($search === '') {
            return;
        }

        $like = '%'.addcslashes($search, '%_\\').'%';
        $name = $this->displayNameExpression();

        $query->where(function (Builder $inner) use ($search, $like, $name): void {
            $inner->where('users.email', 'like', $like)
                ->orWhere('users.uuid', 'like', $like)
                ->orWhere('user_profiles.first_name', 'like', $like)
                ->orWhere('user_profiles.last_name', 'like', $like)
                ->orWhereRaw($name.' LIKE ?', [$like]);

            if (ctype_digit($search)) {
                $inner->orWhere('users.id', (int) $search);
            }
        });
    }

    private function displayNameExpression(): string
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            return "TRIM(COALESCE(user_profiles.first_name, '') || ' ' || COALESCE(user_profiles.last_name, ''))";
        }

        return "TRIM(CONCAT(COALESCE(user_profiles.first_name, ''), ' ', COALESCE(user_profiles.last_name, '')))";
    }

    /**
     * @param  list<int>  $batchIds
     * @return Collection<int|string, object>
     */
    private function lineAggregatesForIntroducer(int $introducerId, array $batchIds): Collection
    {
        if ($batchIds === []) {
            return collect();
        }

        return IntroducerBonusLine::query()
            ->where('introducer_user_id', $introducerId)
            ->whereIn('batch_id', $batchIds)
            ->select('batch_id')
            ->selectRaw('COUNT(*) as direct_child_order_count')
            ->selectRaw('SUM(amount) as amount')
            ->selectRaw('MIN(bonus_rate_snapshot) as bonus_rate_snapshot')
            ->selectRaw('MAX(currency_code_snapshot) as currency_code_snapshot')
            ->groupBy('batch_id')
            ->get()
            ->keyBy(fn (object $row): int => (int) $row->batch_id);
    }

    /**
     * Latest generated or rebuilt event payload for each introducer on each batch.
     *
     * @param  list<int>  $batchIds
     * @return array<int, array<int, array<string, mixed>>>
     */
    private function eligibilityForBatches(array $batchIds): array
    {
        if ($batchIds === []) {
            return [];
        }

        $events = IntroducerBonusEvent::query()
            ->whereIn('batch_id', $batchIds)
            ->whereIn('event_type', [
                IntroducerBonusEvent::TYPE_GENERATED,
                IntroducerBonusEvent::TYPE_REBUILT,
            ])
            ->orderBy('id')
            ->get();

        $eligibility = [];

        foreach ($events as $event) {
            $introducers = $event->payload['introducers'] ?? [];

            if (! is_array($introducers)) {
                continue;
            }

            foreach ($introducers as $row) {
                if (! is_array($row) || ! isset($row['introducer_user_id'])) {
                    continue;
                }

                $eligibility[(int) $event->batch_id][(int) $row['introducer_user_id']] = $row;
            }
        }

        return $eligibility;
    }

    /**
     * @param  array<string, mixed>|null  $meta
     */
    private function targetEligibility(?array $meta): string
    {
        if ($meta === null || ! array_key_exists('own_qualifying_order_count', $meta)) {
            return 'Not recorded';
        }

        $own = (int) $meta['own_qualifying_order_count'];
        $recordedTarget = $meta['monthly_own_order_target'] ?? null;
        $target = is_numeric($recordedTarget) && (int) $recordedTarget > 0
            ? (int) $recordedTarget
            : IntroducerBonusMonthlySettlementService::TARGET_OWN_ORDERS;

        if ($own >= $target) {
            return 'Met the '.number_format($target).' own-order target';
        }

        if ((bool) ($meta['target_exception_applied'] ?? false)) {
            return 'Target exception applied';
        }

        return 'Below the '.number_format($target).' own-order target';
    }

    /**
     * @return array<string, mixed>
     */
    private function presentResellerRow(object $row): array
    {
        $generated = $this->money($row->generated_amount ?? '0.00');
        $paid = $this->money($row->paid_amount ?? '0.00');
        $outstanding = $this->money($row->outstanding_amount ?? '0.00');
        $period = (int) ($row->latest_period_key ?? 0);
        $userId = (int) $row->introducer_user_id;
        $name = trim(((string) ($row->first_name ?? '')).' '.((string) ($row->last_name ?? '')));

        return [
            'introducer_user_id' => $userId,
            'uuid' => (string) ($row->reseller_uuid ?? ''),
            'email' => (string) ($row->reseller_email ?? ''),
            'name' => $name !== '' ? $name : ((string) ($row->reseller_email ?: '#'.$userId)),
            'market_code' => (string) $row->market_code_snapshot,
            'currency_code' => (string) $row->currency_code_snapshot,
            'generated_amount' => $generated,
            'paid_amount' => $paid,
            'outstanding_amount' => $outstanding,
            'batch_count' => (int) $row->batch_count,
            'line_count' => (int) $row->line_count,
            'latest_period' => $period > 0 ? sprintf('%04d-%02d', intdiv($period, 100), $period % 100) : '',
            'payment_status' => $this->settlementStatus($generated, $paid, $outstanding),
        ];
    }

    private function settlementStatus(string $generated, string $paid, string $outstanding): string
    {
        if ((float) $generated <= 0) {
            return 'No payable bonus';
        }

        if ((float) $outstanding <= 0) {
            return 'Paid';
        }

        if ((float) $paid <= 0) {
            return 'Unpaid';
        }

        return 'Partially paid';
    }

    /**
     * @param  array<string, array{generated: string, paid: string, outstanding: string}>  $totals
     * @return list<array{currency: string, generated: string, paid: string, outstanding: string}>
     */
    private function presentCurrencyTotals(array $totals): array
    {
        ksort($totals);
        $rows = [];

        foreach ($totals as $currency => $amounts) {
            if ($currency === '') {
                continue;
            }

            $rows[] = [
                'currency' => $currency,
                'generated' => $this->money($amounts['generated'] ?? '0.00'),
                'paid' => $this->money($amounts['paid'] ?? '0.00'),
                'outstanding' => $this->money($amounts['outstanding'] ?? '0.00'),
            ];
        }

        return $rows;
    }

    private function displayName(?User $user, int $userId): string
    {
        $name = trim(((string) ($user?->profile?->first_name ?? '')).' '.((string) ($user?->profile?->last_name ?? '')));

        if ($name !== '') {
            return $name;
        }

        $email = trim((string) ($user->email ?? ''));

        return $email !== '' ? $email : '#'.$userId;
    }

    private function addMoney(string $left, string $right): string
    {
        return $this->money(((float) $left) + ((float) $right));
    }

    private function money(mixed $amount): string
    {
        return number_format((float) $amount, 2, '.', '');
    }
}

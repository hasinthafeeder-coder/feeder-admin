<?php

namespace App\Services\Settlement;

use Feeder\Core\Models\IntroducerBonusLine;
use Feeder\Core\Models\IntroducerBonusMonthlyBatch;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/**
 * Read-only listing for monthly introducer bonus batches.
 *
 * With no batch filters, every persisted batch is listed, newest business month first.
 * Market, year, and month filters apply only when those fields are submitted.
 */
class AdminIntroducerBonusBatchReadService
{
    public const PAGE_NAME = 'batches_page';

    public const PER_PAGE = 20;

    /**
     * @param  array{
     *     market_uuid?: string,
     *     period_year?: string,
     *     period_month?: string,
     *     status?: string
     * }  $filters
     * @param  array<string, scalar|null>  $persist
     */
    public function paginate(array $filters, array $persist = []): LengthAwarePaginator
    {
        $filters = $this->normalize($filters);

        $query = IntroducerBonusMonthlyBatch::query()
            ->select('introducer_bonus_monthly_batches.*')
            ->with(['market.currency', 'payment'])
            ->addSelect([
                'introducer_count' => IntroducerBonusLine::query()
                    ->selectRaw('count(distinct introducer_user_id)')
                    ->whereColumn('introducer_bonus_lines.batch_id', 'introducer_bonus_monthly_batches.id'),
            ]);

        $this->applyFilters($query, $filters);

        $paginator = $query
            ->orderByDesc('period_year')
            ->orderByDesc('period_month')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE, ['*'], self::PAGE_NAME)
            ->withQueryString();

        $appends = [];

        foreach ([
            'batch_market_uuid' => $filters['market_uuid'],
            'batch_period_year' => $filters['period_year'],
            'batch_period_month' => $filters['period_month'],
            'batch_status' => $filters['status'],
        ] as $key => $value) {
            if ($value !== '') {
                $appends[$key] = $value;
            }
        }

        foreach ($persist as $key => $value) {
            if ($value !== null && $value !== '') {
                $appends[$key] = $value;
            }
        }

        if ($appends !== []) {
            $paginator->appends($appends);
        }

        return $paginator;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function hasActiveFilters(array $filters): bool
    {
        $filters = $this->normalize($filters);

        return $filters['market_uuid'] !== ''
            || $filters['period_year'] !== ''
            || $filters['period_month'] !== ''
            || $filters['status'] !== '';
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{market_uuid: string, period_year: string, period_month: string, status: string}
     */
    public function normalize(array $filters): array
    {
        return [
            'market_uuid' => trim((string) ($filters['market_uuid'] ?? '')),
            'period_year' => trim((string) ($filters['period_year'] ?? '')),
            'period_month' => trim((string) ($filters['period_month'] ?? '')),
            'status' => strtoupper(trim((string) ($filters['status'] ?? ''))),
        ];
    }

    /**
     * @param  Builder<IntroducerBonusMonthlyBatch>  $query
     * @param  array{market_uuid: string, period_year: string, period_month: string, status: string}  $filters
     */
    private function applyFilters(Builder $query, array $filters): void
    {
        if ($filters['market_uuid'] !== '') {
            $marketUuid = $filters['market_uuid'];
            $query->whereHas('market', function (Builder $market) use ($marketUuid): void {
                $market->where('uuid', $marketUuid);
            });
        }

        if ($filters['period_year'] !== '') {
            $query->where('period_year', (int) $filters['period_year']);
        }

        if ($filters['period_month'] !== '') {
            $query->where('period_month', (int) $filters['period_month']);
        }

        if ($filters['status'] !== '') {
            $query->where('status', $filters['status']);
        }
    }
}

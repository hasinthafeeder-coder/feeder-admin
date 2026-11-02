<?php

namespace App\Services\Order;

use Feeder\Core\Enums\OrderStatus;
use Feeder\Core\Models\Market;
use Feeder\Core\Models\Order;
use Feeder\Core\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Admin All Orders list.
 *
 * Admin authorization is orders.view. The query is not limited to a reseller
 * company or a supplier. Status labels come from OrderStatus.
 *
 * Summary counts use that same unscoped dataset and the active search, market,
 * reseller, and supplier filters. The status chip is omitted from the counts
 * so each status total stays visible while the table is filtered.
 */
class AdminOrderListService
{
    public const PER_PAGE = 15;

    public function __construct(
        private readonly AdminOrderListFormatter $formatter,
    ) {}

    public function paginate(Request $request): LengthAwarePaginator
    {
        return $this->scopedQuery($request, applyStatusFilter: true)
            ->with($this->listRelations())
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();
    }

    /**
     * @return array<string, int>
     */
    public function summary(Request $request): array
    {
        $rows = $this->scopedQuery($request, applyStatusFilter: false)
            ->select('status', DB::raw('COUNT(*) as aggregate'))
            ->groupBy('status')
            ->get();

        $counts = ['all' => 0];
        foreach (OrderStatus::cases() as $status) {
            $counts[$status->value] = 0;
        }

        foreach ($rows as $row) {
            $status = $row->status instanceof OrderStatus
                ? $row->status
                : OrderStatus::tryFrom((string) $row->status);

            $aggregate = (int) $row->aggregate;
            $counts['all'] += $aggregate;

            if ($status !== null) {
                $counts[$status->value] = $aggregate;
            }
        }

        return $counts;
    }

    /**
     * @return Collection<int, Market>
     */
    public function marketFilterOptions(): Collection
    {
        return Market::query()
            ->whereIn('id', Order::query()->whereNotNull('market_id')->distinct()->select('market_id'))
            ->orderBy('name')
            ->get();
    }

    /**
     * @return Collection<int, User>
     */
    public function resellerFilterOptions(): Collection
    {
        return $this->partyOptions('reseller_id');
    }

    /**
     * @return Collection<int, User>
     */
    public function supplierFilterOptions(): Collection
    {
        return $this->partyOptions('supplier_id');
    }

    /**
     * @return array{
     *     search: string,
     *     status: string,
     *     market_id: string,
     *     reseller_id: string,
     *     supplier_id: string
     * }
     */
    public function filters(Request $request): array
    {
        $status = (string) $request->input('status', '');

        return [
            'search' => trim((string) $request->input('search', '')),
            'status' => OrderStatus::tryFrom($status) !== null ? $status : '',
            'market_id' => $request->filled('market_id') ? (string) $request->integer('market_id') : '',
            'reseller_id' => $request->filled('reseller_id') ? (string) $request->integer('reseller_id') : '',
            'supplier_id' => $request->filled('supplier_id') ? (string) $request->integer('supplier_id') : '',
        ];
    }

    /**
     * @return list<string>
     */
    private function listRelations(): array
    {
        return [
            'resellerCompany',
            'reseller.profile',
            'supplier.company',
            'supplier.profile',
            'market',
            'currency',
            'shipment.courier',
            'draftCourier',
        ];
    }

    private function scopedQuery(Request $request, bool $applyStatusFilter): Builder
    {
        $filters = $this->filters($request);

        return Order::query()
            ->when($filters['market_id'] !== '', fn (Builder $query) => $query->where('market_id', (int) $filters['market_id']))
            ->when($filters['reseller_id'] !== '', fn (Builder $query) => $query->where('reseller_id', (int) $filters['reseller_id']))
            ->when($filters['supplier_id'] !== '', fn (Builder $query) => $query->where('supplier_id', (int) $filters['supplier_id']))
            ->when(
                $applyStatusFilter && $filters['status'] !== '',
                fn (Builder $query) => $query->where('status', $filters['status'])
            )
            ->when($filters['search'] !== '', function (Builder $query) use ($filters): void {
                $this->applySearch($query, $filters['search']);
            });
    }

    private function applySearch(Builder $query, string $search): void
    {
        $like = '%'.addcslashes($search, '%_\\').'%';

        $query->where(function (Builder $inner) use ($like): void {
            $inner->where('order_number', 'like', $like)
                ->orWhere('legacy_order_number', 'like', $like)
                ->orWhere('customer_name_snapshot', 'like', $like)
                ->orWhere('primary_phone_snapshot', 'like', $like)
                ->orWhere('market_code_snapshot', 'like', $like)
                ->orWhere('currency_code_snapshot', 'like', $like)
                ->orWhereHas('resellerCompany', fn (Builder $company) => $company->where('name', 'like', $like))
                ->orWhereHas('reseller.profile', function (Builder $profile) use ($like): void {
                    $profile->where('first_name', 'like', $like)
                        ->orWhere('last_name', 'like', $like);
                })
                ->orWhereHas('supplier.company', fn (Builder $company) => $company->where('name', 'like', $like))
                ->orWhereHas('supplier.profile', function (Builder $profile) use ($like): void {
                    $profile->where('first_name', 'like', $like)
                        ->orWhere('last_name', 'like', $like);
                })
                ->orWhereHas('shipment', fn (Builder $shipment) => $shipment->where('tracking_number', 'like', $like))
                ->orWhereHas('shipment.courier', fn (Builder $courier) => $courier->where('name', 'like', $like))
                ->orWhereHas('draftCourier', fn (Builder $courier) => $courier->where('name', 'like', $like));
        });
    }

    /**
     * @return Collection<int, User>
     */
    private function partyOptions(string $column): Collection
    {
        return User::query()
            ->with(['company', 'profile'])
            ->whereIn('id', Order::query()->whereNotNull($column)->distinct()->select($column))
            ->get()
            ->sortBy(fn (User $user) => mb_strtolower(
                ($user->company?->name ?: $this->formatter->partyName($user)) ?? ''
            ))
            ->values();
    }
}

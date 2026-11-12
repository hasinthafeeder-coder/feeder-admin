<?php

namespace App\Services\Notification;

use App\Http\Requests\Notification\IndexNotificationRequest;
use Feeder\Core\Models\Notification;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Admin notification list. Publication/expiry status is derived from schedule
 * fields; recipient targeting stays on the foundation service.
 */
class AdminNotificationListService
{
    public const PER_PAGE = 15;

    public function paginate(IndexNotificationRequest $request): LengthAwarePaginator
    {
        return $this->filtered($this->filters($request))
            ->with(['creator', 'bannerFile'])
            ->withCount('recipients')
            ->orderByDesc('publish_at')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();
    }

    /**
     * @return array{search: string, type: string, audience_type: string, schedule: string}
     */
    public function filters(IndexNotificationRequest $request): array
    {
        $validated = $request->validated();

        return [
            'search' => trim((string) ($validated['search'] ?? '')),
            'type' => (string) ($validated['type'] ?? ''),
            'audience_type' => (string) ($validated['audience_type'] ?? ''),
            'schedule' => (string) ($validated['schedule'] ?? ''),
        ];
    }

    /**
     * @param  array{search: string, type: string, audience_type: string, schedule: string}  $filters
     * @return Builder<Notification>
     */
    private function filtered(array $filters): Builder
    {
        $query = Notification::query();
        $now = Carbon::now();

        if ($filters['search'] !== '') {
            $term = '%'.addcslashes($filters['search'], '%_\\').'%';
            $query->where(function (Builder $inner) use ($term): void {
                $inner->where('title', 'like', $term)
                    ->orWhere('body', 'like', $term)
                    ->orWhere('uuid', 'like', $term);
            });
        }

        if ($filters['type'] !== '') {
            $query->where('type', $filters['type']);
        }

        if ($filters['audience_type'] !== '') {
            $query->where('audience_type', $filters['audience_type']);
        }

        if ($filters['schedule'] === 'scheduled') {
            $query->where('publish_at', '>', $now);
        } elseif ($filters['schedule'] === 'active') {
            $query->currentlyVisible($now);
        } elseif ($filters['schedule'] === 'expired') {
            $query->whereNotNull('expires_at')->where('expires_at', '<=', $now);
        }

        return $query;
    }
}

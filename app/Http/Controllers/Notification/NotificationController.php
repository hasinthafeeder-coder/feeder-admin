<?php

namespace App\Http\Controllers\Notification;

use App\Http\Controllers\Controller;
use App\Http\Requests\Notification\IndexNotificationRequest;
use App\Http\Requests\Notification\StoreNotificationRequest;
use App\Http\Requests\Notification\UpdateNotificationRequest;
use App\Services\Notification\AdminNotificationListService;
use Feeder\Core\Enums\NotificationAudienceType;
use Feeder\Core\Enums\NotificationType;
use Feeder\Core\Models\Notification;
use Feeder\Core\Models\User;
use Feeder\Core\Services\Notification\NotificationPublicationService;
use Feeder\Core\Services\Notification\PublishNotificationData;
use Feeder\Core\Services\Notification\UpdateNotificationData;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class NotificationController extends Controller
{
    public function __construct(
        private readonly NotificationPublicationService $publisher,
        private readonly AdminNotificationListService $notifications,
    ) {}

    public function index(IndexNotificationRequest $request): View
    {
        return view('pages.notifications.index', [
            'notifications' => $this->notifications->paginate($request),
            'filters' => $this->notifications->filters($request),
            'types' => NotificationType::adminManagedCases(),
            'audiences' => NotificationAudienceType::adminManagedCases(),
        ]);
    }

    public function create(): View
    {
        return view('pages.notifications.create', [
            'audiences' => NotificationAudienceType::adminManagedCases(),
        ]);
    }

    public function store(StoreNotificationRequest $request): RedirectResponse
    {
        $validated = $request->validated();
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $data = new PublishNotificationData(
            type: NotificationType::ANNOUNCEMENT,
            title: $validated['title'],
            body: $validated['body'],
            audienceType: NotificationAudienceType::from($validated['audience_type']),
            publishAt: $validated['publish_at'] ?? null,
            expiresAt: $validated['expires_at'] ?? null,
        );

        $notification = $this->publisher->publishAnnouncement(
            $actor,
            $data,
            $request->file('banner'),
        );

        return redirect()
            ->route('notifications.show', $notification)
            ->with('success', 'Notification published.');
    }

    public function show(Notification $notification): View
    {
        return view('pages.notifications.show', [
            'notification' => $this->publisher->loadForDisplay($notification),
        ]);
    }

    public function edit(Notification $notification): View
    {
        return view('pages.notifications.edit', [
            'notification' => $this->publisher->loadForDisplay($notification),
        ]);
    }

    public function update(UpdateNotificationRequest $request, Notification $notification): RedirectResponse
    {
        $validated = $request->validated();
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $updated = $this->publisher->updateContent(
            $notification,
            $actor,
            new UpdateNotificationData(
                title: $validated['title'],
                body: $validated['body'],
                publishAt: $validated['publish_at'],
                expiresAt: $validated['expires_at'] ?? null,
                removeBanner: (bool) ($validated['remove_banner'] ?? false),
            ),
            $request->file('banner'),
        );

        return redirect()
            ->route('notifications.show', $updated)
            ->with('success', 'Notification updated.');
    }
}

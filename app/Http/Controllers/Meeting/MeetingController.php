<?php

namespace App\Http\Controllers\Meeting;

use App\Http\Controllers\Controller;
use App\Http\Requests\Meeting\CancelMeetingRequest;
use App\Http\Requests\Meeting\StoreMeetingExcuseRequest;
use App\Http\Requests\Meeting\StoreMeetingRequest;
use App\Http\Requests\Meeting\UpdateMeetingRequest;
use Feeder\Core\Models\Company;
use Feeder\Core\Models\ResellerMeeting;
use Feeder\Core\Models\User;
use Feeder\Core\Services\Meeting\MeetingAttendanceReportService;
use Feeder\Core\Services\Meeting\MeetingExcuseService;
use Feeder\Core\Services\Meeting\MeetingManagementService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class MeetingController extends Controller
{
    public function __construct(
        private readonly MeetingManagementService $meetings,
        private readonly MeetingAttendanceReportService $reports,
        private readonly MeetingExcuseService $excuses,
    ) {}

    public function index(Request $request): View
    {
        $meetings = ResellerMeeting::query()
            ->with(['creator'])
            ->when($request->string('status')->toString() !== '', function ($query) use ($request): void {
                $query->where('status', $request->string('status')->toString());
            })
            ->orderByDesc('scheduled_at')
            ->paginate(20)
            ->withQueryString();

        return view('pages.meetings.index', [
            'meetings' => $meetings,
            'filters' => [
                'status' => $request->string('status')->toString(),
            ],
        ]);
    }

    public function create(): View
    {
        return view('pages.meetings.create');
    }

    public function store(StoreMeetingRequest $request): RedirectResponse
    {
        $actor = $request->user();
        if (! $actor instanceof User) {
            abort(403);
        }

        $validated = $request->validated();

        $meeting = $this->meetings->create(
            actor: $actor,
            title: $validated['title'],
            scheduledAt: $validated['scheduled_at'],
            description: $validated['description'] ?? null,
            location: $validated['location'] ?? null,
            banner: $request->file('banner'),
        );

        return redirect()
            ->route('meetings.show', $meeting)
            ->with('success', 'Meeting scheduled.');
    }

    public function show(ResellerMeeting $meeting): View
    {
        $report = $this->reports->meetingReport($meeting->loadMissing(['creator', 'canceller']));

        return view('pages.meetings.show', [
            'meeting' => $meeting,
            'report' => $report,
        ]);
    }

    public function edit(ResellerMeeting $meeting): View
    {
        if ($meeting->isCancelled()) {
            abort(404);
        }

        return view('pages.meetings.edit', [
            'meeting' => $meeting->loadMissing('bannerFile'),
        ]);
    }

    public function update(UpdateMeetingRequest $request, ResellerMeeting $meeting): RedirectResponse
    {
        $actor = $request->user();
        if (! $actor instanceof User) {
            abort(403);
        }

        $validated = $request->validated();

        $updated = $this->meetings->update(
            meeting: $meeting,
            actor: $actor,
            title: $validated['title'],
            scheduledAt: $validated['scheduled_at'],
            description: $validated['description'] ?? null,
            location: $validated['location'] ?? null,
            banner: $request->file('banner'),
            removeBanner: (bool) ($validated['remove_banner'] ?? false),
        );

        return redirect()
            ->route('meetings.show', $updated)
            ->with('success', 'Meeting updated.');
    }

    public function cancel(CancelMeetingRequest $request, ResellerMeeting $meeting): RedirectResponse
    {
        $actor = $request->user();
        if (! $actor instanceof User) {
            abort(403);
        }

        $this->meetings->cancel(
            meeting: $meeting,
            actor: $actor,
            reason: $request->validated('cancel_reason'),
        );

        return redirect()
            ->route('meetings.show', $meeting)
            ->with('success', 'Meeting cancelled. It will not count as an absence.');
    }

    public function storeExcuse(StoreMeetingExcuseRequest $request, ResellerMeeting $meeting): RedirectResponse
    {
        $actor = $request->user();
        if (! $actor instanceof User) {
            abort(403);
        }

        $validated = $request->validated();
        $company = Company::query()->where('uuid', $validated['company_uuid'])->firstOrFail();

        $this->excuses->approve(
            actor: $actor,
            meeting: $meeting,
            company: $company,
            reason: $validated['reason'],
        );

        return redirect()
            ->route('meetings.show', $meeting)
            ->with('success', 'Approved excuse recorded.');
    }
}

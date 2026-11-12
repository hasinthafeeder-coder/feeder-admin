<?php

namespace App\Http\Controllers\Meeting;

use App\Http\Controllers\Controller;
use App\Http\Requests\Meeting\ManualMeetingCheckInRequest;
use App\Http\Requests\Meeting\QrMeetingCheckInRequest;
use Feeder\Core\Models\ResellerMeeting;
use Feeder\Core\Models\User;
use Feeder\Core\Services\Meeting\MeetingCheckInService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class MeetingCheckInController extends Controller
{
    public function __construct(
        private readonly MeetingCheckInService $checkIns,
    ) {}

    public function show(Request $request): View
    {
        $meetingUuid = $request->string('meeting')->toString();
        $meeting = $meetingUuid !== ''
            ? ResellerMeeting::query()->where('uuid', $meetingUuid)->first()
            : ResellerMeeting::query()
                ->where('status', 'SCHEDULED')
                ->orderBy('scheduled_at')
                ->first();

        $meetings = ResellerMeeting::query()
            ->where('status', 'SCHEDULED')
            ->orderBy('scheduled_at')
            ->get();

        return view('pages.meetings.check-in', [
            'meeting' => $meeting,
            'meetings' => $meetings,
        ]);
    }

    public function scan(QrMeetingCheckInRequest $request): RedirectResponse
    {
        $actor = $request->user();
        if (! $actor instanceof User) {
            abort(403);
        }

        $result = $this->checkIns->checkInByToken($actor, $request->validated('token'));
        $attendance = $result['attendance'];

        return redirect()
            ->route('meetings.check-in', ['meeting' => $attendance->meeting?->uuid])
            ->with(
                $result['created'] ? 'success' : 'info',
                $result['created']
                    ? 'Check-in recorded.'
                    : 'Already checked in — duplicate scan ignored.'
            );
    }

    public function manual(ManualMeetingCheckInRequest $request): RedirectResponse
    {
        $actor = $request->user();
        if (! $actor instanceof User) {
            abort(403);
        }

        $validated = $request->validated();
        $meeting = ResellerMeeting::query()
            ->where('uuid', $validated['meeting_uuid'])
            ->firstOrFail();

        $result = $this->checkIns->checkInManually(
            staff: $actor,
            meeting: $meeting,
            resellerLookup: $validated['reseller'],
        );

        return redirect()
            ->route('meetings.check-in', ['meeting' => $meeting->uuid])
            ->with(
                $result['created'] ? 'success' : 'info',
                $result['created']
                    ? 'Manual check-in recorded.'
                    : 'Already checked in — duplicate manual check-in ignored.'
            );
    }
}

<?php

namespace App\Http\Controllers\Meeting;

use App\Http\Controllers\Controller;
use Feeder\Core\Services\Meeting\MeetingAttendanceReportService;
use Illuminate\Http\Request;
use Illuminate\View\View;

class MeetingReportController extends Controller
{
    public function __construct(
        private readonly MeetingAttendanceReportService $reports,
    ) {}

    public function compliance(Request $request): View
    {
        $year = (int) ($request->integer('year') ?: now()->year);
        $summaries = $this->reports->calendarYearCompliance($year);
        $flagged = $this->reports->reviewFlaggedCompanies($year);

        return view('pages.meetings.compliance', [
            'year' => $year,
            'summaries' => $summaries,
            'flagged' => $flagged,
        ]);
    }
}

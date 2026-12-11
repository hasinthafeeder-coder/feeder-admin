<?php

namespace App\Http\Controllers\CourierTicket;

use App\Http\Controllers\Controller;
use Feeder\Core\Enums\CourierTicketIssueType;
use Feeder\Core\Enums\CourierTicketStatus;
use Feeder\Core\Models\CourierService;
use Feeder\Core\Models\CourierTicket;
use Feeder\Core\Models\CourierTicketAttachment;
use Feeder\Core\Policies\CourierTicketPolicy;
use Feeder\Core\Services\CourierTicket\CourierTicketAttachmentService;
use Feeder\Core\Services\CourierTicket\CourierTicketNotificationService;
use Feeder\Core\Services\CourierTicket\CourierTicketService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CourierTicketController extends Controller
{
    public function __construct(
        private readonly CourierTicketService $tickets,
        private readonly CourierTicketAttachmentService $attachments,
        private readonly CourierTicketNotificationService $notifications,
        private readonly CourierTicketPolicy $policy,
    ) {}

    public function index(Request $request): View
    {
        $user = $request->user();

        if (! $user->isCourierUser() && ! $this->policy->isAdminOversight($user)) {
            abort(403);
        }

        $filters = [
            'search' => (string) $request->query('search', ''),
            'status' => (string) $request->query('status', ''),
            'issue_type' => (string) $request->query('issue_type', ''),
            'date_from' => (string) $request->query('date_from', ''),
            'date_to' => (string) $request->query('date_to', ''),
            'courier_service_id' => $request->query('courier_service_id') ? (int) $request->query('courier_service_id') : null,
        ];

        $tickets = $this->tickets->paginateForActor($user, $filters);
        $assignedService = $user->isCourierUser()
            ? $user->courierAssignment?->courierService?->loadMissing('courier')
            : null;

        return view('pages.courier-tickets.index', [
            'tickets' => $tickets,
            'filters' => $filters,
            'statuses' => CourierTicketStatus::options(),
            'issueTypes' => CourierTicketIssueType::options(),
            'isCourierUser' => $user->isCourierUser(),
            'assignedService' => $assignedService,
            'courierServices' => $this->policy->isAdminOversight($user)
                ? CourierService::query()->with('courier')->orderBy('name')->get()
                : collect(),
        ]);
    }

    public function show(Request $request, CourierTicket $ticket): View
    {
        $user = $request->user();
        if (! $this->policy->view($user, $ticket)) {
            abort(403);
        }

        $ticket->load([
            'order.items',
            'order.address',
            'shipment',
            'resellerCompany',
            'courier',
            'courierService',
            'creator.profile',
            'resolvedByUser.profile',
            'initialAttachments',
            'comments.author.profile',
            'comments.attachments',
            'resolutions.proposer.profile',
            'resolutions.responder.profile',
            'statusHistories.actor.profile',
        ]);

        $this->notifications->markReadForUser($ticket, $user);

        return view('pages.courier-tickets.show', [
            'ticket' => $ticket,
            'canStartInvestigation' => $this->policy->startInvestigation($user, $ticket)
                && in_array($ticket->status, [CourierTicketStatus::OPEN, CourierTicketStatus::REOPENED], true),
            'canComment' => $this->policy->comment($user, $ticket),
            'canProposeResolution' => $this->policy->proposeResolution($user, $ticket)
                && CourierTicketStatus::canTransitionTo($ticket->status, CourierTicketStatus::AWAITING_RESELLER),
            'canAdminClose' => $this->policy->adminClose($user, $ticket),
            'maxAttachments' => $this->attachments->maxFiles(),
            'maxAttachmentSizeKb' => $this->attachments->maxFileSizeKb(),
        ]);
    }

    public function startInvestigation(Request $request, CourierTicket $ticket): RedirectResponse
    {
        $validated = $request->validate([
            'note' => ['nullable', 'string', 'max:2000'],
        ]);

        $this->tickets->startInvestigation($request->user(), $ticket, $validated['note'] ?? null);

        return redirect()
            ->route('courier-tickets.show', $ticket->uuid)
            ->with('status', 'Ticket moved to In Progress.');
    }

    public function storeComment(Request $request, CourierTicket $ticket): RedirectResponse
    {
        $validated = $request->validate([
            'body' => ['required', 'string', 'max:5000'],
            'attachments' => ['nullable', 'array', 'max:'.$this->attachments->maxFiles()],
            'attachments.*' => ['file', 'max:'.$this->attachments->maxFileSizeKb()],
        ]);

        $this->tickets->addComment(
            $request->user(),
            $ticket,
            $validated['body'],
            $request->file('attachments', []),
        );

        return redirect()
            ->route('courier-tickets.show', $ticket->uuid)
            ->with('status', 'Investigation update posted.');
    }

    public function proposeResolution(Request $request, CourierTicket $ticket): RedirectResponse
    {
        $validated = $request->validate([
            'resolution_summary' => ['required', 'string', 'max:5000'],
            'attachments' => ['nullable', 'array', 'max:'.$this->attachments->maxFiles()],
            'attachments.*' => ['file', 'max:'.$this->attachments->maxFileSizeKb()],
        ]);

        $this->tickets->proposeResolution(
            $request->user(),
            $ticket,
            $validated['resolution_summary'],
            $request->file('attachments', []),
        );

        return redirect()
            ->route('courier-tickets.show', $ticket->uuid)
            ->with('status', 'Proposed resolution submitted. Awaiting reseller confirmation.');
    }

    public function adminClose(Request $request, CourierTicket $ticket): RedirectResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:2000'],
        ]);

        $this->tickets->adminCloseTicket($request->user(), $ticket, $validated['reason']);

        return redirect()
            ->route('courier-tickets.show', $ticket->uuid)
            ->with('status', 'Ticket administratively closed.');
    }

    public function showAttachment(Request $request, CourierTicket $ticket, CourierTicketAttachment $attachment): StreamedResponse
    {
        if (! $this->policy->view($request->user(), $ticket) || (int) $attachment->ticket_id !== (int) $ticket->id) {
            abort(403);
        }

        return $this->attachments->streamResponse($attachment, $request->boolean('download'));
    }
}

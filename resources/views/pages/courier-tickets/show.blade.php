@extends('layout_main.app')

@push('styles')
    @include('partials.courier-badges-styles')
@endpush

@section('content')
    @php
        $actorName = static function ($user): string {
            if ($user === null) {
                return 'System';
            }
            $name = trim(($user->profile?->first_name ?? '').' '.($user->profile?->last_name ?? ''));

            return $name !== '' ? $name : ($user->email ?? 'User #'.$user->id);
        };
    @endphp
    <div class="main-content-container overflow-hidden">
        <div class="d-flex justify-content-between align-items-start flex-wrap gap-3 mb-3 mt-1">
            <div>
                <div class="d-flex align-items-center gap-2 mb-1">
                    <h3 class="mb-0">{{ $ticket->reference }}</h3>
                    <span class="courier-badge courier-badge-lg {{ $ticket->status->badgeClass() }}">{{ $ticket->status->label() }}</span>
                    @if ($ticket->resolved_by_admin)
                        <span class="courier-badge courier-badge-admin">Admin Closed</span>
                    @endif
                </div>
                <p class="fs-15 text-body mb-0">
                    {{ $ticket->issue_type->label() }} · Order <strong>{{ $ticket->order?->order_number }}</strong>
                    · Tracking <strong>{{ $ticket->tracking_number ?: 'N/A' }}</strong>
                </p>
            </div>
            <div class="d-flex gap-2">
                @if ($canStartInvestigation)
                    <form method="POST" action="{{ route('courier-tickets.start-investigation', $ticket->uuid) }}">
                        @csrf
                        <button type="submit" class="btn btn-info text-white">Start Investigation</button>
                    </form>
                @endif
                <a href="{{ route('courier-tickets.index') }}" class="btn btn-light border">Back to Tickets</a>
            </div>
        </div>

        @if (session('status'))
            <div class="alert alert-success alert-dismissible fade show mb-3" role="alert">
                {{ session('status') }}
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        @endif

        @if ($errors->any())
            <div class="alert alert-danger mb-3">
                <ul class="mb-0">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <div class="row g-4">
            <div class="col-12 col-lg-8">
                {{-- Original Issue --}}
                <div class="card bg-white rounded-10 border border-white mb-4">
                    <div class="p-20 border-bottom">
                        <h5 class="mb-0">Original Issue Report</h5>
                    </div>
                    <div class="p-20">
                        <p class="mb-2"><strong>Issue Type:</strong> {{ $ticket->issue_type->label() }}</p>
                        <p class="mb-3">{{ $ticket->description ?: 'No additional description provided.' }}</p>

                        @if ($ticket->initialAttachments->isNotEmpty())
                            <div class="border-top pt-3">
                                <h6 class="fs-14 mb-2">Initial Evidence Attachments</h6>
                                <div class="d-flex flex-wrap gap-2">
                                    @foreach ($ticket->initialAttachments as $attachment)
                                        <a href="{{ route('courier-tickets.attachments.show', [$ticket->uuid, $attachment->uuid]) }}"
                                            target="_blank" class="btn btn-sm btn-outline-secondary">
                                            {{ $attachment->original_name }} ({{ $attachment->formattedSize() }})
                                        </a>
                                    @endforeach
                                </div>
                            </div>
                        @endif
                    </div>
                </div>

                {{-- Resolution Attempts History --}}
                @if ($ticket->resolutions->isNotEmpty())
                    <div class="card bg-white rounded-10 border border-white mb-4">
                        <div class="p-20 border-bottom">
                            <h5 class="mb-0">Proposed Resolutions</h5>
                        </div>
                        <div class="p-20">
                            @foreach ($ticket->resolutions as $res)
                                <div class="border rounded p-3 mb-3">
                                    <div class="d-flex justify-content-between align-items-center mb-2">
                                        <strong>Attempt #{{ $res->attempt_number }} — {{ $actorName($res->proposer) }}</strong>
                                        <span class="courier-badge courier-badge-neutral">{{ $res->outcome->label() }}</span>
                                    </div>
                                    <p class="mb-2">{{ $res->summary }}</p>
                                    <div class="fs-12 text-muted">Proposed {{ $res->proposed_at?->format('M j, Y g:i A') }}</div>
                                    @if ($res->response_note)
                                        <div class="mt-2 p-2 bg-light rounded fs-13">
                                            <strong>Reseller Response:</strong> {{ $res->response_note }}
                                        </div>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    </div>
                @endif

                {{-- Conversation & Updates --}}
                <div class="card bg-white rounded-10 border border-white mb-4">
                    <div class="p-20 border-bottom">
                        <h5 class="mb-0">Investigation Updates &amp; Conversation</h5>
                    </div>
                    <div class="p-20">
                        @forelse ($ticket->comments as $comment)
                            <div class="border-bottom pb-3 mb-3">
                                <div class="d-flex justify-content-between align-items-center mb-1">
                                    <div>
                                        <strong>{{ $actorName($comment->author) }}</strong>
                                        <span class="courier-badge courier-badge-neutral ms-1">{{ $comment->author_role }}</span>
                                        <span class="courier-badge courier-badge-type ms-1">{{ $comment->comment_type->label() }}</span>
                                    </div>
                                    <small class="text-muted">{{ $comment->created_at?->format('M j, Y g:i A') }}</small>
                                </div>
                                <p class="mb-2">{{ $comment->body }}</p>
                                @if ($comment->attachments->isNotEmpty())
                                    <div class="d-flex flex-wrap gap-2">
                                        @foreach ($comment->attachments as $att)
                                            <a href="{{ route('courier-tickets.attachments.show', [$ticket->uuid, $att->uuid]) }}"
                                                target="_blank" class="btn btn-sm btn-outline-secondary">
                                                {{ $att->original_name }} ({{ $att->formattedSize() }})
                                            </a>
                                        @endforeach
                                    </div>
                                @endif
                            </div>
                        @empty
                            <p class="text-muted mb-0">No comments or investigation updates yet.</p>
                        @endforelse
                    </div>
                </div>

                {{-- Add Comment / Investigation Update --}}
                @if ($canComment)
                    <div class="card bg-white rounded-10 border border-white mb-4">
                        <div class="p-20 border-bottom">
                            <h5 class="mb-0">Add Investigation Update</h5>
                        </div>
                        <div class="p-20">
                            <form method="POST" action="{{ route('courier-tickets.comments.store', $ticket->uuid) }}" enctype="multipart/form-data">
                                @csrf
                                <div class="mb-3">
                                    <label class="label fs-14 mb-2" for="commentBody">Update / Comment <span class="text-danger">*</span></label>
                                    <textarea class="form-control" id="commentBody" name="body" rows="3" required>{{ old('body') }}</textarea>
                                </div>
                                <div class="mb-3">
                                    <label class="label fs-14 mb-2" for="commentAttachments">Supporting Evidence (optional, max {{ $maxAttachments }} files)</label>
                                    <input type="file" class="form-control" id="commentAttachments" name="attachments[]" multiple accept="image/*,.pdf">
                                </div>
                                <button type="submit" class="btn btn-primary text-white">Post Update</button>
                            </form>
                        </div>
                    </div>
                @endif

                {{-- Propose Resolution --}}
                @if ($canProposeResolution)
                    <div class="card bg-white rounded-10 border border-warning mb-4">
                        <div class="p-20 border-bottom">
                            <h5 class="mb-0">Submit Proposed Resolution</h5>
                            <small class="text-muted">Submitting a resolution moves this ticket to Awaiting Reseller confirmation.</small>
                        </div>
                        <div class="p-20">
                            <form method="POST" action="{{ route('courier-tickets.propose-resolution', $ticket->uuid) }}" enctype="multipart/form-data">
                                @csrf
                                <div class="mb-3">
                                    <label class="label fs-14 mb-2" for="resolutionSummary">Resolution Summary <span class="text-danger">*</span></label>
                                    <textarea class="form-control" id="resolutionSummary" name="resolution_summary" rows="4" required>{{ old('resolution_summary') }}</textarea>
                                </div>
                                <div class="mb-3">
                                    <label class="label fs-14 mb-2" for="resolutionAttachments">Supporting Evidence (optional)</label>
                                    <input type="file" class="form-control" id="resolutionAttachments" name="attachments[]" multiple accept="image/*,.pdf">
                                </div>
                                <button type="submit" class="btn btn-warning text-dark fw-medium">Submit Proposed Resolution</button>
                            </form>
                        </div>
                    </div>
                @endif

                {{-- Exceptional Admin Closure --}}
                @if ($canAdminClose)
                    <div class="card bg-white rounded-10 border border-danger mb-4">
                        <div class="p-20 border-bottom">
                            <h5 class="mb-0 text-danger">Administrative Closure (Exceptional)</h5>
                            <small class="text-muted">Audited administrative closure. Will not be presented as reseller-confirmed resolution.</small>
                        </div>
                        <div class="p-20">
                            <form method="POST" action="{{ route('courier-tickets.admin-close', $ticket->uuid) }}">
                                @csrf
                                <div class="mb-3">
                                    <label class="label fs-14 mb-2" for="adminCloseReason">Closure Reason <span class="text-danger">*</span></label>
                                    <textarea class="form-control" id="adminCloseReason" name="reason" rows="2" required></textarea>
                                </div>
                                <button type="submit" class="btn btn-danger text-white">Administratively Close Ticket</button>
                            </form>
                        </div>
                    </div>
                @endif
            </div>

            <div class="col-12 col-lg-4">
                {{-- Order & Shipment Details --}}
                <div class="card bg-white rounded-10 border border-white mb-4">
                    <div class="p-20 border-bottom">
                        <h5 class="mb-0">Order &amp; Shipment Details</h5>
                    </div>
                    <div class="p-20">
                        <dl class="row mb-0 fs-14">
                            <dt class="col-5 text-muted">Order #</dt>
                            <dd class="col-7 fw-medium">{{ $ticket->order?->order_number ?? '—' }}</dd>
                            <dt class="col-5 text-muted">Order Status</dt>
                            <dd class="col-7">{{ $ticket->order?->status?->label() ?? '—' }}</dd>
                            <dt class="col-5 text-muted">Tracking #</dt>
                            <dd class="col-7 fw-medium">{{ $ticket->tracking_number ?: '—' }}</dd>
                            <dt class="col-5 text-muted">Courier Service</dt>
                            <dd class="col-7">{{ $ticket->courier?->name }} — {{ $ticket->courierService?->name }}</dd>
                            <dt class="col-5 text-muted">Reseller</dt>
                            <dd class="col-7">{{ $ticket->resellerCompany?->name ?? '—' }}</dd>
                            <dt class="col-5 text-muted">Customer</dt>
                            <dd class="col-7">{{ $ticket->order?->customer_name_snapshot ?? '—' }}</dd>
                            <dt class="col-5 text-muted">Created</dt>
                            <dd class="col-7">{{ $ticket->created_at?->format('M j, Y g:i A') }}</dd>
                            @if ($ticket->resolved_at)
                                <dt class="col-5 text-muted">Resolved At</dt>
                                <dd class="col-7">{{ $ticket->resolved_at->format('M j, Y g:i A') }}</dd>
                                <dt class="col-5 text-muted">Resolved By</dt>
                                <dd class="col-7">
                                    {{ $actorName($ticket->resolvedByUser) }}
                                    @if ($ticket->resolved_by_admin)
                                        <span class="courier-badge courier-badge-admin ms-1">Admin</span>
                                    @endif
                                </dd>
                            @endif
                        </dl>
                    </div>
                </div>

                {{-- Status History --}}
                <div class="card bg-white rounded-10 border border-white mb-4">
                    <div class="p-20 border-bottom">
                        <h5 class="mb-0">Status History</h5>
                    </div>
                    <div class="p-20">
                        @foreach ($ticket->statusHistories as $history)
                            <div class="border-start border-2 ps-3 pb-3">
                                <div class="fw-medium fs-14">
                                    {{ $history->from_status ? $history->from_status->label().' → ' : '' }}{{ $history->to_status->label() }}
                                </div>
                                <div class="fs-12 text-muted">
                                    {{ $actorName($history->actor) }} ({{ $history->actor_role }}) · {{ $history->created_at?->format('M j, Y g:i A') }}
                                </div>
                                @if ($history->note)
                                    <div class="fs-13 mt-1">{{ $history->note }}</div>
                                @endif
                            </div>
                        @endforeach
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection

@php
    $page = $page ?? [];
    $result = $result ?? null;
    $pageId = $pageId ?? 'adminSettlementGenerationPage';
    $breadcrumb = $breadcrumb ?? 'Generation';
    $formId = $formId ?? 'settlementGenerationForm';
    $buttonId = $buttonId ?? 'settlementGenerationButton';
    $formAction = $formAction ?? '';
    $confirmLabel = $confirmLabel ?? 'Generate now.';
    $markets = $page['markets'] ?? [];
    $resultMarkets = is_array($result) ? ($result['markets'] ?? []) : [];
    $outcome = is_array($result) ? (string) ($result['outcome'] ?? '') : '';
    $alertClass = match ($outcome) {
        'success' => 'alert-success',
        'failed' => 'alert-danger',
        default => 'alert-warning',
    };
@endphp

<div class="main-content-container overflow-hidden" id="{{ $pageId }}">
        <div class="d-flex justify-content-between align-items-start flex-wrap gap-3 mb-2 mt-1">
            <div>
                <h3 class="mb-1">{{ $page['generation_type'] ?? 'Settlement generation' }}</h3>
                <p class="fs-15 text-body mb-0">{{ $page['invocation'] ?? '' }}</p>
            </div>
        </div>

        <nav aria-label="breadcrumb" class="mb-4">
            <ol class="breadcrumb align-items-center mb-0 lh-1">
                <li class="breadcrumb-item">
                    <a href="{{ route('dashboard') }}" class="d-flex align-items-center text-decoration-none">
                        <i class="ri-home-8-line fs-15 text-primary me-1"></i>
                        <span class="text-body fs-14 hover">Dashboard</span>
                    </a>
                </li>
                <li class="breadcrumb-item">
                    <span class="text-body fs-14">Settlements</span>
                </li>
                <li class="breadcrumb-item active" aria-current="page">
                    <span class="text-secondary">{{ $breadcrumb }}</span>
                </li>
            </ol>
        </nav>

        @if ($errors->any())
            <div class="alert alert-danger border mb-3" role="alert">
                <ul class="mb-0">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        @if (is_array($result))
            <div class="alert {{ $alertClass }} border mb-3" role="alert" id="{{ $pageId }}Result">
                <div class="fw-semibold mb-1">{{ $result['message'] ?? 'Generation finished.' }}</div>
                <div class="fs-14">
                    Success {{ (int) ($result['success_market_count'] ?? 0) }},
                    skipped {{ (int) ($result['skipped_market_count'] ?? 0) }},
                    failed {{ (int) ($result['failed_market_count'] ?? 0) }}.
                </div>
            </div>

            @if ($resultMarkets !== [])
                <div class="card bg-white rounded-10 border border-white mb-4">
                    <div class="p-20 border-bottom">
                        <h4 class="fs-18 mb-0">Generation result</h4>
                    </div>
                    <div class="default-table-area table-contact-list mx-0 p-20">
                        <div class="table-responsive">
                            <table class="table align-middle w-100">
                                <thead>
                                    <tr>
                                        <th scope="col" class="fw-medium">Market</th>
                                        <th scope="col" class="fw-medium">Period</th>
                                        <th scope="col" class="fw-medium">Status</th>
                                        <th scope="col" class="fw-medium">Detail</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($resultMarkets as $row)
                                        <tr>
                                            <td>{{ $row['market_code'] ?? '' }}</td>
                                            <td>{{ $row['period'] ?? '' }}</td>
                                            <td>{{ $row['status'] ?? '' }}</td>
                                            <td>
                                                <div>{{ $row['detail'] ?? '' }}</div>
                                                @if (($row['error_code'] ?? '') !== '' || ($row['error_message'] ?? '') !== '')
                                                    <div class="fs-13 text-danger">{{ trim(($row['error_code'] ?? '').' '.($row['error_message'] ?? '')) }}</div>
                                                @endif
                                                @foreach (array_slice($row['exceptions'] ?? [], 0, 20) as $exceptionLine)
                                                    <div class="fs-13">{{ $exceptionLine }}</div>
                                                @endforeach
                                                @if (count($row['exceptions'] ?? []) > 20)
                                                    <div class="fs-13 text-body">{{ count($row['exceptions']) - 20 }} more exceptions were omitted from this page.</div>
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            @endif
        @endif

        <div class="alert alert-light border mb-3" role="note">
            <div class="fw-semibold fs-14 mb-1">{{ $page['schedule'] ?? '' }}</div>
            <p class="fs-13 text-body mb-0">{{ $page['warning'] ?? '' }}</p>
        </div>

        <div class="card bg-white rounded-10 border border-white mb-4">
            <div class="p-20 border-bottom">
                <h4 class="fs-18 mb-0">Applicable period and eligibility</h4>
            </div>
            <div class="default-table-area table-contact-list mx-0 p-20">
                @if ($markets === [])
                    <p class="text-body mb-0">No eligible markets.</p>
                @else
                    <div class="table-responsive">
                        <table class="table align-middle w-100">
                            <thead>
                                <tr>
                                    <th scope="col" class="fw-medium">Market</th>
                                    <th scope="col" class="fw-medium">Timezone</th>
                                    <th scope="col" class="fw-medium">Period</th>
                                    <th scope="col" class="fw-medium">Existing batch</th>
                                    <th scope="col" class="fw-medium">Eligibility</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($markets as $market)
                                    <tr>
                                        <td>{{ $market['market_code'] ?? '' }}</td>
                                        <td>{{ $market['timezone'] ?? '' }}</td>
                                        <td>{{ $market['period'] ?? '' }}</td>
                                        <td>{{ $market['existing'] ?? '' }}</td>
                                        <td>
                                            <div>{{ $market['summary'] ?? '' }}</div>
                                            @if (($market['error'] ?? null) !== null && $market['error'] !== '')
                                                <div class="fs-13 text-danger">{{ $market['error'] }}</div>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>
        </div>

        <div class="card bg-white rounded-10 border border-white mb-4">
            <div class="p-20">
                <form
                    id="{{ $formId }}"
                    method="POST"
                    action="{{ $formAction }}"
                    onsubmit="const button = this.querySelector('[data-generate-now]'); if (button) { button.disabled = true; }"
                >
                    @csrf
                    <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" name="confirm_generate" value="1" id="{{ $formId }}Confirm" required>
                        <label class="form-check-label" for="{{ $formId }}Confirm">{{ $confirmLabel }}</label>
                    </div>
                    <button type="submit" class="btn btn-primary text-white" id="{{ $buttonId }}" data-generate-now>Generate Now</button>
                </form>
            </div>
        </div>
    </div>

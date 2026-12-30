<div class="dropdown select-dropdown without-border">
    <button type="button" class="dropdown-toggle bg-transparent text-secondary fs-15" data-bs-toggle="dropdown"
        aria-expanded="false" data-table-period-label>
        {{ \App\Services\Dashboard\AdminDashboardPeriod::DEFAULT->label() }}
    </button>

    <ul class="dropdown-menu dropdown-menu-end bg-white border-0 box-shadow rounded-10" data-simplebar>
        @foreach (\App\Services\Dashboard\AdminDashboardPeriod::cases() as $period)
            <li>
                <button type="button" class="dropdown-item text-secondary" data-table-period="{{ $period->value }}">
                    {{ $period->label() }}
                </button>
            </li>
        @endforeach
    </ul>
</div>

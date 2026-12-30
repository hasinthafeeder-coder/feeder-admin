@php
    $currentPage = $paginator->currentPage();
    $lastPage = $paginator->lastPage();
@endphp
<div
    class="d-flex justify-content-center justify-content-sm-between align-items-center text-center flex-wrap gap-2 showing-wrap pt-15">
    <span class="fs-15">Showing {{ $paginator->firstItem() ?? 0 }} to {{ $paginator->lastItem() ?? 0 }} of {{ number_format($paginator->total()) }} entries</span>

    @if ($lastPage > 1)
        <nav class="custom-pagination" aria-label="{{ $label }}">
            <ul class="pagination mb-0 justify-content-center">
                <li class="page-item">
                    <button type="button" class="page-link icon" aria-label="Previous"
                        data-table-page="{{ $currentPage - 1 }}" @disabled($currentPage <= 1)>
                        <i class="material-symbols-outlined">west</i>
                    </button>
                </li>
                @foreach (range(max(1, min($currentPage - 1, $lastPage - 2)), min($lastPage, max($currentPage + 1, 3))) as $page)
                    <li class="page-item">
                        <button type="button" @class(['page-link', 'active' => $page === $currentPage])
                            data-table-page="{{ $page }}" @if ($page === $currentPage) aria-current="page" @endif>{{ $page }}</button>
                    </li>
                @endforeach
                <li class="page-item">
                    <button type="button" class="page-link icon" aria-label="Next"
                        data-table-page="{{ $currentPage + 1 }}" @disabled($currentPage >= $lastPage)>
                        <i class="material-symbols-outlined">east</i>
                    </button>
                </li>
            </ul>
        </nav>
    @endif
</div>

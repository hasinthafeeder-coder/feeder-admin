@php
    use Feeder\Core\Support\PaginationWindow;

    /** @var \Illuminate\Contracts\Pagination\LengthAwarePaginator $paginator */
    $ariaLabel = $ariaLabel ?? 'Page navigation';
    $pages = PaginationWindow::compactPages($paginator->currentPage(), $paginator->lastPage());
@endphp
@if ($paginator->total() > 0)
    <div class="d-flex justify-content-between align-items-center mb-4">
        <div class="text-muted fs-14">Showing {{ $paginator->firstItem() }} to {{ $paginator->lastItem() }} of {{ $paginator->total() }} results</div>
        <nav class="custom-pagination" aria-label="{{ $ariaLabel }}">
            <ul class="pagination mb-0 justify-content-center">
                @if ($paginator->onFirstPage())
                    <li class="page-item disabled">
                        <span class="page-link icon d-flex align-items-center justify-content-center" aria-hidden="true">
                            <i class="material-symbols-outlined">west</i>
                        </span>
                    </li>
                @else
                    <li class="page-item">
                        <a class="page-link icon d-flex align-items-center justify-content-center" href="{{ $paginator->previousPageUrl() }}" aria-label="Previous page">
                            <i class="material-symbols-outlined">west</i>
                        </a>
                    </li>
                @endif

                @foreach ($pages as $page)
                    @if ($page === '...')
                        <li class="page-item disabled">
                            <span class="page-link d-flex align-items-center justify-content-center">...</span>
                        </li>
                    @elseif ($page == $paginator->currentPage())
                        <li class="page-item active" aria-current="page">
                            <span class="page-link d-flex align-items-center justify-content-center">{{ $page }}</span>
                        </li>
                    @else
                        <li class="page-item">
                            <a class="page-link d-flex align-items-center justify-content-center" href="{{ $paginator->url($page) }}">{{ $page }}</a>
                        </li>
                    @endif
                @endforeach

                @if ($paginator->hasMorePages())
                    <li class="page-item">
                        <a class="page-link icon d-flex align-items-center justify-content-center" href="{{ $paginator->nextPageUrl() }}" aria-label="Next page">
                            <i class="material-symbols-outlined">east</i>
                        </a>
                    </li>
                @else
                    <li class="page-item disabled">
                        <span class="page-link icon d-flex align-items-center justify-content-center" aria-hidden="true">
                            <i class="material-symbols-outlined">east</i>
                        </span>
                    </li>
                @endif
            </ul>
        </nav>
    </div>
@endif

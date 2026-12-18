@if ($paginator->hasPages())
    <nav aria-label="Halaman hasil" class="flex flex-wrap items-center justify-between gap-3 py-3 text-sm">
        <span>Halaman {{ $paginator->currentPage() }} dari {{ $paginator->lastPage() }}</span>
        <div class="flex flex-wrap gap-2 font-semibold text-indigo-800">
            @if ($paginator->previousPageUrl())<a rel="prev" class="portal-action portal-action-light" href="{{ $paginator->previousPageUrl() }}"><span>Sebelumnya</span></a>@endif
            @if ($paginator->nextPageUrl())<a rel="next" class="portal-action" href="{{ $paginator->nextPageUrl() }}"><span>Berikutnya</span></a>@endif
        </div>
    </nav>
@endif

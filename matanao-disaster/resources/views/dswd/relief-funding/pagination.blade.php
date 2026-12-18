@if($paginator->hasPages())
    <nav class="funding-actions funding-pagination" aria-label="Table pagination">
        @if($paginator->previousPageUrl())<a class="btn" href="{{ $paginator->previousPageUrl() }}">Previous</a>@endif
        <span>Page {{ $paginator->currentPage() }} of {{ $paginator->lastPage() }}</span>
        @if($paginator->nextPageUrl())<a class="btn" href="{{ $paginator->nextPageUrl() }}">Next</a>@endif
    </nav>
@endif

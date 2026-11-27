{{-- The bulk edit bar: what is selected on the left, what you can do with it on the
     right. It sits between the card header and the table rather than inside the
     header, because that row is already the tightest in the app — see the toolbar
     collapse and ledger filter width rules — and a mode's controls have no business
     competing with the filter for it.

     Always rendered, hidden by CSS until .ledger-card carries .bulk-mode. That is
     what makes entering the mode a class flip rather than a round trip, so the
     filter, the page and the scroll position all survive it.

     Two data attributes carry everything the module needs to talk to the server:
     the filter is *forwarded, not translated* (the same queryParams() JSON the
     export modal already uses, read back through the same LedgerFilter), and the
     total is what the escalation offer counts. --}}
<div class="ledger-bulk-bar card-body border-bottom py-2 flex-wrap align-items-center gap-2"
     data-filter-params="{{ json_encode($filter->queryParams()) }}"
     data-bulk-total="{{ $transactions->total() }}"
     role="group" aria-label="Bulk edit">

    <div class="d-flex align-items-center gap-2 toolbar-shrink">
        <span class="fw-semibold text-nowrap" data-bulk-count aria-live="polite">Nothing selected</span>

        {{-- The escalation offer, the Gmail move: ticking every row on the page is
             the moment a reader most likely means "and the rest". Only rendered as
             *text* by the module — it is absent until the page is full, because an
             offer to select 213 rows shown beside 3 ticked ones is noise. --}}
        <button type="button" class="btn btn-sm btn-link p-0 text-nowrap d-none" data-bulk-select-all></button>
        <button type="button" class="btn btn-sm btn-link p-0 text-nowrap d-none" data-bulk-clear>Clear selection</button>
    </div>

    <div class="d-flex align-items-center gap-2 ms-auto">
        <button type="button" class="btn btn-sm btn-outline-secondary" data-bulk-open="#bulkCategoryModal" disabled>Categorize</button>
        <button type="button" class="btn btn-sm btn-outline-secondary" data-bulk-open="#bulkPayeeModal" disabled>Rename</button>

        {{-- Marking cleared is reversible and takes no argument beyond which way, so
             it acts immediately from a two-item menu rather than through a modal. A
             confirm here would be friction charged for nothing. --}}
        <div class="dropdown">
            <button type="button" class="btn btn-sm btn-outline-secondary dropdown-toggle"
                    data-bs-toggle="dropdown" aria-expanded="false" data-bulk-needs-selection disabled>Mark</button>
            <ul class="dropdown-menu dropdown-menu-end">
                <li><button type="button" class="dropdown-item" data-bulk-cleared="1">Cleared</button></li>
                <li><button type="button" class="dropdown-item" data-bulk-cleared="0">Uncleared</button></li>
            </ul>
        </div>

        <button type="button" class="btn btn-sm btn-outline-danger" data-bulk-open="#bulkDeleteModal" disabled>Delete</button>
        <button type="button" class="btn btn-sm btn-primary" data-bulk-done>Done</button>
    </div>
</div>

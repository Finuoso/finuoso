<div class="modal fade" id="givingCauseModal" tabindex="-1" aria-hidden="true" data-bs-backdrop="static"
     data-store-url="{{ route('giving.causes.store') }}">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" method="post" data-modal-form id="givingCauseForm"
              action="{{ route('giving.causes.store') }}">
            @csrf
            <input type="hidden" name="_method" id="givingCauseMethod" value="POST">
            <div class="modal-header">
                <h5 class="modal-title" id="givingCauseModalTitle">Add Cause</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <label class="form-label fw-bold" for="givingCauseName">Name</label>
                <input type="text" class="form-control" id="givingCauseName" name="name" maxlength="80"
                       placeholder="e.g. Food bank" required>

                <label class="form-label fw-bold mt-3" for="givingCauseKind">Kind</label>
                <select class="form-select" id="givingCauseKind" name="kind">
                    @foreach ($kinds as $kind)
                        <option value="{{ $kind->value }}">{{ $kind->label() }}</option>
                    @endforeach
                </select>
                <div class="form-text">Only groups your causes. A gift to a person is never tax-deductible, which is why it is its own kind.</div>

                <label class="form-label fw-bold mt-3" for="givingCauseNote">Note</label>
                <input type="text" class="form-control" id="givingCauseNote" name="note" maxlength="255"
                       placeholder="Optional">
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Save</button>
            </div>
        </form>
    </div>
</div>

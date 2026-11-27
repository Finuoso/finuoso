{{--
    The "create a category without leaving the import" modal, shared by the
    ledger and tracking CSV previews.

    Must sit inside an x-data="importCategories" root (it uses that component's
    createCategory/saving/errorClass/error) but *outside* any form, since
    forms can't nest. resources/js/import-preview.js opens it from a button
    carrying data-cat-key and data-cat-name.
--}}
@props(['groups'])

<div class="modal fade" id="newCategoryModal" tabindex="-1" aria-hidden="true" data-bs-backdrop="static" x-ref="modal">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" x-ref="modalForm" x-on:submit.prevent="createCategory">
            <div class="modal-header">
                <h5 class="modal-title">New Category</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label fw-bold" for="newCatName">Name</label>
                    <input type="text" class="form-control" id="newCatName" name="name" maxlength="40" required x-ref="modalName">
                </div>
                <div class="mb-3">
                    <label class="form-label fw-bold" for="newCatGroup">Group</label>
                    <input type="text" class="form-control" id="newCatGroup" name="group_name" list="groupOptions" maxlength="40" required>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-bold" for="newCatCashFlow">Cash Flow</label>
                    <select class="form-select" id="newCatCashFlow" name="cash_flow" required>
                        <option value="">Select Cash Flow</option>
                        @foreach (App\Enums\CashFlow::cases() as $cashFlow)
                            <option value="{{ $cashFlow->value }}">{{ $cashFlow->label() }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-bold" for="newCatShowAs">Type</label>
                    <select class="form-select" id="newCatShowAs" name="show_as" required>
                        <option value="">Select Type</option>
                        @foreach (App\Enums\SpendingStyle::cases() as $showAs)
                            <option value="{{ $showAs->value }}">{{ $showAs->label() }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="alert alert-danger d-none" x-bind:class="errorClass"
                     x-text="error" role="alert"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary" x-bind:disabled="saving">Save</button>
            </div>
        </form>
    </div>
</div>

<datalist id="groupOptions">
    @foreach ($groups as $group)
        <option value="{{ $group }}">
    @endforeach
</datalist>

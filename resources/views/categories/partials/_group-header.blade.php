{{--
    Expects $groupName (string) and $groupTotal (float, default 0). Shared by
    budget/index.blade.php's initial render and CategoryController::store()/
    update()'s JSON response (only needed there when a category lands in a
    group not yet present in the client's DOM).

    The Sort / + Category buttons only display in Edit Categories mode (app.scss).
    .group-total-amount lives on the inner span, NOT the <td>: the (unrelated)
    edit amount flow writes that element's textContent, which would wipe the
    buttons if the hook sat on the cell.

    The group is identified by data-group-name and its <tbody>'s cash flow, never
    by a slug of the name: a group name is unique only within a cash flow, so an
    id or class derived from it collides between sections (an "Other" in both
    Cash In and Cash Out), and Str::slug disagrees with the page's own JS on any
    non-ASCII name anyway.
--}}
@php($amountDisplay = $amountDisplay ?? \App\Enums\BudgetAmountDisplay::Annual)
<tr class="table-secondary group-header" role="button"
    data-group-name="{{ $groupName }}">
    <th scope="row">{{ $groupName }}</th>
    {{-- Matches the category rows' optional column so the grid stays rectangular
         whichever occupant is showing; a group has no prior-year figure or note
         of its own to put in it. --}}
    <td class="detail-col"></td>
    <td class="text-end">
        <button type="button" class="btn btn-sm btn-outline-secondary sort-group-btn me-1"
                title="Sort {{ $groupName }} alphabetically">Sort</button>
        <button type="button" class="btn btn-sm btn-outline-primary add-category-btn me-2"
                title="Add category to {{ $groupName }}">+ Category</button>
        <span class="group-total-amount">
            <x-money :amount="$amountDisplay->fromStored((float) ($groupTotal ?? 0))" />
        </span>
    </td>
</tr>

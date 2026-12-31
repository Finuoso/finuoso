@extends('layouts.app')

@section('title', 'Finuoso: ' . $account->name . ' Ledger')

{{-- Full width below lg, .container's own maximums above it — see the ledger columns
     rule. A phone in landscape had 852px of screen and a 720px box, and was dropping a
     column to fit the box rather than the screen. --}}
@section('main-class', 'container-fluid container-columns')

@section('content')
{{-- Not <x-page-header>: the account switcher takes the h1's place and a balance
     sits opposite it. Matches .page-header's top margin so the ledger opens at
     the same height as every other page. --}}
<div class="d-flex flex-wrap justify-content-between align-items-end mt-3 mb-3 gap-2">
    <div>
        <div class="dropdown">
            <a class="h1 text-decoration-none dropdown-toggle" href="#" data-bs-toggle="dropdown" aria-expanded="false">
                {{ $account->name }}
            </a>
            <ul class="dropdown-menu">
                @foreach ($accounts as $other)
                    <li><a class="dropdown-item {{ $other->is($account) ? 'active' : '' }}"
                           href="{{ route('ledger.index', $other) }}">{{ $other->name }}</a></li>
                @endforeach
                <li><hr class="dropdown-divider"></li>
                <li><a class="dropdown-item" href="{{ route('accounts.index') }}">Manage Accounts</a></li>
            </ul>
        </div>
        <span class="text-muted">{{ $account->type->label() }}@if ($account->institution) · {{ $account->institution }}@endif</span>
        {{-- The category review's manual run: reclassify every uncategorized row in this
             ledger, whatever its source, and open the review on the answer. A reload
             rather than a fetch, so the review stays server-rendered; the classifier
             reads the whole history and so runs only when this is pressed. Kept off the
             toolbar row, which is measured to the pixel (the toolbar collapse rule). --}}
        @if ($awaitingCategory > 0)
            <div class="small text-muted ledger-review-line">
                {{ $awaitingCategory }} uncategorized ·
                <a href="{{ request()->fullUrlWithQuery([\App\Http\Controllers\LedgerSuggestionController::RUN => 1]) }}"
                   class="link-secondary" data-review-run>Review categories</a>
            </div>
        @endif
        @if ($feed)
            <div class="small ledger-feed {{ $feed->connection->status === \App\Enums\BankConnectionStatus::Active ? 'text-muted' : 'text-warning-emphasis' }}">
                Synced from <a href="{{ route('accounts.index') }}#bankConnections" class="link-secondary">{{ $feed->connection->label ?? $feed->name }}</a>@if ($feed->connection->last_synced_at), {{ $feed->connection->last_synced_at->diffForHumans() }}@endif
                @if ($feed->connection->status !== \App\Enums\BankConnectionStatus::Active) · {{ $feed->connection->status->label() }}@endif
                @if ($feedHeld > 0) · <a href="{{ route('bank-review.index') }}" class="link-secondary">{{ $feedHeld }} to review</a>@endif
                @if ($feedReview > 0) · <a href="{{ route('ledger.index', $account) }}?review=1" class="link-secondary">{{ $feedReview }} {{ $feedReview === 1 ? 'needs' : 'need' }} a category</a>@endif
            </div>
        @endif
    </div>
    <div class="text-end">
        <div>Balance: <strong class="{{ $account->type->balanceColorClass($currentBalance) }}"><x-money :amount="$currentBalance" /></strong></div>
        <div class="small {{ $account->type->balanceColorClass($clearedBalance) ?: 'text-muted' }}" id="clearedBalanceLine">Cleared: <span id="clearedBalance"><x-money :amount="$clearedBalance" /></span></div>
        {{-- A feed's bank disagreeing with Cleared (the drift-notice rule). Drawn hidden
             when it agrees, since ticking a row can start or settle it without a reload. --}}
        <div class="small text-warning-emphasis {{ $bankDrift === null ? 'd-none' : '' }}" id="bankDrift">
            <span id="bankDriftNote" role="status">{{ $bankDrift }}</span>
            @if ($feedHeld > 0)
                <a href="{{ route('bank-review.index') }}" class="link-secondary">Review {{ $feedHeld }} held {{ Str::plural('transaction', $feedHeld) }} first</a>
            @endif
        </div>
        <button type="button" class="btn btn-link btn-sm link-secondary p-0" data-bs-toggle="modal" data-bs-target="#bankBalanceModal">{{ $account->type === \App\Enums\AccountType::Cash ? 'Doesn’t match your cash?' : 'Doesn’t match your bank?' }}</button>
    </div>
</div>

<x-flash-errors />

{{-- What bank sync guessed for this ledger's uncategorized rows, as one banner over
     the whole ledger and a review behind it. It used to be a "Use …" button under
     each row's picker, which made exactly the rows needing attention taller than
     the rest and only ever spoke for the page on screen. It also counts what a sync
     filed *by itself* since the ledger was last reviewed, so a silent decision is
     seen at least once (the review checkpoint). --}}
@if ($suggestionGroups->isNotEmpty() || $autoFiled->isNotEmpty() || $payments->isNotEmpty())
    @php($suggestedRows = $suggestionGroups->sum('count'))
    @php($filedRows = $autoFiled->sum('count'))
    <div class="alert alert-info d-flex flex-wrap justify-content-between align-items-center gap-2 py-2" id="suggestionsBanner">
        <span>
            {{-- The clause is joined in PHP, not with an inline directive: Blade does not
                 compile a directive glued to the word before it, so one written straight
                 after "ledger" rendered as literal text. --}}
            @if ($suggestedRows > 0)
                Finuoso has a category suggestion for
                <strong>{{ $suggestedRows }} {{ Str::plural('transaction', $suggestedRows) }}</strong>
                in this ledger{{ $filedRows > 0 ? ', and filed' : '.' }}
                @if ($filedRows > 0)
                    <strong>{{ $filedRows }}</strong> automatically since you last looked.
                @endif
            @elseif ($filedRows > 0)
                Finuoso filed <strong>{{ $filedRows }} {{ Str::plural('transaction', $filedRows) }}</strong>
                in this ledger automatically since you last looked.
            @endif
            @if ($payments->isNotEmpty())
                <strong>{{ $payments->count() }} card {{ Str::plural('payment', $payments->count()) }}</strong>
                here {{ $payments->count() === 1 ? 'looks' : 'look' }} like the other side of one in another account.
            @endif
        </span>
        <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#suggestionsModal">
            {{ $suggestedRows > 0 ? 'Review '.Str::plural('suggestion', $suggestedRows) : 'Review' }}
        </button>
    </div>
@endif
{{-- A manual run draws the review even when it found nothing, so pressing the link
     always answers. --}}
@if ($suggestionGroups->isNotEmpty() || $autoFiled->isNotEmpty() || $payments->isNotEmpty() || $reviewRun)
    @include('ledger.partials._suggestions-modal')
@endif

{{-- .ledger-card is the hook bulk edit's mode class hangs on, and it is on the card
     rather than the table because the bar, the checkbox column and the row actions
     all change together — one class, one place. See the ledger bulk-edit rule. --}}
<div class="card mb-4 ledger-card" id="ledgerCard">
    <div class="card-header ledger-filter-header d-flex flex-wrap justify-content-between align-items-center gap-2">
        {{-- No title here — see the card-header rule in app.scss for why this
             header is opted back out to the default text size/weight.

             Eight controls on one row is a wall, and this row used to answer a narrow
             screen by *deleting* three of them (Import, Export and Uncleared only all
             came out below md, which left Import and Export unreachable on a phone
             rather than merely hidden). It sheds one control per breakpoint now, the
             ledger column ladder's own idea: the order and every derived class come
             from App\Support\LedgerFilterLadder. Nothing is lost at any width — a
             hidden field still posts, and #ledgerFilterModal always holds all five.
             A field that is *active* drops off the bar at every width, not just a
             narrow one — see the chip row below the toolbar.

             Which is also why the bar giving a control up early is not a loss but a
             trade: the room it frees is what keeps Import and Export on the row. --}}
        <div class="d-flex align-items-center gap-2 toolbar-shrink">
            <form method="get" action="{{ route('ledger.index', $account) }}"
                  class="align-items-center gap-2 ledger-filter {{ \App\Support\LedgerFilterLadder::barClass() }}">
                @include('ledger.partials._filter-fields', [
                    'filters' => $filters,
                    'categories' => $categories,
                    'stacked' => false,
                    'idPrefix' => 'ledgerFilterBar',
                ])
                <div class="d-flex align-items-center gap-2">
                    <button type="submit" class="btn btn-sm btn-outline-primary">Filter</button>
                    @if ($filtered)
                        <a class="btn btn-sm btn-outline-secondary" href="{{ route('ledger.index', $account) }}">Clear</a>
                    @endif
                    {{-- The way to the filters this width could not afford — and, since
                         Status is off the bar at every width, to one it never can. That
                         is why it carries no breakpoint of its own: there is no width at
                         which the modal holds nothing. Icon-only because it is the third
                         button on the row whose whole problem is width, and it sits
                         inside the form so it reads as part of it — type="button" is
                         what stops it submitting one. --}}
                    <button type="button" class="btn btn-sm btn-outline-secondary"
                            data-bs-toggle="modal" data-bs-target="#ledgerFilterModal"
                            aria-label="More filters" title="More filters"><x-icon-filter /></button>
                </div>
            </form>

            {{-- Past the last rung the bar has no fields left to draw, so the button
                 *is* the filter. Solid while one is on, so the state is legible before
                 the chip row below is read. Its class is the ladder's own complement
                 of the bar's, never a written-down breakpoint: the two drifting apart
                 leaves a band of widths with neither, and so no way to filter at all. --}}
            <button type="button" class="btn btn-sm {{ $filtered ? 'btn-primary' : 'btn-outline-primary' }} {{ \App\Support\LedgerFilterLadder::collapsedClass() }} flex-shrink-0"
                    data-bs-toggle="modal" data-bs-target="#ledgerFilterModal">Filter</button>

            @if ($filtered)
                <a class="btn btn-sm btn-outline-secondary {{ \App\Support\LedgerFilterLadder::collapsedClass() }} flex-shrink-0"
                   href="{{ route('ledger.index', $account) }}">Clear</a>
            @endif
        </div>

        {{-- Labeled "Import" / "Export", never "Import CSV": the format is the file
             picker's business. Both are declared once and rendered twice by the
             component — inline down to md, in the ⋯ menu below it.

             md rather than xl, and the number is measured rather than chosen: the
             binding width is 992–1199, where .container-columns clamps to 960 and the
             header has 902px inside it — *less* than the fluid band below it. Cutting
             the search box at the first rung is what buys these two their extra two
             tiers against the fixed-size collapsed Filter button. Below md the bar is
             a single button and nothing else competes for the row, so that is where
             Import/Export go into the menu instead.

             Export stays behind the has-rows check, which is why the array is built
             rather than written out: an empty ledger has nothing to export and must not
             name the modal at all, since the modal itself is behind the same check.

             Select is behind the same check for the same reason, and it is the
             component's third form — neither an href nor a modal, just a button this
             page's own script owns. It flips a mode rather than going anywhere, and
             collapsing into the ⋯ menu with the other two is what keeps it off the
             tightest row in the app. --}}
        <x-toolbar-actions collapse="md" :actions="array_values(array_filter([
            ['label' => 'Import', 'href' => route('import.create', $account)],
            $transactions->isNotEmpty()
                ? ['label' => 'Export', 'modal' => '#ledgerExportModal']
                : null,
            $transactions->isNotEmpty()
                ? ['label' => 'Select']
                : null,
        ]))" />

        {{-- Every active filter, at every width — not just the ones the ladder above has
             taken off the bar. `w-100` forces it onto its own line under the toolbar
             row, which is `flex-wrap: wrap` on .card-header itself, so it wraps freely
             instead of fighting the toolbar's own nowrap bar for room. Each chip's
             clear link is the current filter minus only that chip's own fields
             (App\Support\LedgerFilter::queryParamsWithout()), so clicking one drops
             that filter and keeps the rest. Changing an active filter's *value* goes
             through #ledgerFilterModal — see the ladder comment above for why its
             control is gone from the bar rather than merely relocated. --}}
        @if ($filtered)
            <div class="w-100 d-flex flex-wrap align-items-center gap-2 ledger-filter-chips">
                @foreach ($filter->chips($categories) as $chip)
                    <a class="badge rounded-pill text-bg-light border ledger-filter-chip"
                       href="{{ route('ledger.index', array_merge(['account' => $account], $filter->queryParamsWithout($chip['fields']))) }}"
                       aria-label="Clear {{ $chip['text'] }} filter">
                        {{ $chip['text'] }} <span aria-hidden="true">&times;</span>
                    </a>
                @endforeach
            </div>
        @endif
    </div>
    @unless ($transactions->isEmpty())
        @include('ledger.partials._bulk-bar')
    @endunless

    <div class="card-body p-0">
        @if ($transactions->isEmpty())
            <p class="text-muted text-center my-3">
                {{ $filtered ? 'No transactions match these filters.' : 'No transactions yet — add one or import a CSV.' }}
            </p>
        @else
            {{-- The ledger's phone problem is column *count*, not container width — nine
                 columns of which four were auto-sized text, so Payee ended up 40px wide and
                 unreadable while Memo took 200. Columns therefore come back as the width
                 arrives, cheapest-per-pixel last, and every tier fits its container:

                   <576  Date (n/j/y) · Payee · Amount · ✓ · Memo (icon) · actions (icons)
                   ≥576  + Balance
                   ≥768  + Category, and the date goes back to M j, Y
                   ≥992  Amount splits into Debit/Credit
                   ≥1200 Memo trades its icon for an inline text preview

                 Memo is no longer a restored-last text column: it's icon-width at every
                 tier, present from the smallest phone, and only swaps to inline text once
                 the viewport can afford it — see the ledger columns rule and the note
                 popover rule. --}}
            <div class="table-responsive">
                <table class="table table-sm table-hover mb-0 align-middle ledger-table">
                    <thead>
                        <tr>
                            {{-- Always in the markup, shown only in bulk mode, and
                                 deliberately carrying no `d-*-table-cell` tier class:
                                 it is not a rung of the column ladder, it is the
                                 actions column's replacement. The two trade one for
                                 one, so no width has to give anything up to it. --}}
                            <th class="bulk-col text-center">
                                <input type="checkbox" class="form-check-input" data-bulk-all autocomplete="off"
                                       aria-label="Select every transaction on this page">
                            </th>
                            <th>Date</th>
                            <th class="payee-col">Payee</th>
                            <th class="d-none d-md-table-cell">Category</th>
                            <th class="d-none d-sm-table-cell">Memo</th>
                            <th class="text-end d-lg-none">Amount</th>
                            <th class="text-end d-none d-lg-table-cell">Debit</th>
                            <th class="text-end d-none d-lg-table-cell">Credit</th>
                            <th class="text-center d-none d-sm-table-cell" title="Cleared">✓</th>
                            @unless ($filtered)
                                {{-- The last column to go, and only in portrait: the page header
                                     already carries this account's balance and cleared balance in
                                     type twice this size, so the running figure is the one thing
                                     here that is duplicated rather than lost. Keeping it would
                                     push Edit/Delete off the screen entirely. --}}
                                <th class="text-end d-none d-sm-table-cell">Balance</th>
                            @endunless
                            <th class="row-actions"></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($transactions as $transaction)
                            @php($amount = (float) $transaction->amount)
                            {{-- One optional category per transfer, on whichever side
                                 TransferService put it. This side draws it, or the offer to
                                 add one, or nothing when the other side holds it. --}}
                            @php($peerCategory = $transaction->category ? null : $transaction->transferPeer?->category)
                            <tr id="txn-{{ $transaction->id }}">
                                <td class="bulk-col text-center">
                                    <input type="checkbox" class="form-check-input" data-bulk-check autocomplete="off"
                                           value="{{ $transaction->id }}"
                                           aria-label="Select {{ $transaction->payee }}">
                                </td>
                                {{-- "Jan 3, 2026" is eleven characters for a column nobody
                                     reads twice. The numeric form keeps the year — a filter
                                     can span years, so dropping it would make two rows
                                     indistinguishable — in six. --}}
                                <td class="text-nowrap">
                                    <span class="d-none d-md-inline">{{ $transaction->date->format('M j, Y') }}</span>
                                    <span class="d-md-none">{{ $transaction->date->format('n/j/y') }}</span>
                                </td>
                                <td class="payee-col">
                                    {{-- A transfer's payee links to its other side, and a small muted
                                         icon is all that says it is one. The payee is only a name:
                                         a bank writes its own and a reader may change it. So the
                                         link's title says which account the money went to or came
                                         from, always by the name that account has now, after the
                                         payee in full, since the line may be trimmed. The leading
                                         "Transfer " of a generated name is dropped, since the icon
                                         says it; the stored payee keeps it for the fingerprint, CSV
                                         and the edit dialog. --}}
                                    @if ($transaction->isTransfer() && $transaction->transferPeer)
                                        <a href="{{ route('ledger.index', ['account' => $transaction->transferPeer->account, 'highlight' => $transaction->transferPeer->id]) }}#txn-{{ $transaction->transferPeer->id }}"
                                           class="ledger-clip link-body-emphasis text-decoration-none"
                                           title="{{ $transaction->payee === $transaction->transferLabel() ? $transaction->payee : $transaction->payee.' ('.$transaction->transferLabel().')' }}">
                                            <span class="text-muted" aria-hidden="true">&#8646;</span> {{ preg_replace('/^Transfer (?=to |from )/', '', $transaction->payee) }}
                                        </a>
                                    @else
                                        <span class="ledger-clip" title="{{ $transaction->payee }}">{{ $transaction->payee }}</span>
                                    @endif
                                    {{-- Below md the Category column is gone, and its fact comes
                                         back here rather than off the screen (the ledger columns
                                         rule): one small line under the payee, inside a column
                                         that stays, so no rung of the ladder moves. A tap opens
                                         the bulk category dialog for this one row (ledger-bulk.js),
                                         and a split opens the split editor as the cell's own
                                         summary link does. A transfer's opens its own Edit, and one
                                         whose other side holds the category gets only its memo. --}}
                                    {{-- Below sm Memo's column goes too, and a note that exists
                                         rides on the end of this line as the same popover icon
                                         (it opens on the text, and Edit there is the row's own
                                         Edit). Adding a note on a phone is the Edit dialog's memo
                                         field. --}}
                                    @php($hasCategoryLine = $peerCategory === null)
                                    @if ($hasCategoryLine || filled($transaction->memo))
                                        <div @class(['ledger-subline', 'd-md-none', 'd-sm-none' => ! $hasCategoryLine])>
                                            @if ($hasCategoryLine && $transaction->splits->isNotEmpty())
                                                <a href="#" class="ledger-subline-link split-summary-sub"
                                                   data-id="{{ $transaction->id }}"
                                                   aria-label="Splits for {{ $transaction->payee }}">Split &middot; {{ $transaction->splits->count() }} categories</a>
                                            @elseif ($hasCategoryLine && $transaction->isTransfer())
                                                <button type="button" class="ledger-subline-link" data-transfer-category="{{ $transaction->id }}"
                                                        title="{{ $transaction->category?->name }}"
                                                        aria-label="{{ $transaction->category ? 'Change' : 'Add' }} category for {{ $transaction->payee }}">{{ $transaction->category?->name ?? 'Add category' }}</button>
                                            @elseif ($hasCategoryLine)
                                                <button type="button" @class(['ledger-subline-link', 'text-warning-emphasis' => ! $transaction->category])
                                                        data-subline-category="{{ $transaction->id }}"
                                                        data-category="{{ $transaction->category_id }}"
                                                        data-payee="{{ $transaction->payee }}"
                                                        title="{{ $transaction->category?->name }}"
                                                        aria-label="Change category for {{ $transaction->payee }}">{{ $transaction->category?->name ?? 'Uncategorized' }}</button>
                                            @endif
                                            @if (filled($transaction->memo))
                                                <button type="button" class="cell-icon-btn ledger-subline-memo has-note d-sm-none" data-note-popover
                                                        data-note="{{ $transaction->memo }}"
                                                        data-note-edit="#txn-{{ $transaction->id }} button[data-mode=edit]"
                                                        aria-expanded="false"
                                                        aria-label="Show memo for {{ $transaction->payee }}"
                                                ><x-icon-notepad width="13" height="13" /></button>
                                            @endif
                                        </div>
                                    @endif
                                </td>
                                <td class="d-none d-md-table-cell">
                                    @if ($peerCategory)
                                        <span class="text-muted" title="{{ $peerCategory->name }}, in {{ $transaction->transferPeer->account->name }}">—</span>
                                    @elseif ($transaction->isTransfer())
                                        {{-- Not a picker: most transfers need no category, and an empty
                                             select on every one read as a job left undone. --}}
                                        <button type="button" data-transfer-category="{{ $transaction->id }}"
                                                title="{{ $transaction->category?->name }}"
                                                @class(['ledger-clip btn btn-link btn-sm p-0 text-start text-decoration-none', $transaction->category ? 'link-body-emphasis' : 'link-secondary'])
                                                aria-label="{{ $transaction->category ? 'Change' : 'Add' }} category for {{ $transaction->payee }}">{{ $transaction->category?->name ?? 'Add category' }}</button>
                                    @elseif ($transaction->splits->isNotEmpty())
                                        {{-- The transaction's own category_id is left untouched by
                                             splitting (see TransactionController), but it stops
                                             being the operative fact the moment split rows exist, so
                                             the picker is replaced rather than shown alongside it.
                                             Still a link (not a select option) once split, since
                                             there's no "un-split" category to fall back to selecting
                                             — opening the edit modal in split mode is the only
                                             action here. A link
                                             rather than a bordered button so the cell's space goes to
                                             describing the split's contents instead of to button
                                             chrome; see .split-summary in app.scss for why it's
                                             capped at 2 lines rather than left free to grow the row. --}}
                                        <a href="#" class="link-body-emphasis split-summary"
                                           data-id="{{ $transaction->id }}"
                                           title="{{ $transaction->splitSummarySentence() }}"
                                           aria-label="Splits for {{ $transaction->payee }}"
                                        >@if ($transaction->splits->count() === 2)<span class="split-summary-lines">@foreach ($transaction->splits as $split)<span class="split-summary-line">{{ $split->category->name ?? 'Uncategorized' }} &middot; <x-money :amount="$split->amount" /></span>@endforeach</span>@else<span class="split-summary-sentence">{{ $transaction->splitSummarySentence() }}</span>@endif</a>
                                    @else
                                        {{-- "— Split —" lives as the last option in the picker itself
                                             rather than a second control beside it, so a row that is
                                             not split shows one control instead of two. Selecting it
                                             opens the edit modal in split mode and the select
                                             immediately reverts to whatever it showed before — see
                                             wireCategorySelect()'s sentinel handling below.
                                             autocomplete="off" (here, on the cleared toggle and on
                                             both bulk checkboxes) stops the browser restoring the
                                             control's old value on a reload — every write on this
                                             page that is not a modal form repaints by reloading, so
                                             without it a bulk recategorize came back showing the
                                             category it had just replaced. --}}
                                        <select data-category-picker class="form-select form-select-sm category-select" data-id="{{ $transaction->id }}"
                                                autocomplete="off"
                                                aria-label="Category for {{ $transaction->payee }}">
                                            <x-category-options :categories="$categories" :selected="$transaction->category_id"
                                                               placeholder="— Uncategorized —" />
                                            <option value="__split__">— Split —</option>
                                        </select>
                                    @endif
                                </td>
                                <td class="memo-cell d-none d-sm-table-cell">
                                    <button type="button" data-note-popover
                                            @class(['cell-icon-btn', 'note-btn', 'd-xl-none', 'has-note' => filled($transaction->memo)])
                                            data-note="{{ $transaction->memo }}"
                                            data-id="{{ $transaction->id }}"
                                            aria-expanded="false"
                                            aria-label="{{ filled($transaction->memo) ? 'Show memo for '.$transaction->payee : 'Add a memo to '.$transaction->payee }}"
                                    ><x-icon-notepad width="16" height="16" /></button>
                                    {{-- An empty memo would collapse to a zero-width, unclickable span —
                                         the "Add a memo" placeholder is what keeps the row reachable at
                                         xl+, where the icon (the only other way in) is hidden. It only
                                         shows on hover/focus though, same discovery pattern as the icon's
                                         own hover-only "add a note" affordance below xl — see .memo-empty
                                         in app.scss. --}}
                                    <span @class(['memo-preview', 'd-none', 'd-xl-inline-block', 'text-muted fst-italic memo-empty' => blank($transaction->memo)])
                                          role="button" tabindex="0"
                                          data-id="{{ $transaction->id }}"
                                          title="{{ $transaction->memo }}"
                                          aria-label="{{ filled($transaction->memo) ? 'Edit memo for '.$transaction->payee : 'Add a memo to '.$transaction->payee }}"
                                    >{{ filled($transaction->memo) ? $transaction->memo : 'Add memo' }}</span>
                                </td>
                                {{-- Below lg the two sides are one signed column. Two money columns
                                     for a value that is only ever in one of them is ~75px spent on
                                     a cell that is empty in every row; sign and color carry what
                                     the two headings carried. Drawn at lg rather than sm because
                                     768–991px is the band where `.container` caps at 720 — the
                                     columns have to give there even though the viewport has not. --}}
                                <td class="text-end text-nowrap d-lg-none {{ $amount < 0 ? '' : 'text-success' }}">
                                    @if ($amount < 0)&minus;@endif<x-money :amount="abs($amount)" />
                                </td>
                                <td class="text-end text-nowrap d-none d-lg-table-cell">@if ($amount < 0)<x-money :amount="-$amount" />@endif</td>
                                <td class="text-end text-nowrap d-none d-lg-table-cell">@if ($amount >= 0)<x-money :amount="$amount" />@endif</td>
                                <td class="text-center d-none d-sm-table-cell">
                                    <input type="checkbox" class="form-check-input cleared-toggle" autocomplete="off"
                                           data-id="{{ $transaction->id }}"
                                           @checked($transaction->status === \App\Enums\TransactionStatus::Cleared)
                                           aria-label="Cleared">
                                </td>
                                @unless ($filtered)
                                    <td class="text-end text-nowrap d-none d-sm-table-cell {{ $account->type->balanceColorClass($balances[$transaction->id] ?? 0) }}">
                                        <x-money :amount="$balances[$transaction->id] ?? 0" />
                                    </td>
                                @endunless
                                <td class="text-end text-nowrap row-actions">
                                    <button type="button" class="btn btn-sm btn-outline-primary"
                                            data-bs-toggle="modal" data-bs-target="#transactionModal"
                                            data-mode="edit"
                                            data-id="{{ $transaction->id }}"
                                            data-date="{{ $transaction->date->toDateString() }}"
                                            data-payee="{{ $transaction->payee }}"
                                            data-memo="{{ $transaction->memo }}"
                                            data-amount="{{ number_format(abs($amount), 2, '.', '') }}"
                                            data-direction="{{ $amount < 0 ? 'outflow' : 'inflow' }}"
                                            data-category="{{ $transaction->category_id ?? $peerCategory?->id }}"
                                            data-transfer="{{ $transaction->isTransfer() ? '1' : '' }}"
                                            data-transfer-account="{{ $transaction->transferPeer?->account_id }}"
                                            {{-- What ledger-transfers.js locks: the amount when either side is
                                                 a bank's or a file's, the other account when that side is. --}}
                                            @if ($transaction->isTransfer())
                                                data-transfer-kind="{{ $transaction->transferPeer?->account?->type->transferKind() }}"
                                                data-transfer-name="{{ $transaction->transferPeer?->account?->name }}"
                                                data-transfer-locked="{{ \App\Services\TransferService::hasBankRecord($transaction) ? '1' : '' }}"
                                                data-transfer-account-locked="{{ $transaction->transferPeer?->isBankRecord() ? '1' : '' }}"
                                            @endif
                                            {{-- The edit dialog's payee-rule section (ledger-rules.js): the
                                                 pattern a new rule starts from, and the rule that already
                                                 matches this row, if any (LedgerController::rowRules()). --}}
                                            @unless ($transaction->isTransfer())
                                                data-rule-proposal="{{ \App\Support\RulePattern::forPayee((string) $transaction->payee) }}"
                                            @endunless
                                            @isset ($rowRules[$transaction->id])
                                                data-rule-id="{{ $rowRules[$transaction->id]->id }}"
                                                data-rule-pattern="{{ $rowRules[$transaction->id]->pattern }}"
                                                data-rule-field="{{ $rowRules[$transaction->id]->match_field->value }}"
                                                data-rule-category="{{ $rowRules[$transaction->id]->category_id }}"
                                                data-rule-category-name="{{ $rowRules[$transaction->id]->category?->name }}"
                                            @endisset
                                            {{-- The rows the modal's split editor opens with
                                                 (ledger-splits.js); an empty list opens the plain
                                                 picker. Never rewritten in place: every split change
                                                 is a save of the modal's form, which reloads. --}}
                                            data-paycheck="{{ $answeredBy[$transaction->id] ?? '' }}"
                                            data-splits="{{ $transaction->splits->map(fn ($split) => ['id' => $split->id, 'category_id' => $split->category_id, 'amount' => \App\Support\Money::plain($split->amount)])->values()->toJson() }}"
                                            aria-label="Edit {{ $transaction->payee }}" title="Edit"
                                    ><span class="d-none d-md-inline">Edit</span><x-icon-pencil class="d-md-none" /></button>
                                    <form class="d-inline" method="post" action="{{ route('transactions.destroy', $transaction) }}"
                                          data-confirm="{{ match (true) {
                                              ! $transaction->isTransfer() => 'Delete this transaction?',
                                              \App\Services\TransferService::hasBankRecord($transaction) => 'Delete this side of the transfer? The one in '.$transaction->transferPeer?->account?->name.' stays, as an ordinary transaction.',
                                              default => 'Delete this transfer? Both sides will be removed.',
                                          } }}">
                                        @csrf @method('DELETE')
                                        {{-- Two labeled buttons are ~110px of a 369px screen. Icons keep
                                             both actions on the row rather than hiding Delete, which has
                                             nowhere else to live — the edit modal has no delete. --}}
                                        <button type="submit" class="btn btn-sm btn-outline-danger"
                                                aria-label="Delete {{ $transaction->payee }}" title="Delete"
                                        ><span class="d-none d-md-inline">Delete</span><x-icon-trash class="d-md-none" /></button>
                                    </form>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                    {{-- Where the balances above start (LedgerController::openingLine()),
                         on the last page of an unfiltered ledger. Not a transaction, so
                         nothing here can be ticked, edited or counted. Its cells carry the
                         same tier classes as the rows' (the ledger columns rule); below sm,
                         where Balance has gone, the figure sits in Amount. --}}
                    @if ($opening !== null)
                        <tfoot>
                            <tr data-opening-balance>
                                <td class="bulk-col"></td>
                                <td class="text-nowrap">
                                    @if ($opening['date'])
                                        <span class="d-none d-md-inline">{{ $opening['date']->format('M j, Y') }}</span>
                                        <span class="d-md-none">{{ $opening['date']->format('n/j/y') }}</span>
                                    @endif
                                </td>
                                <td class="payee-col">Opening balance</td>
                                <td class="d-none d-md-table-cell"></td>
                                <td class="d-none d-sm-table-cell"></td>
                                <td class="text-end text-nowrap d-lg-none"><span class="d-sm-none"><x-money :amount="$opening['amount']" /></span></td>
                                <td class="d-none d-lg-table-cell"></td>
                                <td class="d-none d-lg-table-cell"></td>
                                <td class="d-none d-sm-table-cell"></td>
                                <td class="text-end text-nowrap d-none d-sm-table-cell {{ $account->type->balanceColorClass($opening['amount']) }}">
                                    <x-money :amount="$opening['amount']" />
                                </td>
                                <td class="row-actions"></td>
                            </tr>
                        </tfoot>
                    @endif
                </table>
            </div>
        @endif
    </div>
    {{-- Add Transaction sits at the *foot* of the ledger: rows read newest-first down
         the page, so the end of the list is where you are when you decide to add one,
         and the filter bar above gets its whole row back. `links()` renders nothing on
         a single page, so the empty div just leaves the button at the right edge. --}}
    <div class="card-footer d-flex flex-wrap justify-content-between align-items-center gap-2">
        <div>{{ $transactions->links() }}</div>
        <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#transactionModal" data-mode="new">Add Transaction</button>
        @if ($recording)
            <button type="button" class="d-none" id="recordBillPayment" data-bs-toggle="modal" data-bs-target="#transactionModal" data-mode="new"
                    data-bill="{{ $recording['bill'] }}" data-payee="{{ $recording['payee'] }}" data-amount="{{ $recording['amount'] }}"
                    data-date="{{ $recording['date'] }}" data-category="{{ $recording['category'] }}">Record payment</button>
        @endif
    </div>
</div>

{{-- The filter bar below xl. Ids are prefixed per the page-module rule, and the
     fields come from the same partial the bar does so the two can never disagree
     about what the filters are.

     Deliberately **not** data-modal-form. That attribute is for a POST whose redirect
     comes back as JSON so the dialog can stay open on a rejection; this is a GET form
     whose whole job is to navigate, and the browser's own submit does it. The page's
     other two exemptions are file downloads, so a reader looking for that reason here
     would not find it — this is a different one.

     Nothing releases the scroll lock before it submits, and nothing should: the
     navigation is to a new URL and lands at the top whatever scroll position was
     filed away, and modal-scroll-lock.js's pagehide backstop clears the lock anyway. --}}
<div class="modal fade" id="ledgerFilterModal" tabindex="-1" aria-hidden="true" aria-labelledby="ledgerFilterModalLabel">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" method="get" action="{{ route('ledger.index', $account) }}">
            <div class="modal-header">
                <h5 class="modal-title" id="ledgerFilterModalLabel">Filter transactions</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                @include('ledger.partials._filter-fields', [
                    'filters' => $filters,
                    'categories' => $categories,
                    'stacked' => true,
                    'idPrefix' => 'ledgerFilterDialog',
                ])
            </div>
            <div class="modal-footer">
                @if ($filtered)
                    <a class="btn btn-outline-secondary me-auto" href="{{ route('ledger.index', $account) }}">Clear</a>
                @endif
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Filter</button>
            </div>
        </form>
    </div>
</div>


@include('ledger.partials._bank-balance-modal')

{{-- Transaction create/edit modal --}}
<div class="modal fade" id="transactionModal" tabindex="-1" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" method="post" data-modal-form id="transactionForm" action="{{ route('transactions.store', $account) }}">
            @csrf
            <input type="hidden" name="_method" id="transactionMethod" value="POST">
            {{-- The bill this payment was opened for, from Record payment. --}}
            <input type="hidden" name="bill_id" id="txnBill">
            <div class="modal-header">
                <h5 class="modal-title" id="transactionModalTitle">Add Transaction</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="row g-2 mb-3">
                    <div class="col-5">
                        <label class="form-label fw-bold" for="txnDate">Date</label>
                        <input type="date" class="form-control" id="txnDate" name="date" required>
                    </div>
                    <div class="col-7">
                        <label class="form-label fw-bold" for="txnAmount">Amount</label>
                        <div class="input-group">
                            <select class="form-select flex-grow-0 w-auto" id="txnDirection" name="direction" aria-label="Direction">
                                <option value="outflow">{{ $account->type->outflowLabel() }}</option>
                                <option value="inflow">{{ $account->type->inflowLabel() }}</option>
                            </select>
                            <span class="input-group-text">$</span>
                            <input type="text" inputmode="decimal" class="form-control money-input" id="txnAmount" name="amount" required>
                        </div>
                        <div class="form-text d-none" id="txnAmountLocked">From your bank or a file. Unlink to change it.</div>
                    </div>
                </div>
                {{-- The transfer half of this dialog is ledger-transfers.js's: which fields show,
                     and what is locked because a bank or a file stated it. --}}
                <div class="form-check mb-3" id="txnIsTransferField">
                    <input class="form-check-input" type="checkbox" id="txnIsTransfer" name="is_transfer" value="1">
                    <label class="form-check-label" for="txnIsTransfer">Transfer between accounts</label>
                </div>
                <div class="mb-3" id="txnPayeeField">
                    <label class="form-label fw-bold" for="txnPayee">Payee</label>
                    <input type="text" class="form-control" id="txnPayee" name="payee" maxlength="120" required>
                </div>
                <div class="mb-3 d-none" id="txnTransferAccountField">
                    <label class="form-label fw-bold" for="txnTransferAccount">Other account</label>
                    <select class="form-select" id="txnTransferAccount" name="transfer_account_id">
                        @foreach ($accounts as $other)
                            @continue($other->is($account))
                            <option value="{{ $other->id }}" data-kind="{{ $other->type->transferKind() }}">{{ $other->name }}</option>
                        @endforeach
                    </select>
                    <div class="form-text d-none" id="txnTransferAccountLocked">That side came from a bank or a file, so it stays in its account.</div>
                    <div class="form-text" id="txnTransferAccountHint">With {{ $account->type->outflowLabel() }} the money moves to this account; with {{ $account->type->inflowLabel() }} it comes from it.</div>
                </div>
                {{-- Two renderings of one slot — the picker, or the split editor — swapped by
                     ledger-splits.js. The picker's wrapper is what hides: #txnCategory itself
                     must stay in the document, because the split rows and ledger-bulk.js's
                     seedCategoryPicker clone its innerHTML rather than render a picker of their
                     own — another x-category-options render on this page is another copy of
                     every grouped label, which CategoryOptionsTest counts exactly. It is
                     disabled in split mode so nothing is posted: the stored category_id is
                     dormant while split rows exist. split_mode is always posted as 0 or 1; see
                     TransactionController::splitMode() for why its absence means something
                     else. --}}
                <input type="hidden" name="split_mode" id="txnSplitMode" value="0">
                <div class="mb-3" id="txnCategoryField">
                    {{-- A transfer without a category shows the link alone (ledger-transfers.js):
                         most need none, and nobody should have to answer a picker to save one. --}}
                    <button type="button" class="btn btn-link btn-sm p-0 d-none" id="txnAddCategory">Add category</button>
                    <div id="txnCategoryBody">
                        <label class="form-label fw-bold" for="txnCategory">Category</label>
                        <div class="input-group">
                            <select data-category-picker class="form-select" id="txnCategory" name="category_id">
                                <x-category-options :categories="$categories" placeholder="— Uncategorized —" />
                            </select>
                            <button type="button" class="btn btn-outline-secondary" id="txnSplitBtn">Split</button>
                        </div>
                        {{-- Worded by ledger-transfers.js, which knows the other account and the pick. --}}
                        <div class="form-text d-none" id="txnCategoryNote"
                             data-this-kind="{{ $account->type->transferKind() }}"
                             data-expense-categories="{{ $categories->where('cash_flow', \App\Enums\CashFlow::Expense)->pluck('id')->values()->toJson() }}"
                             data-income-categories="{{ $categories->where('cash_flow', \App\Enums\CashFlow::Income)->pluck('id')->values()->toJson() }}"></div>
                    </div>
                </div>
                {{-- The split editor. Its rows are fields of this form and post with it, so
                     Save writes the transaction and its split together and Cancel writes
                     neither — which is what let it move in here from a modal of its own (that
                     one committed on its own Save). The amount is a fixed bank fact: rows
                     allocate into it, and going past it is refused on Save rather than
                     absorbed. See the split editor rule in docs/frontend-rules.md. --}}
                <div class="mb-3 d-none" id="txnSplitField"
                     data-payroll-categories="{{ $categories->whereNotNull('payroll_part')->pluck('id')->values()->toJson() }}">
                    <div class="d-flex justify-content-between align-items-baseline">
                        <span class="form-label fw-bold">Category split</span>
                        <button type="button" class="btn btn-link btn-sm p-0" id="txnRemoveSplitBtn">Remove split</button>
                    </div>
                    <div class="border rounded p-2">
                        <div class="d-flex justify-content-between small text-muted">
                            <span>Transaction total</span>
                            <span id="txnSplitTarget">$0.00</span>
                        </div>
                        <div class="d-flex justify-content-between small text-muted d-none" id="txnSplitTakenRow">
                            <span>Taken out before it reached you</span>
                            <span id="txnSplitTaken">$0.00</span>
                        </div>
                        <div class="d-flex justify-content-between small fw-bold">
                            <span>Allocated</span>
                            <span id="txnSplitAllocated">$0.00</span>
                        </div>
                        <div class="d-flex justify-content-between small border-bottom pb-1">
                            <span class="text-muted" id="txnSplitUnallocatedLabel">Unallocated</span>
                            <span class="text-muted" id="txnSplitUnallocated">$0.00</span>
                        </div>
                        <div id="txnSplitList"></div>
                        <div class="d-flex flex-wrap gap-2 mt-2">
                            <button type="button" class="btn btn-sm btn-outline-primary" id="txnAddSplitBtn">+ Add split</button>
                            <button type="button" class="btn btn-sm btn-outline-primary d-none" id="txnAddDeductionBtn">+ Add deduction</button>
                            {{-- A deposit's only. A liability takes payments and refunds, never pay. --}}
                            @unless ($account->type->isLiability())
                                @foreach ($paychecks as $paycheck)
                                    <button type="button" class="btn btn-sm btn-outline-secondary d-none" data-use-paycheck="{{ $paycheck->id }}"
                                            data-lines="{{ $paycheck->lines->map(fn ($line) => ['category_id' => $line->category_id, 'amount' => \App\Support\Money::plain($line->amount)])->values()->toJson() }}"
                                    >{{ $paychecks->count() === 1 ? 'Use my paycheck' : 'Use '.$paycheck->name }}</button>
                                @endforeach
                                <button type="button" class="btn btn-sm btn-outline-secondary d-none" id="txnPaycheckBtn">Break down paycheck</button>
                            @endunless
                        </div>
                        <div class="form-text d-none" id="txnPaycheckHint">Enter what was taken out. Gross pay is worked out from the deposit.</div>
                        @unless ($account->type->isLiability())
                            @include('ledger.partials._paycheck-save')
                        @endunless
                    </div>
                </div>
                {{-- A payee rule from this row (the ledger-rule rule in
                     docs/csv-import-rules.md). One control with two modes, chosen by
                     the row: no rule matches it, so "Always file payees like this"
                     adds one; a rule does, so the line names it and Edit rule opens
                     that one, since a new rule goes last and could never beat it.
                     Its fields post with this form, so Save writes the row and the
                     rule together and Cancel writes neither — the split editor rule's
                     reason for living in here rather than in a dialog of its own.
                     Edit only, and never on a transfer leg or in split mode, where a
                     rule files nothing; ledger-rules.js shows and hides it. --}}
                <div class="mb-3 d-none" id="txnRuleField">
                    <div class="small text-body-secondary d-none" data-rule-holder>
                        <span data-rule-holder-text></span>
                        <button type="button" class="btn btn-link btn-sm p-0 align-baseline" data-rule-edit>Edit rule</button>
                    </div>
                    <button type="button" class="btn btn-link btn-sm p-0" data-rule-add>Always file payees like this&hellip;</button>
                    <div class="border rounded p-2 mt-1 d-none" data-rule-editor>
                        <input type="hidden" name="rule[open]" value="0" data-rule-open>
                        <input type="hidden" name="rule[id]" value="" data-rule-id>
                        <div class="d-flex justify-content-between align-items-baseline">
                            <span class="fw-bold" data-rule-editor-title>New payee rule</span>
                            <button type="button" class="btn btn-link btn-sm p-0" data-rule-cancel>Leave out</button>
                        </div>
                        <p class="small text-body-secondary mb-2" data-rule-intro></p>
                        @include('ledger.partials._rule-fields', ['prefix' => 'txnRule', 'named' => true])
                    </div>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-bold" for="txnMemo">Memo
                        <span class="text-muted fw-normal">(optional)</span></label>
                    <input type="text" class="form-control" id="txnMemo" name="memo" maxlength="255">
                </div>
                {{-- Two hand-entered sides only. The hidden 0 is what makes an untick a
                     decision: absent means yes (TransferService::update()). --}}
                <div class="form-check d-none" id="txnChangePeerField">
                    <input type="hidden" name="change_peer" value="0">
                    <input class="form-check-input" type="checkbox" id="txnChangePeer" name="change_peer" value="1" checked>
                    <label class="form-check-label" for="txnChangePeer">Change the date and memo on the other side too</label>
                </div>
            </div>
            <div class="modal-footer">
                <button type="submit" class="btn btn-outline-secondary me-auto d-none" id="txnUnlinkBtn" form="txnUnlinkForm">Unlink</button>
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Save</button>
            </div>
        </form>
    </div>
</div>

{{-- Unlink's own form, since the dialog is one already; ledger-transfers.js points it at the
     row. The button sits in the dialog's footer and names this by id. --}}
<form method="post" id="txnUnlinkForm" action="" class="d-none"
      data-confirm="Unlink this transfer? Both transactions stay, as two ordinary ones.">
    @csrf
</form>

{{-- Memo popup (transactions.memo), opened from the icon/preview on a ledger row.
     Autosaves like the budget planner's note popup — see the note popover rule —
     rather than posting through the full Edit Transaction form. --}}
<div class="modal fade" id="memoModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="memoModalTitle">Memo</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <label class="form-label" for="memoText">Memo</label>
                <textarea class="form-control" id="memoText" rows="3" maxlength="255"></textarea>
                <div class="alert alert-danger d-none mt-3" id="memoError" role="alert"></div>
            </div>
            <div class="modal-footer justify-content-between">
                <button type="button" class="btn btn-outline-danger invisible" id="clearMemoBtn">Clear memo</button>
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Done</button>
            </div>
        </div>
    </div>
</div>

@if ($transactions->isNotEmpty())
{{-- The Export modal. Deliberately NOT a data-modal-form and not on
     ModalFormTest's roster: that contract posts with Accept: application/json
     and expects a redirect back, and a file download is neither. It is the
     budget report's Export modal pattern, for the same reason — see the report
     export rule in docs/budget-planner-rules.md.

     Ids are prefixed `ledgerExport*` per the page-module rule: an initialiser
     wired from app.js on every page must guard on an id no other page can own.

     Three choices, in the order they change the answer: which rows, which
     format, then what a row means. There is no field picker — every export
     carries the same facts, and the checkboxes below decide the shape of a row
     rather than which columns exist. --}}
<div class="modal fade" id="ledgerExportModal" tabindex="-1" aria-labelledby="ledgerExportTitle" aria-hidden="true"
     data-export-url="{{ route('ledger.export', $account) }}"
     data-filter-params="{{ json_encode($filter->queryParams()) }}">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="ledgerExportTitle">Export {{ $account->name }}</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <fieldset class="mb-4">
                    <legend class="h6 text-body-secondary text-uppercase small">What to export</legend>
                    @if ($filtered)
                        {{-- Offered only when something is actually filtered, and it
                             names what the filter *is* — the bar above is a row of
                             controls, not a sentence, and nobody should have to read
                             it back to know what this option means. --}}
                        <div class="form-check mb-2">
                            <input class="form-check-input" type="radio" name="ledgerExportRange"
                                   id="ledgerExportRangeFilter" value="filter" checked>
                            <label class="form-check-label" for="ledgerExportRangeFilter">
                                <strong>Current filter</strong>
                                <div class="text-muted small">
                                    {{ $filter->describe($categories) }} &mdash;
                                    {{ number_format($exportCount) }}
                                    {{ Str::plural('transaction', $exportCount) }}.
                                </div>
                            </label>
                        </div>
                    @endif
                    <div class="form-check mb-2">
                        <input class="form-check-input" type="radio" name="ledgerExportRange"
                               id="ledgerExportRangeDates" value="dates">
                        <label class="form-check-label w-100" for="ledgerExportRangeDates">
                            <strong>Date range</strong>
                        </label>
                        <div class="row row-cols-auto g-2 mt-1">
                            <div class="col">
                                <input type="date" class="form-control form-control-sm" id="ledgerExportFrom"
                                       value="{{ $filters['from'] ?? '' }}" aria-label="Export from date">
                            </div>
                            <div class="col">
                                <input type="date" class="form-control form-control-sm" id="ledgerExportTo"
                                       value="{{ $filters['to'] ?? '' }}" aria-label="Export to date">
                            </div>
                        </div>
                    </div>
                    <div class="form-check">
                        <input class="form-check-input" type="radio" name="ledgerExportRange"
                               id="ledgerExportRangeAll" value="all" @checked(! $filtered)>
                        <label class="form-check-label" for="ledgerExportRangeAll">
                            <strong>Everything</strong>
                            <div class="text-muted small">
                                Every transaction in this account &mdash;
                                {{ number_format($exportTotal) }}
                                {{ Str::plural('transaction', $exportTotal) }}.
                            </div>
                        </label>
                    </div>
                </fieldset>

                <fieldset class="mb-4">
                    <legend class="h6 text-body-secondary text-uppercase small">Format</legend>
                    <div class="form-check mb-2">
                        <input class="form-check-input" type="radio" name="ledgerExportFormat"
                               id="ledgerExportFormatCsv" value="csv" checked>
                        <label class="form-check-label" for="ledgerExportFormatCsv">
                            <strong>CSV</strong>
                            <div class="text-muted small">
                                Opens in any spreadsheet, and imports back into Finuoso.
                            </div>
                        </label>
                    </div>
                    <div class="form-check">
                        <input class="form-check-input" type="radio" name="ledgerExportFormat"
                               id="ledgerExportFormatQif" value="qif">
                        <label class="form-check-label" for="ledgerExportFormatQif">
                            <strong>QIF</strong>
                            <div class="text-muted small">
                                Keeps categories, splits and transfers intact for GnuCash,
                                Moneydance and Banktivity. Quicken has not accepted QIF for
                                bank or credit accounts since 2005 &mdash; use CSV there.
                            </div>
                        </label>
                    </div>
                </fieldset>

                <fieldset id="ledgerExportOptions">
                    <legend class="h6 text-body-secondary text-uppercase small">Options</legend>
                    <div class="form-check mb-2">
                        <input class="form-check-input" type="checkbox" id="ledgerExportSplits" checked>
                        <label class="form-check-label" for="ledgerExportSplits">
                            Split transactions as separate rows
                            <div class="text-muted small">
                                Off, a split transaction is one row and its categories are lost.
                            </div>
                        </label>
                    </div>
                    <div class="form-check mb-2">
                        <input class="form-check-input" type="checkbox" id="ledgerExportDebitCredit">
                        <label class="form-check-label" for="ledgerExportDebitCredit">
                            Separate Debit and Credit columns
                            <div class="text-muted small">
                                Instead of one Amount column carrying the sign.
                            </div>
                        </label>
                    </div>
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" id="ledgerExportBalance">
                        <label class="form-check-label" for="ledgerExportBalance">
                            Include a running balance
                            <div class="text-muted small" id="ledgerExportBalanceHint">
                                Only available when exporting everything &mdash; a running
                                balance over part of the ledger would not add up.
                            </div>
                        </label>
                    </div>
                    <p class="text-muted small mb-0 mt-3 d-none" id="ledgerExportQifNote">
                        QIF has one fixed shape: splits, categories and transfers are always
                        written, and it carries no running balance.
                    </p>
                </fieldset>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary" id="ledgerExportBtn">Export</button>
            </div>
        </div>
    </div>
</div>
@endif

@unless ($transactions->isEmpty())
{{-- The three bulk edit dialogs. None is a `data-modal-form`: that attribute is for
     a POST whose redirect comes back as JSON so the dialog can survive a rejection,
     and these post through apiFetch and repaint by reloading. Prefixed ids, per the
     page-module rule. --}}

<div class="modal fade" id="bulkCategoryModal" tabindex="-1" aria-labelledby="bulkCategoryTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="bulkCategoryTitle">Set a category</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p data-bulk-summary class="text-body-secondary"></p>
                <label for="bulkCategory" class="form-label">Category</label>
                {{-- Deliberately empty: ledger-bulk.js fills it from #txnCategory's own
                     options. A fourth <x-category-options> render on this page would
                     break CategoryOptionsTest, which counts grouped labels exactly —
                     the same reason ledger-splits.js's rows clone rather than render. --}}
                <select data-category-picker class="form-select" id="bulkCategory" aria-describedby="bulkCategoryHint"></select>
                <div class="form-text" id="bulkCategoryHint">
                    Already-split transactions keep the categories they have, and so does the
                    receiving side of a transfer.
                </div>
                {{-- The selection as a rule's template (the ledger-rule rule in
                     docs/csv-import-rules.md): offered only when every row's payee
                     shares one pattern (POST rules/derive), as the suggestion
                     review's tick is, and never ticked for the reader. Written in
                     the same transaction as the batch. --}}
                <div class="mt-3 d-none" data-bulk-rule data-derive-url="{{ route('ledger.rules.derive', $account, false) }}">
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" id="bulkRuleOn" data-bulk-rule-on>
                        <label class="form-check-label" for="bulkRuleOn">From now on, file payees like these here</label>
                    </div>
                    <div class="ms-4 mt-2 d-none" data-bulk-rule-body>
                        @include('ledger.partials._rule-fields', ['prefix' => 'bulkRule', 'named' => false])
                    </div>
                </div>
                <p class="form-text d-none" data-bulk-rule-none></p>
                <div class="alert alert-danger d-none mt-3" data-bulk-error role="alert"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary" data-bulk-submit="category">Set category</button>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="bulkPayeeModal" tabindex="-1" aria-labelledby="bulkPayeeTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="bulkPayeeTitle">Rename</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p data-bulk-summary class="text-body-secondary"></p>
                <label for="bulkPayee" class="form-label">Payee</label>
                <input type="text" class="form-control" id="bulkPayee" maxlength="120">
                <div class="alert alert-danger d-none mt-3" data-bulk-error role="alert"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary" data-bulk-submit="payee">Rename</button>
            </div>
        </div>
    </div>
</div>

{{-- btn-danger and a live count of what it destroys, the same shape every other
     confirm in the app takes: nothing is confirmed before its cost is on screen. --}}
<div class="modal fade" id="bulkDeleteModal" tabindex="-1" aria-labelledby="bulkDeleteTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="bulkDeleteTitle">Delete these transactions?</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p data-bulk-summary></p>
                <p class="text-body-secondary mb-0">
                    There is no undo. A transfer entered by hand goes from both accounts; one
                    with a side from a bank or a file loses only the side selected here.
                </p>
                <div class="alert alert-danger d-none mt-3" data-bulk-error role="alert"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary me-auto" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-danger" data-bulk-submit="delete">Delete</button>
            </div>
        </div>
    </div>
</div>
@endunless
@endsection

@push('scripts')
<script type="module" @cspNonce>
const autosave = window.createAutosaveIndicator();

// The header's Cleared figure moves only when a saved toggle's answer brings the new
// one, so a failed save has nothing to put back there. Quick ticks can be answered
// out of order, and an older answer must not paint over a newer one.
let clearedAsked = 0;
let clearedPainted = 0;

function paintClearedBalance(data, turn) {
    if (turn < clearedPainted) return;
    clearedPainted = turn;
    document.getElementById('clearedBalance').textContent = data.cleared_balance;
    document.getElementById('clearedBalanceLine').className = `small ${data.cleared_balance_class}`;
    document.getElementById('bankDriftNote').textContent = data.bank_drift ?? '';
    document.getElementById('bankDrift').classList.toggle('d-none', data.bank_drift === null);
}

document.querySelectorAll('.cleared-toggle').forEach((box) => {
    box.addEventListener('change', async () => {
        const turn = ++clearedAsked;
        autosave.begin();
        // end() defaults failed to false, so omitting the flag toasts "All changes
        // saved" over a rejected toggle — the box silently springs back and nothing
        // says why.
        let failed = false;
        try {
            const data = await apiFetch(`/transactions/${box.dataset.id}/status`, {
                method: 'PUT',
                body: { cleared: box.checked },
            });
            box.checked = data.cleared;
            paintClearedBalance(data, turn);
        } catch (e) {
            failed = true;
            box.checked = !box.checked;
            console.error('ledger: cleared toggle failed', e);
        } finally {
            autosave.end({ failed });
        }
    });
});

// A <select> has no debounce or blur-commit question — just a `change` event —
// so this follows the cleared-toggle shape above rather than money-cell.js's
// fuller (and money-specific) loop.
function wireCategorySelect(select) {
    select.dataset.saved = select.value;
    select.addEventListener('change', async () => {
        // "— Split —" is a trigger, not a real value: it never saves, and the
        // select snaps straight back to whatever it showed before, so a reader
        // who cancels the edit modal finds the row exactly as it was. Saving a
        // split reloads the page, which repaints this cell as a split summary.
        if (select.value === '__split__') {
            select.value = select.dataset.saved;
            openInSplitMode(select.dataset.id);

            return;
        }

        const previous = select.dataset.saved;
        autosave.begin();
        select.disabled = true;
        let failed = false;
        try {
            const data = await apiFetch(`/transactions/${select.dataset.id}/category`, {
                method: 'PUT',
                body: { category_id: select.value || null },
            });
            select.dataset.saved = data.category_id ?? '';
            // The edit modal reads this attribute rather than re-fetching, so it
            // has to stay in step with an inline change too.
            const editBtn = document.querySelector(`[data-id="${select.dataset.id}"][data-bs-target="#transactionModal"]`);
            if (editBtn) editBtn.dataset.category = data.category_id ?? '';
        } catch (e) {
            failed = true;
            select.value = previous;
            console.error('ledger: category update failed', e);
        } finally {
            select.disabled = false;
            autosave.end({ failed });
        }
    });
}

document.querySelectorAll('.category-select').forEach(wireCategorySelect);

// The suggestion review's lines (footnotes, the Change category picker) are
// resources/js/ledger-review.js's.

// Memo popup: same autosave loop as the budget planner's note popup (debounce on
// input, save on blur, a `savedMemo` guard so blur-after-debounce is a no-op), but
// against the transaction memo endpoint. Opened from either the icon (< xl) or the
// inline preview (≥ xl) — see the note popover rule for why the icon's own click
// only reaches here when the memo is empty; a filled icon opens the popover first,
// whose Edit button re-fires this same click.
let memoingId = null;
let savedMemo = null;

function memoRowEls(id) {
    return {
        btn: document.querySelector(`.note-btn[data-id="${id}"]`),
        preview: document.querySelector(`.memo-preview[data-id="${id}"]`),
        editBtn: document.querySelector(`[data-id="${id}"][data-bs-target="#transactionModal"]`),
    };
}

async function saveMemo(memo) {
    if (memo === savedMemo) return true;
    savedMemo = memo;
    autosave.begin();
    let failed = false;
    try {
        const data = await apiFetch(`/transactions/${memoingId}/memo`, { method: 'PUT', body: { memo } });
        document.getElementById('memoError').classList.add('d-none');
        document.getElementById('clearMemoBtn').classList.toggle('invisible', ! data.memo);
        const { btn, preview, editBtn } = memoRowEls(memoingId);
        const payee = editBtn ? editBtn.dataset.payee : '';
        btn.dataset.note = data.memo ?? '';
        btn.classList.toggle('has-note', Boolean(data.memo));
        const label = data.memo ? `Show memo for ${payee}` : `Add a memo to ${payee}`;
        btn.setAttribute('aria-label', label);
        preview.textContent = data.memo || 'Add memo';
        preview.title = data.memo ?? '';
        preview.classList.toggle('text-muted', ! data.memo);
        preview.classList.toggle('fst-italic', ! data.memo);
        preview.classList.toggle('memo-empty', ! data.memo);
        preview.setAttribute('aria-label', data.memo ? `Edit memo for ${payee}` : `Add a memo to ${payee}`);
        if (editBtn) editBtn.dataset.memo = data.memo ?? '';
    } catch (e) {
        failed = true;
        document.getElementById('memoError').textContent = e.message || 'Could not save the memo.';
        document.getElementById('memoError').classList.remove('d-none');
    } finally {
        autosave.end({ failed });
    }
    return ! failed;
}

const memoText = document.getElementById('memoText');
const debouncedMemo = window.debounce(() => saveMemo(memoText.value.trim() || null), 800);
memoText.addEventListener('input', debouncedMemo);
memoText.addEventListener('blur', () => saveMemo(memoText.value.trim() || null));

document.getElementById('clearMemoBtn').addEventListener('click', async () => {
    memoText.value = '';
    if (await saveMemo(null)) {
        bootstrap.Modal.getInstance(document.getElementById('memoModal')).hide();
    }
});

function openMemoModal(id) {
    memoingId = id;
    const { btn, editBtn } = memoRowEls(id);
    const payee = editBtn ? editBtn.dataset.payee : '';
    document.getElementById('memoModalTitle').textContent = payee ? `Memo — ${payee}` : 'Memo';
    memoText.value = btn.dataset.note ?? '';
    savedMemo = memoText.value.trim() || null;
    document.getElementById('memoError').classList.add('d-none');
    document.getElementById('clearMemoBtn').classList.toggle('invisible', ! memoText.value);
    bootstrap.Modal.getOrCreateInstance(document.getElementById('memoModal')).show();
}

// .note-btn is a real <button> and gets Enter/Space for free; .memo-preview is
// a span standing in for one and needs the same keyboard parity the planner's
// own .note-preview has.
document.querySelectorAll('.note-btn, .memo-preview').forEach((el) => {
    el.addEventListener('click', () => openMemoModal(Number(el.dataset.id)));
});

document.querySelectorAll('.memo-preview').forEach((el) => {
    el.addEventListener('keydown', (e) => {
        if (e.key !== 'Enter' && e.key !== ' ') return;
        e.preventDefault();
        el.click();
    });
});

// A transfer's link lands here with ?highlight={id}; the anchor alone can't be
// trusted to land on the right page (LedgerController resolves that), but once
// the row is in the document, scroll to it and flash it.
const highlightId = new URLSearchParams(location.search).get('highlight');
if (highlightId) {
    const row = document.getElementById(`txn-${highlightId}`);
    if (row) {
        row.scrollIntoView({ behavior: 'smooth', block: 'center' });
        row.classList.add('row-highlight');
        row.addEventListener('animationend', () => row.classList.remove('row-highlight'), { once: true });
    }
}

document.getElementById('transactionModal').addEventListener('show.bs.modal', (e) => {
    const trigger = e.relatedTarget;
    const isEdit = trigger.dataset.mode === 'edit';
    const isTransfer = isEdit && trigger.dataset.transfer === '1';
    document.getElementById('transactionModalTitle').textContent = isEdit
        ? (isTransfer ? 'Edit Transfer' : 'Edit Transaction')
        : 'Add Transaction';
    document.getElementById('transactionMethod').value = isEdit ? 'PUT' : 'POST';
    document.getElementById('transactionForm').action = isEdit
        ? `/transactions/${trigger.dataset.id}`
        : '{{ route('transactions.store', $account) }}';
    // An Add button carries values only from Record payment on the bills page.
    document.getElementById('txnBill').value = isEdit ? '' : (trigger.dataset.bill ?? '');
    document.getElementById('txnDate').value = trigger.dataset.date || new Date().toLocaleDateString('en-CA');
    document.getElementById('txnDirection').value = isEdit ? trigger.dataset.direction : 'outflow';
    document.getElementById('txnAmount').value = trigger.dataset.amount ?? '';
    document.getElementById('txnPayee').value = trigger.dataset.payee ?? '';
    // The Category slot — picker value and split editor alike — is ledger-splits.js's.
    document.getElementById('txnMemo').value = isEdit ? (trigger.dataset.memo || '') : '';
    // The transfer fields are ledger-transfers.js's.
});

// Both row-level ways into a split — "— Split —" in the row's picker and the
// split-summary link — open the ordinary edit modal with the row's own Edit
// button as relatedTarget, so every field fills exactly as an Edit click fills
// it; data-open-split asks ledger-splits.js to open the Category slot as the
// split editor (a row already split opens that way regardless).
function openInSplitMode(id) {
    const editBtn = document.querySelector(`[data-id="${id}"][data-bs-target="#transactionModal"]`);
    if (! editBtn) return;
    const modal = document.getElementById('transactionModal');
    modal.dataset.openSplit = '1';
    bootstrap.Modal.getOrCreateInstance(modal).show(editBtn);
}

// The bills page's ways in: ?bill= records a payment, and ?breakdown= opens a
// deposit that answered a payday with that paycheck's lines, which Cancel drops.
window.addEventListener('load', () => {
    const recording = document.getElementById('recordBillPayment');
    if (recording) recording.click();
    const deposit = new URLSearchParams(location.search).get('breakdown');
    if (deposit) {
        document.getElementById('transactionModal').dataset.usePaycheck = '1';
        openInSplitMode(Number(deposit));
    }
});

// Delegated, and a real <a href="#">, so its default (navigating to "#") is
// stopped.
document.addEventListener('click', (e) => {
    const link = e.target.closest('.split-summary, .split-summary-sub');
    if (link) {
        e.preventDefault();
        openInSplitMode(link.dataset.id);
    }
});
</script>
@endpush

@extends('layouts.app')

@section('title', 'Finuoso: Review Held Transactions')

@section('content')
{{--
    Bank rows a sync held back because each resembles a row already in the
    ledger. A dedupe tier flags and never decides, so this page is where the
    deciding happens: each held row sits beside the ledger row it resembles,
    with three answers. Everything it offers is App\BankSync\HeldReview's.
    See the held-review rule in docs/bank-sync-rules.md.
--}}
<x-page-header
    title="Review Held Transactions"
    lead="These arrived from your bank and look like transactions already in your ledger, so they were held back rather than written twice. Say what each one is." />

<x-flash-errors />

@if ($groups === [])
    <div class="alert alert-info text-center">
        Nothing is waiting. When a bank sync holds a possible duplicate back, it appears here.
        <a href="{{ route('accounts.index') }}#bankConnections" class="alert-link text-nowrap">Bank connections</a>
    </div>
@endif

@if ($unreachable > 0)
    <p class="text-muted small">
        {{ trans_choice(':count more held transaction belongs|:count more held transactions belong', $unreachable) }}
        to a bank account that feeds no ledger right now.
        <a href="{{ route('accounts.index') }}#bankConnections">Link it</a> to review them.
    </p>
@endif

@foreach ($groups as $group)
    @php($account = $group['account'])
    <div class="card mb-4" data-review-ledger="{{ $account->id }}">
        <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
            <span>
                <a href="{{ route('ledger.index', $account) }}" class="link-body-emphasis">{{ $account->name }}</a>
                <span class="text-muted small ms-1">from {{ $group['remote']->name }} &middot; {{ count($group['rows']) }} held</span>
            </span>
            <div class="d-flex gap-1">
                <form method="post" action="{{ route('bank-review.bulk') }}" class="d-inline"
                      data-confirm="Dismiss all {{ count($group['rows']) }} held for {{ $account->name }}? None of them will be written.">
                    @csrf
                    <input type="hidden" name="account_id" value="{{ $account->id }}">
                    <input type="hidden" name="action" value="dismiss">
                    <button type="submit" class="btn btn-sm btn-outline-secondary">Dismiss all</button>
                </form>
                <form method="post" action="{{ route('bank-review.bulk') }}" class="d-inline"
                      data-confirm="Add all {{ count($group['rows']) }} to {{ $account->name }}? Any that really are duplicates will then appear twice.">
                    @csrf
                    <input type="hidden" name="account_id" value="{{ $account->id }}">
                    <input type="hidden" name="action" value="add">
                    <button type="submit" class="btn btn-sm btn-outline-secondary">Add all</button>
                </form>
            </div>
        </div>
        <div class="table-responsive">
            <table class="table align-middle mb-0 bank-review table-stack">
                <thead>
                    <tr>
                        <th>From the bank</th>
                        <th class="text-end">Amount</th>
                        <th>Already in the ledger</th>
                        <th class="text-end">This is&hellip;</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($group['rows'] as $row)
                        @php($held = $row['held'])
                        @php($match = $row['match'])
                        {{-- The row to look at: the pairing on offer, or failing
                             that the one it was most likely held against, which
                             is shown and linked but never offered to pair. --}}
                        @php($shown = $match ?? $row['resembles'])
                        <tr data-held="{{ $held->id }}">
                            <td>
                                <div>{{ $held->payee }}</div>
                                <div class="small text-muted">
                                    {{ $held->posted_on->format('M j, Y') }}@if ($held->memo) &middot; {{ $held->memo }}@endif
                                </div>
                            </td>
                            <td class="text-end text-nowrap"><x-money :amount="$held->amount" /></td>
                            <td data-label="Already in the ledger">
                                @if ($shown)
                                    <div>
                                        <a href="{{ route('ledger.index', $account) }}?highlight={{ $shown->id }}#txn-{{ $shown->id }}">{{ $shown->payee }}</a>
                                    </div>
                                    <div class="small text-muted">
                                        {{ $shown->date->format('M j, Y') }} &middot;
                                        {{ ['Manual' => 'entered by hand', 'Import' => 'imported from a file', 'Sync' => 'from a bank feed'][$shown->source->label()] }}
                                    </div>
                                    @unless ($match)
                                        <div class="small text-muted fst-italic">
                                            @if ($shown->external_id !== null)
                                                Your bank sent this one too, so both may be real.
                                            @else
                                                Already offered beside another held transaction.
                                            @endif
                                        </div>
                                    @endunless
                                @else
                                    <span class="small text-muted">
                                        Nothing to pair it with: the transaction it resembled is gone, or was
                                        another one from the bank.
                                    </span>
                                @endif
                            </td>
                            <td class="text-end text-nowrap stack-actions">
                                @if ($match)
                                    <form method="post" action="{{ route('bank-review.decide', $held) }}" class="d-inline">
                                        @csrf
                                        <input type="hidden" name="action" value="same">
                                        <input type="hidden" name="transaction_id" value="{{ $match->id }}">
                                        <button type="submit" class="btn btn-sm btn-primary"
                                                title="Keep the one in the ledger and add nothing">The same one</button>
                                    </form>
                                @endif
                                <form method="post" action="{{ route('bank-review.decide', $held) }}" class="d-inline">
                                    @csrf
                                    <input type="hidden" name="action" value="add">
                                    <button type="submit" class="btn btn-sm {{ $match ? 'btn-outline-secondary' : 'btn-primary' }}"
                                            title="Write it into the ledger as its own transaction">A different one</button>
                                </form>
                                <form method="post" action="{{ route('bank-review.decide', $held) }}" class="d-inline">
                                    @csrf
                                    <input type="hidden" name="action" value="dismiss">
                                    <button type="submit" class="btn btn-sm btn-outline-secondary"
                                            title="Leave it out of the ledger">Dismiss</button>
                                </form>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
@endforeach

{{-- What was dismissed, so a Dismiss pressed by mistake can be taken back. Ships
     shut behind a count: it only grows, and the held rows above are the page's
     business. Restoring returns a row to the list above; it writes nothing. --}}
@if ($dismissed !== [])
    @php($dismissedTotal = array_sum(array_column($dismissed, 'total')))
    <div class="card mb-4" id="bankDismissed">
        <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
            <span>
                Dismissed
                <span class="text-muted small ms-1">{{ $dismissedTotal }} left out of your {{ count($dismissed) === 1 ? 'ledger' : 'ledgers' }}</span>
            </span>
            <button class="btn btn-sm btn-outline-secondary collapse-toggle collapsed" type="button"
                    data-bs-toggle="collapse" data-bs-target="#bankDismissedBody"
                    aria-expanded="false" aria-controls="bankDismissedBody">
                <span class="when-collapsed">Show</span>
                <span class="when-expanded">Hide</span>
            </button>
        </div>
        <div class="collapse" id="bankDismissedBody">
            @foreach ($dismissed as $group)
                @php($account = $group['account'])
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 px-3 py-2 border-bottom" data-dismissed-ledger="{{ $account->id }}">
                    <span>
                        <a href="{{ route('ledger.index', $account) }}" class="link-body-emphasis">{{ $account->name }}</a>
                        <span class="text-muted small ms-1">
                            from {{ $group['remote']->name }} &middot; {{ $group['total'] }} dismissed
                            @if ($group['total'] > count($group['rows']))
                                (the newest {{ count($group['rows']) }} shown)
                            @endif
                        </span>
                    </span>
                    <form method="post" action="{{ route('bank-review.bulk') }}" class="d-inline">
                        @csrf
                        <input type="hidden" name="account_id" value="{{ $account->id }}">
                        <input type="hidden" name="action" value="restore">
                        <button type="submit" class="btn btn-sm btn-outline-secondary">Restore all</button>
                    </form>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0 table-stack">
                        <tbody>
                            @foreach ($group['rows'] as $row)
                                <tr data-dismissed="{{ $row->id }}">
                                    <td class="ps-3">
                                        <div>{{ $row->payee }}</div>
                                        <div class="small text-muted">
                                            {{ $row->posted_on->format('M j, Y') }}@if ($row->memo) &middot; {{ $row->memo }}@endif
                                        </div>
                                    </td>
                                    <td class="text-end text-nowrap"><x-money :amount="$row->amount" /></td>
                                    <td class="text-end pe-3 stack-actions">
                                        <form method="post" action="{{ route('bank-review.decide', $row) }}" class="d-inline">
                                            @csrf
                                            <input type="hidden" name="action" value="restore">
                                            <button type="submit" class="btn btn-sm btn-outline-secondary"
                                                    title="Bring it back to the list above">Restore</button>
                                        </form>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endforeach
        </div>
    </div>
@endif

{{-- What was answered "the same one", so a wrong pairing can be taken back. The
     Dismissed card's shape: shut behind a count. Unpairing returns the bank row
     to the list above beside the row it was paired with; it writes nothing. --}}
@if ($paired !== [])
    @php($pairedTotal = array_sum(array_column($paired, 'total')))
    <div class="card mb-4" id="bankPaired">
        <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
            <span>
                Paired
                <span class="text-muted small ms-1">{{ $pairedTotal }} matched to a transaction already in your {{ count($paired) === 1 ? 'ledger' : 'ledgers' }}</span>
            </span>
            <button class="btn btn-sm btn-outline-secondary collapse-toggle collapsed" type="button"
                    data-bs-toggle="collapse" data-bs-target="#bankPairedBody"
                    aria-expanded="false" aria-controls="bankPairedBody">
                <span class="when-collapsed">Show</span>
                <span class="when-expanded">Hide</span>
            </button>
        </div>
        <div class="collapse" id="bankPairedBody">
            @foreach ($paired as $group)
                @php($account = $group['account'])
                <div class="px-3 py-2 border-bottom" data-paired-ledger="{{ $account->id }}">
                    <a href="{{ route('ledger.index', $account) }}" class="link-body-emphasis">{{ $account->name }}</a>
                    <span class="text-muted small ms-1">
                        from {{ $group['remote']->name }} &middot; {{ $group['total'] }} paired
                        @if ($group['total'] > count($group['rows']))
                            (the newest {{ count($group['rows']) }} shown)
                        @endif
                    </span>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0 table-stack">
                        <tbody>
                            @foreach ($group['rows'] as $row)
                                <tr data-paired="{{ $row->id }}">
                                    <td class="ps-3" data-label="From the bank">
                                        <div>{{ $row->payee }}</div>
                                        <div class="small text-muted">
                                            {{ $row->posted_on->format('M j, Y') }}@if ($row->memo) &middot; {{ $row->memo }}@endif
                                        </div>
                                    </td>
                                    <td data-label="Paired with">
                                        <div>{{ $row->transaction->payee }}</div>
                                        <div class="small text-muted">{{ $row->transaction->date->format('M j, Y') }}</div>
                                    </td>
                                    <td class="text-end text-nowrap"><x-money :amount="$row->amount" /></td>
                                    <td class="text-end pe-3 stack-actions">
                                        <form method="post" action="{{ route('bank-review.decide', $row) }}" class="d-inline">
                                            @csrf
                                            <input type="hidden" name="action" value="unpair">
                                            <button type="submit" class="btn btn-sm btn-outline-secondary"
                                                    title="They are not the same: ask about it again in the list above">Unpair</button>
                                        </form>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endforeach
        </div>
    </div>
@endif
@endsection

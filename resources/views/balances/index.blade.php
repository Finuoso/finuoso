@extends('layouts.app')

@section('title', 'Finuoso: Update Your Balances')

@section('content')
{{--
    The figures Finuoso holds but cannot watch.

    One screen rather than four edit modals, because the friction of opening
    each debt in turn is what makes these figures go stale in the first place.

    Ordered oldest-first — this is a worklist, not the Debts tab's ranking by
    rate. See App\Services\StaleFigureReview, which is also where the reason
    this page is a *co-location* of debts and goals rather than a sixth
    debt-savings contact is written down.
--}}
<x-page-header
    title="Update Your Balances"
    lead="Finuoso cannot see what you paid last month. These are the figures it is holding on trust — check them over and put right anything that has moved." />

<x-flash-errors />

@if ($debts === [] && $goals === [] && $assets === [])
    <div class="alert alert-info text-center">
        Nothing to check yet &mdash; there are no debts, manually tracked savings goals or assets on this account.
    </div>
@else
    <form method="post" action="{{ route('balances.update') }}" id="balanceReviewForm">
        @csrf @method('PUT')

        @if ($debts !== [])
            <div class="card mb-4">
                <div class="card-header">What you owe</div>
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0 table-stack" data-confirm-table>
                        <thead>
                            <tr>
                                <th class="confirm-col" style="width: 1%;">
                                    <input class="form-check-input" type="checkbox" data-confirm-all
                                           aria-label="Confirm every debt">
                                </th>
                                <th>Debt</th>
                                <th class="d-none d-md-table-cell">Last updated</th>
                                <th class="text-end">Balance</th>
                                <th class="text-end">Minimum payment</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($debts as $debt)
                                <tr id="balanceRow-{{ $debt['id'] }}">
                                    <td class="confirm-col stack-lead" style="width: 1%;">
                                        <input class="form-check-input" type="checkbox" value="1"
                                               name="debts[{{ $debt['id'] }}][confirm]" data-confirm-row
                                               aria-label="Confirm {{ $debt['name'] }}">
                                    </td>
                                    <td>
                                        {{ $debt['name'] }}
                                        @if ($debt['linked'])
                                            <div class="small text-muted">Linked to {{ $debt['linked'] }}</div>
                                        @endif
                                        <div class="small text-muted d-md-none">
                                            last updated {{ $debt['updatedAt']->format('M j, Y') }}
                                        </div>
                                    </td>
                                    <td class="d-none d-md-table-cell text-body-secondary small">
                                        {{ $debt['updatedAt']->format('M j, Y') }}
                                    </td>
                                    <td class="text-end balance-review-figure" data-label="Balance">
                                        {{-- A linked debt's balance is the ledger's to state, so the
                                             field is readonly and carries the account's own figure —
                                             the same treatment, and the same `derived` class, the edit
                                             modal gives it. The server discards whatever arrives here
                                             either way; see BalanceReviewController::writeDebt(). --}}
                                        <div class="input-group input-group-sm ms-auto" style="max-width: 10rem;">
                                            <span class="input-group-text">$</span>
                                            <input type="text" inputmode="decimal"
                                                   class="form-control money-input text-end{{ $debt['linked'] ? ' derived' : '' }}"
                                                   name="debts[{{ $debt['id'] }}][balance]"
                                                   data-balance-field
                                                   value="{{ \App\Support\Money::plain($debt['linked'] ? ($debt['suggestion'] ?? $debt['balance']) : $debt['balance']) }}"
                                                   aria-label="Balance on {{ $debt['name'] }}"
                                                   @if ($debt['linked']) readonly @endif>
                                        </div>
                                        @if ($debt['linked'])
                                            <div class="small text-muted mt-1">from your accounts</div>
                                        @elseif ($debt['suggestion'] !== null)
                                            {{-- An offer, never a verdict. No badge, no colour on the
                                                 gap, and the sentence names the app's assumption rather
                                                 than the reader's error — the moment this page grades a
                                                 stored figure against a projection that is itself a
                                                 guess, it is the outlier rule the guidance catalog
                                                 rejects at 4.15, wearing a hat. --}}
                                            <div class="small text-muted mt-1">
                                                <button type="button" class="btn btn-link btn-sm p-0 align-baseline"
                                                        data-use-suggestion
                                                        data-suggested="{{ \App\Support\Money::plain($debt['suggestion']) }}"
                                                >Use <x-money :amount="$debt['suggestion']" /></button>
                                                &mdash; if you have paid the minimum and put nothing new on it
                                            </div>
                                        @endif
                                    </td>
                                    <td class="text-end balance-review-minimum" data-label="Minimum payment">
                                        <div class="input-group input-group-sm ms-auto" style="max-width: 10rem;">
                                            <span class="input-group-text">$</span>
                                            <input type="text" inputmode="decimal"
                                                   class="form-control money-input text-end"
                                                   name="debts[{{ $debt['id'] }}][minimum_payment]"
                                                   value="{{ \App\Support\Money::plain($debt['minimum']) }}"
                                                   aria-label="Minimum payment on {{ $debt['name'] }}">
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif

        @if ($goals !== [])
            <div class="card mb-4">
                <div class="card-header">What you have saved</div>
                {{-- No suggestion column, and the absence is the honest part: a
                     manual goal's balance is a fact about an account Finuoso
                     cannot see, so there is nothing it could offer that would
                     not be invented. A linked goal is not here at all — its
                     figure is a live sum and was never stale. --}}
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0 table-stack" data-confirm-table>
                        <thead>
                            <tr>
                                <th class="confirm-col" style="width: 1%;">
                                    <input class="form-check-input" type="checkbox" data-confirm-all
                                           aria-label="Confirm every goal">
                                </th>
                                <th>Goal</th>
                                <th class="d-none d-md-table-cell">Last updated</th>
                                <th class="text-end">Saved so far</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($goals as $goal)
                                <tr>
                                    <td class="confirm-col stack-lead" style="width: 1%;">
                                        <input class="form-check-input" type="checkbox" value="1"
                                               name="goals[{{ $goal['id'] }}][confirm]" data-confirm-row
                                               aria-label="Confirm {{ $goal['name'] }}">
                                    </td>
                                    <td>
                                        {{ $goal['name'] }}
                                        <div class="small text-muted d-md-none">
                                            last updated {{ $goal['updatedAt']->format('M j, Y') }}
                                        </div>
                                    </td>
                                    <td class="d-none d-md-table-cell text-body-secondary small">
                                        {{ $goal['updatedAt']->format('M j, Y') }}
                                    </td>
                                    <td class="text-end balance-review-figure" data-label="Saved so far">
                                        <div class="input-group input-group-sm ms-auto" style="max-width: 10rem;">
                                            <span class="input-group-text">$</span>
                                            <input type="text" inputmode="decimal"
                                                   class="form-control money-input text-end"
                                                   name="goals[{{ $goal['id'] }}][current_amount]"
                                                   value="{{ \App\Support\Money::plain($goal['amount']) }}"
                                                   aria-label="Saved so far towards {{ $goal['name'] }}">
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif

        @if ($assets !== [])
            <div class="card mb-4">
                <div class="card-header">What you own</div>
                {{-- A home or car's value, as the reader last stated it. No
                     suggestion column for the goals' reason: there is no feed
                     and no growth rate, so anything offered would be invented.
                     A ticked row moves "valued on" to today even unchanged. See
                     docs/asset-rules.md. --}}
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0 table-stack" data-confirm-table>
                        <thead>
                            <tr>
                                <th class="confirm-col" style="width: 1%;">
                                    <input class="form-check-input" type="checkbox" data-confirm-all
                                           aria-label="Confirm every asset">
                                </th>
                                <th>Asset</th>
                                <th class="d-none d-md-table-cell">Valued on</th>
                                <th class="text-end">What it's worth</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($assets as $asset)
                                <tr>
                                    <td class="confirm-col stack-lead" style="width: 1%;">
                                        <input class="form-check-input" type="checkbox" value="1"
                                               name="assets[{{ $asset['id'] }}][confirm]" data-confirm-row
                                               aria-label="Confirm {{ $asset['name'] }}">
                                    </td>
                                    <td>
                                        {{ $asset['name'] }}
                                        <div class="small text-muted d-md-none">
                                            valued on {{ $asset['valuedOn']->format('M j, Y') }}
                                        </div>
                                    </td>
                                    <td class="d-none d-md-table-cell text-body-secondary small">
                                        {{ $asset['valuedOn']->format('M j, Y') }}
                                    </td>
                                    <td class="text-end balance-review-figure" data-label="What it's worth">
                                        <div class="input-group input-group-sm ms-auto" style="max-width: 10rem;">
                                            <span class="input-group-text">$</span>
                                            <input type="text" inputmode="decimal"
                                                   class="form-control money-input text-end"
                                                   name="assets[{{ $asset['id'] }}][value]"
                                                   value="{{ \App\Support\Money::plain($asset['value']) }}"
                                                   aria-label="What {{ $asset['name'] }} is worth">
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif

        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
            {{-- Only ticked rows are saved, and a ticked row moves `updated_at` even
                 when nothing in it changed, which is the whole signal behind the
                 staleness nudges. That is a side effect the reader did not type, so it
                 is said in words here rather than confirmed in a dialog — see the
                 controller docblock on why this page has no modal. --}}
            <p class="text-body-secondary small mb-0">
                Only ticked rows are saved. A ticked row is marked as checked today, even if you
                left its figures alone. Editing a row ticks it for you.
            </p>
            <button type="submit" class="btn btn-primary" data-confirm-submit>Confirm ticked rows</button>
        </div>
    </form>
@endif
@endsection

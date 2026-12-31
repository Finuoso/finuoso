@extends('layouts.app')

@section('title', 'Finuoso: Retirement Accounts')

{{-- Width is a property of the surface: all three retirement tabs agree. --}}
@section('main-class', 'container-fluid container-cards')

@section('content')
@include('retirement.partials._header')

@if ($accounts->contains(fn ($account) => (float) $account->monthly_contribution > 0 && $account->matchThreshold() === null))
    <x-situation-ask id="askEmployment" title="Your work"
        :facts="[\App\Situation\SituationFact::Employment]">
        Do you work for an employer? If you don’t, we’ll stop asking about an employer match.
    </x-situation-ask>
@endif

<div class="card mb-4">
    <div class="card-header section-head">
        Accounts
        <x-sort-restore for="retirementAccountsTable" />
        <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#accountModal" data-mode="new">Add Account</button>
    </div>
    <div class="card-body p-0">
        @if ($accounts->isEmpty())
            <p class="text-muted text-center my-4">
                No retirement accounts yet. Add the ones you pay into — a 401(k), an IRA, anything
                invested for later — and the Overview can start projecting them forward.
            </p>
            {{-- Offered, never linked on its own: an investment ledger may be a
                 brokerage account the reader does not count as retirement money.
                 See the ledger link rule in docs/retirement-rules.md. --}}
            @php($offered = $unlinkedLedgers->filter(fn ($ledger) => $ledger->active))
            @if ($offered->isNotEmpty())
                <div class="border-top px-3 pt-3">
                    <p class="mb-2">
                        You already track {{ $offered->count() === 1 ? 'this investment account' : 'these investment accounts' }}
                        in Finuoso. Add the ones you are saving for retirement in, and say which are not. Your
                        net worth counts each one once either way. One you add takes its balance from the
                        account’s ledger and joins your projections; the others stay out of them.
                    </p>
                </div>
                <ul class="list-group list-group-flush" data-ledger-offers>
                    @foreach ($offered as $ledger)
                        <li class="list-group-item section-head">
                            <span>{{ $ledger->name }}
                                <span class="d-block small text-body-secondary"><x-money :amount="$ledger->heldBalance()" /></span></span>
                            @include('retirement.partials._ledger-answers')
                        </li>
                    @endforeach
                </ul>
            @endif
        @else
            <div class="table-responsive">
                <table class="table table-hover mb-0 table-stack-lg retirement-accounts-table" id="retirementAccountsTable" data-sortable>
                    <thead>
                        <tr>
                            <x-sort-th>Name</x-sort-th>
                            <x-sort-th>Funded by</x-sort-th>
                            <x-sort-th type="number" class="text-end">Balance</x-sort-th>
                            <x-sort-th type="number" class="text-end">Monthly Contribution</x-sort-th>
                            <x-sort-th type="number" class="text-end">Employer Match</x-sort-th>
                            <x-sort-th class="text-end">Invested As</x-sort-th>
                            <x-sort-th type="number" class="text-end">Expected Return</x-sort-th>
                            @if ($projection)<x-sort-th type="number" class="text-end">Projected at Retirement</x-sort-th>@endif
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($accounts as $account)
                            <tr>
                                <td data-sort-value="{{ $account->name }}">{{ $account->name }}
                                    @if ($account->account)
                                        <span class="d-block small text-body-secondary">Balance from {{ $account->account->name }}</span>
                                    @endif
                                </td>
                                <td data-label="Funded by" data-sort-value="{{ $account->category?->name }}">
                                    @if ($account->category)
                                        {{ $account->category->name }}
                                    @else
                                        {{-- Not a blank waiting to be filled in: an unlinked
                                             account is one the budget cannot see, which is the
                                             ordinary state of a pre-tax payroll deduction. --}}
                                        <span class="text-body-secondary">Not in your budget</span>
                                    @endif
                                </td>
                                <td class="text-end stack-half" data-label="Balance" data-sort-value="{{ \App\Support\Money::plain($account->balance) }}"><x-money :amount="$account->balance" /></td>
                                <td class="text-end stack-half" data-label="Monthly contribution" data-sort-value="{{ \App\Support\Money::plain($account->monthly_contribution) }}"><x-money :amount="$account->monthly_contribution" /></td>
                                <td class="text-end stack-half" data-label="Employer match" data-sort-value="{{ \App\Support\Money::plain($account->employer_match_monthly) }}">
                                    @if ($account->matchThreshold() !== null)
                                        <x-money :amount="$account->matchOn()" />
                                        <span class="d-block small text-body-secondary">{{ rtrim(rtrim(number_format((float) $account->employer_match_rate_pct, 2), '0'), '.') }}% up to <x-money :amount="$account->employer_match_monthly" :precision="0" /></span>
                                        @if ($account->matchUnclaimed() > 0)
                                            {{-- The match given up below the threshold, and what reaches it. --}}
                                            <span class="d-block small text-warning-emphasis" data-match-unclaimed-account="{{ $account->id }}"><x-money :amount="$account->matchUnclaimed()" :precision="0" />/mo unclaimed; the full match needs <x-money :amount="$account->matchThreshold()" :precision="0" />/mo</span>
                                        @endif
                                    @else
                                        <x-money :amount="0" />
                                    @endif
                                </td>
                                <td class="text-end stack-half" data-label="Invested as" data-sort-value="{{ $account->mix?->shorthand() }}">
                                    @if ($account->mix)
                                        <span class="d-block small text-body-secondary" title="Stocks / bonds / cash">{{ $account->mix->shorthand() }}</span>
                                    @else
                                        <span class="d-block small text-body-secondary fst-italic">Mix not stated</span>
                                    @endif
                                </td>
                                <td class="text-end stack-half" data-label="Expected return" data-sort-value="{{ (float) $account->resolvedReturn() }}">
                                    {{ rtrim(rtrim(number_format($account->resolvedReturn(), 4, '.', ''), '0'), '.') }}%
                                    @if ($account->resolvedReturn() <= 0)
                                        {{-- The projection falls back to simple addition at a zero
                                             rate, so it silently understates. Say so where the
                                             number is, not only in a nudge. --}}
                                        <span class="badge text-bg-warning ms-1" title="With no expected return the projection just adds up contributions.">no growth</span>
                                    @elseif ($account->resolvedReturn() > \App\Support\MarketAssumptions::ceiling())
                                        {{-- The ceiling argument, said where the number is. No mix
                                             of stocks, bonds and cash reaches this, so every figure
                                             resting on it is too high and nothing else looks wrong. --}}
                                        <span class="badge text-bg-warning ms-1" title="Higher than an all-stock portfolio is expected to earn, so no mix reaches it.">unreachable</span>
                                    @elseif ($account->overridesAllocation())
                                        {{-- A stated mix that the typed rate is beating. Not wrong,
                                             but it is the rate that wins, and that should not be
                                             something the reader has to work out. --}}
                                        <span class="badge text-bg-secondary ms-1" title="Typed in, overriding what the mix on the left would work out to.">override</span>
                                    @endif
                                </td>
                                @if ($projection)
                                    <td class="text-end stack-half" data-label="Projected at retirement" data-sort-value="{{ \App\Support\Money::plain(collect($projection['per_account'])->firstWhere('id', $account->id)['future_value'] ?? 0) }}">
                                        <x-money :amount="collect($projection['per_account'])->firstWhere('id', $account->id)['future_value'] ?? 0" />
                                    </td>
                                @endif
                                <td class="text-end text-nowrap stack-actions">
                                    <button type="button" class="btn btn-sm btn-outline-primary"
                                            data-bs-toggle="modal" data-bs-target="#accountModal"
                                            data-mode="edit"
                                            data-id="{{ $account->id }}"
                                            data-name="{{ $account->name }}"
                                            data-balance="{{ $account->balance }}"
                                            data-contribution="{{ $account->monthly_contribution }}"
                                            data-match="{{ $account->employer_match_monthly }}"
                                            data-match-rate="{{ rtrim(rtrim($account->employer_match_rate_pct, '0'), '.') }}"
                                            data-tax="{{ $account->tax_treatment->value }}"
                                            data-return="{{ $account->expected_return_pct }}"
                                            data-mix="{{ $account->mix?->shorthand() }}"
                                            data-ledger="{{ $account->account_id }}"
                                            data-category="{{ $account->category_id }}">Edit</button>
                                    <form class="d-inline" method="post" action="{{ route('retirement.accounts.destroy', $account) }}"
                                          data-confirm="Remove this account?">
                                        @csrf @method('DELETE')
                                        <button type="submit" class="btn btn-sm btn-outline-danger">Remove</button>
                                    </form>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
    @if ($accounts->isNotEmpty())
        <div class="card-footer text-body-secondary small">
            Contributions here are what the Overview's slider starts from, and raising it funds each
            account in the proportion it is funded today. An employer match is worked out from
            what you put in, up to its limit, so it moves with the slider until the match is full. Naming the budget line that funds an
            account is what lets the Overview's contribution slider shade what you have budgeted
            for retirement.
        </div>
    @endif
</div>

@if ($unlinkedDeductions !== [])
    <div class="alert alert-info">
        Your budget takes {{ Arr::join($unlinkedDeductions, ', ', ' and ') }} out of your paycheck. If that pays
        into one of these accounts, edit the account and choose it under <strong>Funded by</strong>, so the
        Overview counts it as money you have already budgeted.
    </div>
@endif

@if ($unlinkedLedgers->isNotEmpty() && $unlinkedRetirement->isNotEmpty())
    @include('retirement.partials._unlinked-investments')
@endif

@include('retirement.partials._account-modal')
@endsection

@push('scripts')
<script type="module" @cspNonce>
document.getElementById('accountModal').addEventListener('show.bs.modal', (e) => {
    const trigger = e.relatedTarget;
    const isEdit = trigger.dataset.mode === 'edit';
    document.getElementById('accountModalTitle').textContent = isEdit ? 'Edit Account' : 'Add Account';
    document.getElementById('accountMethod').value = isEdit ? 'PUT' : 'POST';
    document.getElementById('accountForm').action = isEdit
        ? `/retirement-accounts/${trigger.dataset.id}`
        : '{{ route('retirement.accounts.store') }}';
    document.getElementById('accountName').value = isEdit ? trigger.dataset.name : '';
    document.getElementById('accountBalance').value = isEdit ? trigger.dataset.balance : '';
    document.getElementById('accountContribution').value = isEdit ? trigger.dataset.contribution : '0';
    document.getElementById('accountMatch').value = isEdit ? trigger.dataset.match : '0';
    document.getElementById('accountMatchRate').value = isEdit ? trigger.dataset.matchRate : '100';
    document.getElementById('accountTax').value = isEdit ? trigger.dataset.tax : 'pre_tax';
    // Blank rather than a default. A pre-filled 7 was the app handing every
    // new account a figure nobody chose, and on an *edit* a pre-filled derived
    // value would post straight back as an override — the derived-target rule's
    // lesson, which this field now inherits.
    document.getElementById('accountReturn').value = isEdit ? (trigger.dataset.return ?? '') : '';
    const shares = (isEdit ? (trigger.dataset.mix || '') : '').split('/');
    document.querySelectorAll('[data-allocation-share]').forEach((input, i) => {
        input.value = shares.length === 3 ? shares[i] : '';
    });
    const category = document.getElementById('accountCategory');
    if (category) category.value = isEdit ? (trigger.dataset.category || '') : '';
    document.getElementById('accountForm').dispatchEvent(new CustomEvent('allocation:refresh'));
    // After the fields above: a linked ledger states the balance, and a ledger
    // being added names the account too. See resources/js/retirement-ledger-link.js.
    document.getElementById('accountForm').dispatchEvent(new CustomEvent('ledger:open', {
        detail: { ledger: trigger.dataset.ledger || '', accountId: isEdit ? trigger.dataset.id : '', isNew: !isEdit },
    }));
});
</script>
@endpush

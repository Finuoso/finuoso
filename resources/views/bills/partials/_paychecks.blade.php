{{--
    Paychecks: bills whose money comes in, saved from a deposit in the ledger
    (the paycheck rule in docs/bills-rules.md). A card of their own, so no total
    on the page mixes money in with money out. Not drawn without one.
--}}
<div class="card mb-4">
    <div class="card-header section-head">
        <span class="toolbar-shrink">Paychecks</span>
        <x-help-link key="budgeting-your-paycheck" label="How paychecks work" collapse="sm" />
    </div>
    <div class="table-responsive">
        <table class="table table-hover mb-0 align-middle table-stack">
            <thead>
                <tr>
                    <th>Paycheck</th>
                    <th>Next payday</th>
                    <th class="text-end">Before deductions</th>
                    <th class="text-end">Take-home</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                @foreach ($paychecks as $row)
                    @php
                        $bill = $row['bill'];
                        $agenda = $row['agenda'];
                        $current = $agenda->current();
                        $answered = $agenda->answered;
                        $taken = $bill->lines->filter(fn ($line) => (float) $line->amount < 0);
                    @endphp
                    <tr>
                        <td>
                            {{ $bill->name }}
                            <x-note-badge :note="$bill->note" edit="#editBill{{ $bill->id }}" />
                            @if ($taken->isNotEmpty())
                                <div class="small text-muted">Taken out: {{ $taken->map(fn ($line) => ($line->category?->name ?? 'Uncategorized').' '.\Illuminate\Support\Number::currency(abs((float) $line->amount)))->implode(', ') }}</div>
                            @endif
                            @include('bills.partials._budgeted')
                        </td>
                        <td data-label="Next payday">
                            <div>
                                {{ $current->on->format('M j, Y') }}
                                @if ($agenda->unanswered)<span class="badge text-bg-warning">Not marked received</span>@endif
                            </div>
                            @if ($agenda->unanswered && $agenda->next)
                                <div class="small text-muted">Then {{ $agenda->next->on->format('M j, Y') }}</div>
                            @elseif ($current->moved())
                                <div class="small text-muted">Moved from {{ $current->scheduled->format('M j') }}</div>
                            @endif
                            @if ($answered)
                                <form class="small text-muted" method="post"
                                      action="{{ route('bills.dates.destroy', [$bill, $answered->due_on->toDateString()]) }}">
                                    @csrf @method('DELETE')
                                    {{ $answered->status === \App\Enums\BillDateStatus::Paid
                                        ? 'Received '.\Illuminate\Support\Number::currency((float) $answered->amount).' on '.$answered->paid_on->format('M j, Y')
                                        : 'Skipped '.$answered->due_on->format('M j, Y') }}
                                    @include('bills.partials._matched')
                                    <button type="submit" class="btn btn-link btn-sm p-0 align-baseline"
                                            aria-label="Undo the last answer for {{ $bill->name }}">Undo</button>
                                </form>
                                {{-- Offered and never applied: the ledger's own form opens with the lines
                                     filled in, and Cancel there leaves the deposit whole. --}}
                                @if ($taken->isNotEmpty() && $answered->transaction && ! $answered->transaction->transfer_id && $answered->transaction->splits->isEmpty() && $accounts->contains($answered->transaction->account_id))
                                    <a class="small" href="{{ route('ledger.index', [$answered->transaction->account_id, 'highlight' => $answered->transaction_id, 'breakdown' => $answered->transaction_id]) }}">Break it down</a>
                                @endif
                            @endif
                        </td>
                        <td class="text-end stack-half" data-label="Before deductions"><x-money :amount="$bill->gross()" /></td>
                        <td class="text-end stack-half" data-label="Take-home">
                            <div><x-money :amount="$current->amount" /></div>
                            <div class="small text-muted">{{ $bill->frequency->label() }}</div>
                        </td>
                        <td class="text-end stack-actions">
                            <button type="button" class="btn btn-sm btn-outline-success"
                                    data-bs-toggle="modal" data-bs-target="#billDateModal" data-direction="in"
                                    data-action="{{ route('bills.dates.update', [$bill, $current->scheduled->toDateString()]) }}"
                                    data-name="{{ $bill->name }}"
                                    data-due-label="{{ $current->on->format('F j, Y') }}"
                                    data-due="{{ $current->on->toDateString() }}"
                                    data-amount="{{ \App\Support\Money::plain($current->amount) }}">Mark received</button>
                            <button type="button" class="btn btn-sm btn-outline-primary" id="editBill{{ $bill->id }}"
                                    @include('bills.partials._edit-data')>Edit</button>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>

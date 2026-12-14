{{--
    Says so when a monthly commitment outruns what the budget can fund.

    Advisory only, the footing account-number-hint.js and TransferOfferVerdict
    both stand on: it never blocks a save or a recalculate. A plan that spends
    more than the budget holds is still a plan the user may mean to follow —
    what was missing was any screen saying so.

    Silent in three cases, and the third is the one that matters. No capacity
    (no debts); nothing over the ceiling; and a *blind* capacity — no budget
    tier at all. The payment-capacity rule is explicit that a ceiling built from
    `committed` alone claims the budget covers exactly the minimums, so a user
    who has budgeted nothing would otherwise be told every payment they make is
    unfunded. That is this feature's own failure mode, inverted.

    Takes: capacity (PaymentCapacity or null), monthly (float), and an optional
    subject naming what is over — the plan's name on a plan card, absent on the
    current course, where "this" is unambiguous.
--}}
@php($subject = $subject ?? null)

@if ($capacity && ! $capacity->blind() && $monthly > $capacity->fundedCeiling() + 0.005)
    {{-- Not $capacity->shortfall: that is the budget's gap against the
         minimums, and this is how far *this* commitment overruns the ceiling.
         Both appear in the same sentence below, so neither may borrow the
         other's name. --}}
    @php($overBy = $capacity->drawAt($monthly))
    @php($runway = $capacity->runwayMonths($monthly))
    @php($goalFree = $capacity->goalFreeMonths($monthly))

    <div class="alert alert-warning mt-3 mb-0">
        <strong>{{ $subject ? $subject.' costs' : 'This costs' }}
            <x-money :amount="$monthly" />/mo — <x-money :amount="$overBy" /> more than your budget
            funds.</strong>
        Your budget covers <x-money :amount="$capacity->fundedCeiling()" />/mo toward debt, counting the
        payments already committed, whatever the debt categories have left, and income budgeted to nothing.
        @if ($capacity->unlinkedMinimums > 0)
            {{-- The ceiling is the conservative reading, so say what it assumed:
                 a line that already pays these debts is invisible until they are
                 linked to it (the unlinked-line rule in docs/debt-rules.md). --}}
            That counts <x-money :amount="$capacity->unlinkedMinimums" />/mo of minimums on debts not
            linked to a budget category as paid out of income budgeted to nothing. If a budget line already
            pays them, <a href="{{ route('debt-advisor.debts') }}">link those debts to it</a> and this
            counts that line too.
        @endif
        @if ($capacity->shortfall > 0)
            {{-- Named rather than folded into the ceiling: the categories being
                 short is a fixable thing the reader can act on, and the ceiling
                 alone reads as "you simply do not earn enough". --}}
            The categories that pay these debts are budgeted
            <x-money :amount="$capacity->shortfall" />/mo below their minimums, so that much of what you
            already pay is coming out of income budgeted to nothing.
        @endif
        @if ($runway !== null)
            The difference comes out of savings, which covers it for about
            {{ $runway }} {{ Str::plural('month', $runway) }} at this rate.
            {{-- Which part of savings, where the two halves differ. Silent when
                 nothing is past a target: the whole draw is goal money and the
                 sentence above already said savings covers it, so a clause
                 reading "0 of those months are spare" adds a number and no
                 meaning. --}}
            @if ($goalFree !== null && $capacity->savingsPastTarget > 0)
                About <x-money :amount="$capacity->savingsPastTarget" /> of that is past your goal
                targets and covers the first {{ $goalFree }} {{ Str::plural('month', $goalFree) }};
                after that it is money a goal is still counting on.
            @endif
        @elseif ($capacity->savings !== null)
            The difference would have to come out of savings.
        @else
            Nothing in the budget or in a savings goal covers the difference.
        @endif
    </div>
@endif

{{--
    Opens all three debt-advisor tabs. There is no switcher here and there is
    not meant to be one: the insurance planner switches scenarios because a
    household carries several at once, while a user has exactly one set of
    debts. What varies is the plan, and choosing between plans is what the
    Plans tab is for.
--}}
<x-page-header
    title="Debt Advisor"
    lead="Calculate the best path out of debt and evaluate the payment options to lock in the lowest cost" />

<x-flash-errors />

@include('debts.partials._tabs')

{{-- debt-balances-stale, carried on every tab while it is Showing; see the
     composer in AppServiceProvider and GuidanceEvaluator::carried(). --}}
<x-guidance-nudge :nudge="$staleNudge" />

{{--
    "$X of $Y budgeted for N tracked months" and its bar: the year-to-date line the
    Tracking to Budget widget draws for Cash Out and Cash In, and the Category
    Spotlight draws for its one category. One definition, because the two
    copies had already drifted — the spotlight clamped its bar at 100% only, so
    a category netting a credit painted a negative width.

    The figures lead on their own line and the "for N tracked months" qualifier
    sits beneath in small type: as one sentence it wrapped at an arbitrary word
    in a narrow widget, and it is the least important part of the line.

    $label: bold lead-in, or null when the card header already names the
    subject. $verb: "budgeted" or "expected". $bar: false for a line with no
    bar (Cash In, where under-plan is not the warning it is for spending).
--}}
@props(['label' => null, 'actual', 'expected', 'months', 'verb' => 'budgeted', 'bar' => true, 'ariaLabel' => null])
@php($pct = $expected > 0 ? round(100 * $actual / $expected) : 0)
@php($tone = $pct <= 100 ? 'bg-success' : ($pct <= 110 ? 'bg-warning' : 'bg-danger'))
{{-- Clamped at both ends now that a year can net a credit: a negative would
     give an invalid width and an aria-valuenow outside this bar's own declared
     minimum. The clamp is on the *paint* only — the label keeps printing the
     true percentage, the convention the money component and the worksheet's
     Over/Under rows both follow. --}}
@php($barPct = max(0, min($pct, 100)))
<div {{ $attributes }}>
    <p class="mb-0">
        @if ($label)<strong>{{ $label }}</strong>@endif
        <x-money :amount="$actual" :precision="0" /> of <x-money :amount="$expected" :precision="0" />
    </p>
    {{-- "for N tracked months", not "through N months": the months are the
         ones that carry tracking (BudgetSummaryService::overTrackedMonths()),
         which need not be January onward, and "through 5 months" in December
         read as a calendar span. --}}
    <p class="small text-body-secondary mb-1">{{ $verb }} for {{ $months }}&nbsp;tracked {{ Str::plural('month', $months) }}</p>
    @if ($bar)
        <div class="progress" role="progressbar" aria-label="{{ $ariaLabel ?? $label }}"
             aria-valuenow="{{ $barPct }}" aria-valuemin="0" aria-valuemax="100">
            <div class="progress-bar {{ $tone }}" style="width: {{ $barPct }}%">{{ $pct }}%</div>
        </div>
    @endif
</div>

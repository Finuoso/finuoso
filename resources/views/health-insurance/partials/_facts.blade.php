{{-- "Plan year 2027 · 4 people · paid twice a month · 24% + 4.63% + FICA" --}}
@php($people = $comparison->members->count())
@php($rates = array_filter([
    (float) $comparison->federal_rate_pct > 0 ? rtrim(rtrim(number_format((float) $comparison->federal_rate_pct, 2), '0'), '.').'% federal' : null,
    (float) $comparison->state_rate_pct > 0 ? rtrim(rtrim(number_format((float) $comparison->state_rate_pct, 2), '0'), '.').'% state' : null,
    $comparison->fica_applies ? 'FICA' : null,
]))
<span class="text-muted">
    Plan year {{ $comparison->plan_year }}
    &middot; {{ $people }} {{ Str::plural('person', $people) }} covered
    &middot; paid {{ $comparison->pay_periods->adverb() }}
    &middot;
    @if ((float) $comparison->federal_rate_pct === 0.0 && (float) $comparison->state_rate_pct === 0.0)
        <span class="text-warning-emphasis">no tax rates set</span>
    @else
        {{ implode(' + ', $rates) }}
    @endif
</span>

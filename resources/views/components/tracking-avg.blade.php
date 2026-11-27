{{--
    One "Avg/mo" cell: this year's tracked figure per month actually tracked,
    tinted by whether that pace sits the bad way against the monthly budget.

    A component rather than three copies in _grid.blade.php — the category rows,
    each section's Total and each Summary row all print the same cell — and the
    rule it encodes is the Over/Under Budget row's judgment applied to a pace
    figure instead of a tracked month: "bad" is CashFlow::unfavorableWhenOver(),
    read from a diff rounded to cents before its sign is, and nothing to compare
    against (a category with no budget, or a section whose `?: null` collapsed a
    zero) prints untinted.

    Two ways it deliberately differs from the tracking-delta cell beside it: the
    figure is unsigned, because an average is a level rather than a gap; and its
    no-data state is an untinted em dash rather than a muted one, because a row
    with nothing tracked yet has nothing to say rather than something neutral to
    say.

    The JS half is paintAvgCell() in resources/js/tracking-totals.js, which
    repaints this cell after an autosave. The two data attributes below are how
    the server stays the single definition of the target and of
    unfavorableWhenOver(); the JS supplies only the new average. data-target is
    empty for both no-target cases, tracking-delta's own convention.
--}}
@props(['flow', 'avg', 'target' => null])

@php($noTarget = $avg === null || $target === null || (float) $target === 0.0)
@php($diff = $noTarget ? 0.0 : round((float) $avg - (float) $target, 2))
@php($bad = $noTarget ? null : ($flow->unfavorableWhenOver() ? $diff > 0 : $diff < 0))

<td data-tracking-avg
    data-unfavorable-when-over="{{ $flow->unfavorableWhenOver() ? '1' : '0' }}"
    data-target="{{ $target === null ? '' : $target }}"
    {{ $attributes->class(['text-end', 'text-danger' => $bad === true, 'text-success' => $bad === false]) }}>
    @if ($avg === null)
        &mdash;
    @else
        <x-money :amount="$avg" />
    @endif
</td>

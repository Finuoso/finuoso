{{--
    One "vs Budget" cell for single-month mode: how a tracked figure sits against
    its monthly target, signed and tinted by which direction is the bad one.

    A component rather than three copies in _grid.blade.php, because the rule it
    encodes is subtle enough to want stating once: "bad" is
    CashFlow::unfavorableWhenOver() — over is bad for spending, under is bad for
    earning and for moving money into savings — and an untracked cell is "not
    answered yet" rather than "zero", the same convention the Over/Under Budget
    rows and BudgetVarianceService follow. Without that, an un-filled-in month
    would paint every income row red.

    The JS half is paintDelta() in resources/js/tracking-totals.js, which repaints
    this cell after an autosave. The three data attributes below are how the
    server stays the single definition of the target and of
    CashFlow::unfavorableWhenOver() — the JS supplies only what actually changes,
    the new figure and whether it is tracked at all. data-target is empty for
    both no-target cases: a category with no budget, and a section whose `?: null`
    collapsed a zero.
--}}
@props(['flow', 'actual', 'target', 'tracked' => true])

@php($noTarget = $target === null || (float) $target === 0.0 || ! $tracked || $actual === null)
{{-- Rounded before its sign is read, for the reason the Over/Under row states. --}}
@php($diff = $noTarget ? 0.0 : round((float) $actual - (float) $target, 2))
@php($bad = $noTarget ? null : ($flow->unfavorableWhenOver() ? $diff > 0 : $diff < 0))

<td data-tracking-delta
    data-unfavorable-when-over="{{ $flow->unfavorableWhenOver() ? '1' : '0' }}"
    data-target="{{ $target === null ? '' : $target }}"
    class="text-end {{ $bad === null ? 'text-muted' : ($bad ? 'text-danger' : 'text-success') }}">
    @if ($bad === null)
        &mdash;
    @else
        {{ $diff >= 0 ? '+' : '−' }}<x-money :amount="abs($diff)" />
    @endif
</td>

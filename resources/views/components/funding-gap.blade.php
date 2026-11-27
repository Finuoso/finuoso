{{--
    Why the payment axis cannot fully say what a payment level costs the reader,
    and what would close it.

    Every word of it — the four states, their copy, their severity and the link
    that closes each one — lives on App\Enums\FundingGap and is decided once by
    PaymentCapacity::fundingGap(). This component exists so the *markup* is
    decided once too: it is rendered by the payment axis on both the Overview
    and the offer analyzer, and by the Debts tab's "Budgeted for debt" card,
    which used to write its own version of two of these states inline and had
    already drifted from the enum's wording.

    Renders nothing at all when there is no gap, which is the one state with
    nothing to report (a linked category that actually carries a budget), so
    callers need no @if of their own.

    $surface picks which of the two complete sets of copy on the enum to read —
    the same four states, said in the debt advisor's words or the retirement
    planner's. It is not a fragment plus a flag; see App\Enums\FundingSurface.

    Props: $gap (?App\Enums\FundingGap), $year (int),
    $surface (App\Enums\FundingSurface, default Debt).
--}}
@props(['gap' => null, 'year', 'surface' => \App\Enums\FundingSurface::Debt])

@if ($gap)
    <div {{ $attributes->class(['alert', $gap->alertClass(), 'small']) }}>
        {{ $gap->message($year, $surface) }}
        <a href="{{ route($gap->actionRoute($surface)) }}">{{ $gap->actionLabel($year, $surface) }}</a>.
    </div>
@endif

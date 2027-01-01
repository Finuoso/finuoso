{{--
    The word over a payoff date: "Debt-free", or "Targets met" when the run ended
    with a balance still owed.

    A debt with a balance target is finished, for the projection, the month it
    reaches the target, and it holds there paying its committed amount for as long
    as the reader keeps it — so the last such month is when the targets were met,
    not when anything was cleared. DebtPayoffCalculator reports what is still owed
    as held_balance; this component is the one place that decides the word from it,
    because there are eight screens naming that date and they had all said
    "debt-free". $held is that figure, 0 when no target is in play.

    $kept says loans kept to their regular payment are still running on that
    date, so the word is "Paid down by": everything else is clear, and those
    have end dates of their own.

    With $owed, it appends the amount still owed after the word — for the places
    with room for a second clause; the tiles carry it on their own line instead.
--}}
@props(['held' => 0, 'kept' => false, 'owed' => false, 'lower' => false])
@php
    $targets = (float) $held > 0.005;
    $word = $targets ? 'Targets met' : ($kept ? 'Paid down by' : 'Debt-free');
    $word = $lower ? lcfirst($word) : $word;
    $still = $targets && $owed
        ? ' ('.\Illuminate\Support\Number::currency((float) $held).' still owed)'
        : '';
@endphp
{{ $word.$still }}
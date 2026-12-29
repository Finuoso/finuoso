{{--
    The words saying whether the reports count a month, drawn inside an element
    that carries the state (attributes below). Both notes are always in the page
    and the .month-uncounted class picks one, so the browser flips a single class
    after a save, and sticky-head.js, which mirrors className onto its copy of the
    headings and never their text, stays right for free.

    The carrier needs: data-month-status, data-month, the class, the two titles,
    and data-not-started on a month no entry can make count yet. See
    paintMonthStatus() in resources/js/tracking-totals.js.
--}}
@props(['status'])

<span class="month-note month-note-uncounted">not counted</span>
@if ($status->current)
    <span class="month-note month-note-open">in progress</span>
@endif

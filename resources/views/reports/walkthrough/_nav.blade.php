{{-- Back and Next for the walk-through. A GET form, since the flow writes
     nothing: the month and the step are the whole of its state, so each screen
     is an address. The engine's partials work unchanged under GET — the hidden
     default button still comes first (docs/wizard-rules.md), and a pressed
     Back's own step still wins because it is sent after the hidden field. --}}
<form method="GET" action="{{ route('reports.budget.walkthrough', $walk->year) }}"
      class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    @unless ($step->isReview())
        @php($nextLabel = $step->next()->isReview() ? 'Next: what to do' : $step->nextLabel())
        @include('wizards._next-step', ['nextLabel' => $nextLabel])
    @endunless
    <input type="hidden" name="month" value="{{ $walk->month }}">
    @if ($step->isIntro())
        <span></span>
    @else
        @include('wizards._back')
    @endif
    @if ($step->isReview())
        <a href="{{ route('reports.budget.month', ['year' => $walk->year, 'month' => $walk->month]) }}" class="btn btn-primary">Finish</a>
    @else
        <button type="submit" class="btn btn-primary">{{ $nextLabel }}</button>
    @endif
</form>

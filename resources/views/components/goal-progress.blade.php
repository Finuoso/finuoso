{{-- One savings-goal progress bar, drawn from the model rather than from three
     copies of `min(1, max(0, actualProgress()))`.

     Over target the bar is full and splits at the target line: the funded share
     keeps the status color and the overage takes bg-info, with a hairline seam
     between them, while the label keeps printing the real percentage. The split
     widths and the rounding that guarantees they sum to 100 belong to
     SavingsGoal::progressSegments(); nothing here recomputes them.

     `slim` is the dashboard-widget variant: 8px and no label, because there is
     no room for type in 8px. Height is a class, not an inline style — Bootstrap
     redeclares --bs-progress-height on each inner .progress, so an inherited or
     inline value never reaches the segments.

     aria-valuemax moves with the figure, so a 127% bar is not reported as a
     127-of-100 impossibility. --}}
@props(['goal', 'slim' => false])

@php($segments = $goal->progressSegments())

<div {{ $attributes->merge(['class' => 'progress-stacked'.($slim ? ' goal-progress-sm' : '')]) }}>
    <div class="progress" role="progressbar"
         aria-label="{{ $goal->name }} progress"
         aria-valuenow="{{ $segments['percent'] }}"
         aria-valuemin="0"
         aria-valuemax="{{ max(100, $segments['percent']) }}"
         style="width: {{ $segments['funded'] }}%">
        <div class="progress-bar {{ $goal->status()->barClass() }}">@unless ($slim){{ $segments['percent'] }}%@endunless</div>
    </div>
    @if ($segments['overage'] > 0)
        <div class="progress goal-progress-overage" style="width: {{ $segments['overage'] }}%">
            <div class="progress-bar bg-info"></div>
        </div>
    @endif
</div>

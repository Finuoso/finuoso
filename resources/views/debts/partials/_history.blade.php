{{--
    "How you've been doing" — the debt Overview's history card, from
    App\Support\DebtHistory. Stated, never graded: a muted line in the text
    color rather than red or green, the sentences the history writes, and the
    two things that move the line. Expects $history (?DebtHistory).

    With no history yet the card still renders, as the pointer to what builds
    one: a balance updated now is a point on this line next month.
--}}
<div class="card mb-4" data-debt-history>
    <div class="card-header">How you've been doing</div>
    <div class="card-body">
        @if ($history)
            <div class="d-flex flex-wrap align-items-center gap-3">
                <x-sparkline :points="$history->series()" :width="200" :height="40"
                             class="text-body-secondary flex-shrink-0"
                             :label="'What you owe each month from '.$history->points[0]['label'].' to '.$history->points[count($history->points) - 1]['label']" />
                <div class="flex-grow-1">
                    @foreach ($history->sentences() as $sentence)
                        <p class="mb-1">{{ $sentence }}</p>
                    @endforeach
                </div>
            </div>
            <p class="small text-body-secondary mt-2 mb-0">
                Two things move this line: what goes toward the debts each month, and what goes on the cards.
            </p>
        @else
            <p class="mb-0 text-body-secondary">
                Your history builds as you update your balances: each update is a point on this line.
                <a class="text-nowrap" href="{{ route('balances.index') }}">Update your balances &rarr;</a>
            </p>
        @endif
    </div>
</div>

{{--
    The year's total against its plan: three figures, the fill-and-split bar the
    savings goals draw past their target, and one line saying where it stands.
    Going over is allowed (the over-plan rule), so over reads amber and never red,
    and the two moves offered for it apply nothing on their own.

    Every node a save can change carries a data-giving hook; giving.js writes the
    server's GivingSummary into them and computes nothing itself.
--}}
@php($s = $summary)
<div class="card mb-4" data-giving-summary data-state="{{ $s->state() }}">
    <div class="card-body">
        <div class="row text-center g-3 mb-3">
            <div class="col-4">
                <div class="text-muted small">Planned</div>
                <div class="fs-4 fw-semibold" data-giving="pool">@if ($s->hasPlan())<x-money :amount="$s->pool" :precision="0" />@else&mdash;@endif</div>
                @if ($s->hasPlan())
                    <div class="text-muted small"><x-money :amount="$s->pool / 12" :precision="0" /> a month</div>
                @endif
            </div>
            <div class="col-4">
                <div class="text-muted small">Allocated</div>
                <div class="fs-4 fw-semibold" data-giving="allocated"><x-money :amount="$s->allocated" :precision="0" /></div>
                <div class="text-muted small" data-giving="percent-of-pool">@if ($s->percentOfPool() !== null){{ $s->percentOfPool() }}% of plan @endif</div>
            </div>
            <div class="col-4">
                <div class="text-muted small" data-giving="remainder-label">{{ $s->over() > 0 ? 'Over plan by' : 'Unallocated' }}</div>
                <div @class(['fs-4', 'fw-semibold', 'text-warning-emphasis' => $s->over() > 0]) data-giving="remainder">
                    @if ($s->hasPlan())<x-money :amount="$s->over() > 0 ? $s->over() : $s->unallocated()" :precision="0" />@else&mdash;@endif
                </div>
            </div>
        </div>

        @if ($s->hasPlan())
            <div class="progress-stacked" data-giving="bar">
                <div class="progress" role="progressbar" aria-label="Allocated against plan"
                     aria-valuenow="{{ $s->percentOfPool() ?? 0 }}" aria-valuemin="0"
                     aria-valuemax="{{ max(100, $s->percentOfPool() ?? 0) }}"
                     style="width: {{ $s->bar['fill'] }}%" data-giving="bar-fill">
                    <div class="progress-bar bg-success"></div>
                </div>
                <div class="progress goal-progress-overage" style="width: {{ $s->bar['overage'] }}%" data-giving="bar-overage">
                    <div class="progress-bar bg-warning"></div>
                </div>
            </div>
        @endif

        <p class="mb-0 mt-3 text-center" data-giving="sentence">
            @switch($s->state())
                @case('no-plan')
                    No plan for {{ $year }} yet. <a href="{{ route('giving.amount', $year) }}">Decide how much to give</a> and the causes below will be measured against it.
                    @break
                @case('empty')
                    Nothing allocated yet. Add the causes you give to and split your plan across them.
                    @break
                @case('under')
                    <x-money :amount="$s->unallocated()" :precision="0" /> of your plan is not given to a cause yet.
                    @break
                @case('full')
                    Your plan is fully allocated.
                    @break
                @case('over')
                    You have allocated <x-money :amount="$s->over()" :precision="0" /> more than you planned. That is fine &mdash; it is your call &mdash; but your budget only counts the plan.
                    @break
            @endswitch
        </p>
        <p @class(['mb-0', 'mt-1', 'text-center', 'small', 'text-warning-emphasis', 'd-none' => ! $s->percentagesExceedPool()]) data-giving="percent-warning">
            Your percentages alone add up to <span data-giving="percent-sum">{{ rtrim(rtrim(number_format($s->percentSum, 2), '0'), '.') }}</span>% of the plan.
        </p>

        @if ($plan)
            @include('giving.partials._over-moves')
        @endif
    </div>
</div>

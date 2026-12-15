@if ($data['missing'])
    {{-- Two ways to get here and they are not the same news: a deleted goal is
         gone, a finished one is history the widget is now pointing at. Saying
         "no longer exists" over a goal the reader finished last week is the
         confident wrong answer, and the second branch costs nothing. Either way
         the fix is the same: point the widget at another goal. --}}
    @include('dashboard.widgets._empty', [
        'message' => $data['finished']
            ? $data['goal']->name.' is finished.'
            : 'This savings goal no longer exists.',
        'action' => 'Choose another goal',
        'choose' => true,
    ])
@else
    <div class="card-body">
        @php($goal = $data['goal'])
        @php($status = $goal->status())
        <div class="d-flex justify-content-between small">
            <span><x-money :amount="$data['current']" :precision="0" /> of <x-money :amount="$goal->target_amount" :precision="0" /></span>
            <span class="text-nowrap {{ $status->textClass() }}">{{ $status->label() }}</span>
        </div>
        <x-goal-progress :goal="$goal" class="mb-3" />
        {{-- Driven off the status, not off `remaining > 0`, which is the branch
             that used to print "Goal fully funded" under an "On track" badge.
             Funded first: an ongoing goal past its target is both, and the
             deadline copy has nothing to say about a goal that is finished. --}}
        @if ($status === \App\Enums\SavingsGoalStatus::FullyFunded)
            <p class="text-success mb-0">Target reached. Anything you add from here is over the line.</p>
        @elseif ($goal->isOngoing())
            <p class="mb-0">
                <x-fit>
                    <strong><x-money :amount="$data['remaining']" :precision="0" /></strong> to go.
                    No target date on this one, so it is measured against the amount alone.
                    <x-slot:compact><strong><x-money :amount="$data['remaining']" :precision="0" /></strong> to go &middot; no target date</x-slot:compact>
                </x-fit>
            </p>
        @else
            <p class="mb-1"><strong><x-money :amount="$data['remaining']" :precision="0" /></strong> to go by
                {{ str_replace(' ', "\u{00A0}", $goal->target_date->format('M Y')) }}</p>
            @if ($data['monthly_needed'] !== null)
                <p class="mb-0">
                    <x-fit>
                        Save <strong><x-money :amount="$data['monthly_needed']" :precision="0" /></strong>/mo
                        over the next {{ $data['months_left'] }}&nbsp;{{ Str::plural('month', $data['months_left']) }}
                        <x-slot:compact>Save <strong><x-money :amount="$data['monthly_needed']" :precision="0" /></strong>/mo &middot; {{ $data['months_left'] }}&nbsp;mo</x-slot:compact>
                    </x-fit>
                </p>
                @if ($data['funding']?->isShort())
                    {{-- The savings page's sentence, whole dollars. --}}
                    <p class="mb-0 mt-1 small text-warning-emphasis" data-goal-funding>
                        <x-fit>{{ $data['funding']->sentence(0) }}<x-slot:compact>{{ $data['funding']->compact() }}</x-slot:compact></x-fit>
                    </p>
                @endif
            @else
                <p class="mb-0 text-muted">The target date has passed.</p>
            @endif
        @endif
    </div>
    <div class="card-footer text-end">
        <a href="{{ route('savings-goals.index') }}">All goals &raquo;</a>
    </div>
@endif

@php($goals = $data['goals'])
@if ($goals->isNotEmpty())
    <div class="card-body">
        <p class="mb-3"><x-goal-status-summary :goals="$goals" /></p>
        @foreach ($goals->take(4) as $goal)
            @php($status = $goal->status())
            <div class="d-flex justify-content-between gap-2 small">
                <span class="text-truncate" title="{{ $goal->name }}">{{ $goal->name }}</span>
                {{-- An ongoing goal has no trend to report, so its row says what is left. --}}
                @if ($status === \App\Enums\SavingsGoalStatus::NotFullyFunded)
                    <span class="text-nowrap {{ $status->textClass() }}"><x-fit>{{ $status->label() }} &middot; <x-money :amount="$goal->remainingAmount()" :precision="0" /> to go<x-slot:compact><x-money :amount="$goal->remainingAmount()" :precision="0" /> to go</x-slot:compact></x-fit></span>
                @else
                    <span class="text-nowrap {{ $status->textClass() }}">{{ $status->label() }}</span>
                @endif
            </div>
            <x-goal-progress :goal="$goal" slim class="mb-2" />
        @endforeach
    </div>
    <div class="card-footer text-end">
        <a href="{{ route('savings-goals.index') }}">All goals &raquo;</a>
    </div>
@else
    @include('dashboard.widgets._empty', [
        'message' => 'No savings goals yet.',
        'action' => 'Create a goal',
        'href' => route('savings-goals.index'),
    ])
@endif

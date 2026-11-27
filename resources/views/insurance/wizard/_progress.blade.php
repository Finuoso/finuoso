{{-- "Step 2 of 7" and a bar. Counts every screen including the intro and the
     review, because that is what the reader is clicking through — counting only
     the kind steps would fill the bar one screen before the flow ends. --}}
<div class="mb-4">
    <div class="d-flex justify-content-between align-items-center small text-body-secondary mb-1">
        <span>Step {{ $step->number() }} of {{ $step->total() }}</span>
        <a href="{{ route('life-insurance.needs', $scenario->id) }}">Leave setup</a>
    </div>
    <div class="progress" role="progressbar" aria-label="Setup progress"
         aria-valuenow="{{ $step->number() }}" aria-valuemin="1" aria-valuemax="{{ $step->total() }}">
        <div class="progress-bar" style="width: {{ $step->percent() }}%"></div>
    </div>
</div>

{{-- "Step 2 of 7" and a bar, for any guided flow. Counts every screen including
     the intro and the review (WizardStep::number()), because that is what the
     reader is clicking through. $leaveUrl is where leaving goes; nothing has
     been saved, so leaving costs nothing and needs no confirmation. --}}
<div class="mb-4">
    <div class="d-flex justify-content-between align-items-center small text-body-secondary mb-1">
        <span>Step {{ $step->number() }} of {{ $step->total() }}</span>
        <a href="{{ $leaveUrl }}">{{ $leaveLabel ?? 'Leave setup' }}</a>
    </div>
    <div class="progress" role="progressbar" aria-label="{{ $progressLabel ?? 'Setup progress' }}"
         aria-valuenow="{{ $step->number() }}" aria-valuemin="1" aria-valuemax="{{ $step->total() }}">
        <div class="progress-bar" style="width: {{ $step->percent() }}%"></div>
    </div>
</div>

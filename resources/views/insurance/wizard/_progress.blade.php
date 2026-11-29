{{-- The shared wizard progress bar, leaving to the needs grid. --}}
@include('wizards._progress', ['leaveUrl' => route('life-insurance.needs', $scenario->id)])

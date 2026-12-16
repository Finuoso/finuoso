{{-- The shared wizard progress bar. Leaving goes back to the Plans tab, where
     the analyzer is reached from; nothing has been saved, so it costs nothing. --}}
@include('wizards._progress', [
    'leaveUrl' => route('debt-plans.index'),
    'leaveLabel' => 'Back to plans',
    'progressLabel' => 'Offer progress',
])

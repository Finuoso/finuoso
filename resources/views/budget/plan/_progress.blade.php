{{-- The shared wizard progress bar, leaving to Manage Budgets — where the flow
     was started, and where the year is still absent since nothing is saved. --}}
@include('wizards._progress', [
    'leaveUrl' => route('budget.manage'),
    'leaveLabel' => 'Leave without saving',
    'progressLabel' => 'Planning progress',
])

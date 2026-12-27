{{-- The header and progress bar every first-run setup screen opens with.
     Leaving goes to the planner, where the Set up categories modal still
     offers the other two ways in; nothing has been written yet. $title is the
     intro's, which is where a new account is welcomed. --}}
<x-page-header :title="$title ?? 'Budget Planner'" lead="Set up categories, accounts and a first budget" />

@include('wizards._progress', [
    'leaveUrl' => route('budget.index'),
    'leaveLabel' => 'Leave setup',
    'progressLabel' => 'Setup progress',
])

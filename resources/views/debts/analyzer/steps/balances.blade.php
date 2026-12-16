@if ($unticked)
    <div class="alert alert-warning">Tick at least one balance to move.</div>
@endif
@include('debts.analyzer.fields._sources', ['bare' => true])

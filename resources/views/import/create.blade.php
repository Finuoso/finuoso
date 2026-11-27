@extends('layouts.app')

@section('title', 'Finuoso: Import Transactions')

@section('content')
<x-page-header title="Import Transactions">
    <p class="lead">Upload a CSV export from your bank into <strong>{{ $account->name }}</strong>.
        You'll map its columns and review every row before anything is saved.</p>
</x-page-header>

<x-flash-errors />

<div class="row justify-content-center">
    <div class="col-md-6">
        <div class="card">
            <div class="card-header">Upload CSV</div>
            <div class="card-body">
                <form method="post" action="{{ route('import.preview', $account) }}" enctype="multipart/form-data">
                    @csrf
                    <div class="mb-3">
                        <label class="form-label fw-bold" for="importFile">CSV file</label>
                        <input type="file" class="form-control" id="importFile" name="file" accept=".csv,.txt" required>
                        <div class="form-text">First row must be column headers. Up to
                            {{ \App\Services\CsvImportService::MAX_ROWS }} rows per file.</div>
                    </div>
                    <div class="d-flex justify-content-between">
                        <a class="btn btn-outline-secondary" href="{{ route('ledger.index', $account) }}">Back to Ledger</a>
                        <button type="submit" class="btn btn-primary">Continue to Preview</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>
@endsection

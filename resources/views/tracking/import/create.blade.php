@extends('layouts.app')

@section('title', 'Finuoso: Import Tracking Worksheet')

@section('content')
<x-page-header :title="'Import Tracking — '.$year">
    <p class="lead">Upload a CSV laid out like the worksheet: a <strong>Category</strong> column
        followed by <strong>Jan</strong> through <strong>Dec</strong>.</p>
</x-page-header>

<x-flash-errors />

<div class="row justify-content-center">
    <div class="col-md-7">
        <div class="card">
            <div class="card-header">Upload CSV</div>
            <div class="card-body">
                <form method="post" action="{{ route('tracking.import.preview', $year) }}" enctype="multipart/form-data">
                    @csrf
                    <div class="mb-3">
                        <label class="form-label fw-bold" for="importFile">CSV file</label>
                        <input type="file" class="form-control" id="importFile" name="file" accept=".csv,.txt" required>
                        <div class="form-text">
                            Categories are matched by name, so the easiest start is
                            <a href="{{ route('tracking.export', $year) }}">exporting {{ $year }}</a>
                            and editing that file.
                        </div>
                    </div>
                    <div class="alert alert-info py-2 small mb-3" role="note">
                        <strong>Blank cells are left alone.</strong> Only the months your file
                        actually fills in are written, so a partial file can't wipe the rest of
                        the year. An explicit <code>0</code> is stored as zero.
                    </div>
                    <div class="d-flex justify-content-between">
                        <a class="btn btn-outline-secondary" href="{{ route('tracking.index', ['year' => $year]) }}">Back to Worksheet</a>
                        <button type="submit" class="btn btn-primary">Continue to Preview</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>
@endsection

@extends('layouts.app')

@section('title', 'Finuoso: Settings — Restore from an export')

@section('content')
    {{-- The review between upload and confirm. Nothing is written until
         Restore is pressed: see the restore rule in docs/user-accounts.md. --}}
    <x-settings-layout title="Your data">
        @error('restore')
            <div class="alert alert-warning">{{ $message }}</div>
        @enderror

        <div class="card mb-4">
            <div class="card-header">Restore from an export</div>
            <div class="card-body">
                <p>
                    {{ collect([
                        'This file was exported',
                        $exportedOn ? "on {$exportedOn}" : null,
                        $preview['version'] ? "from Finuoso {$preview['version']}" : null,
                    ])->filter()->join(' ') }}.
                    It holds {{ number_format($total) }} {{ Str::plural('record', $total) }} to restore into this account.
                </p>

                @if ($preview['newer_app'])
                    <div class="alert alert-info">
                        It comes from a newer version of Finuoso than this one
                        ({{ config('finuoso.about.version') }}). Anything that version added and this one
                        does not have is left out.
                    </div>
                @endif

                <table class="table table-sm w-auto mb-3">
                    <thead>
                        <tr><th scope="col">Records</th><th scope="col" class="text-end">Count</th></tr>
                    </thead>
                    <tbody>
                        @foreach ($preview['restoring'] as $section => $count)
                            <tr>
                                <td>{{ ucfirst(App\Services\UserDataRestorer::label($section)) }}</td>
                                <td class="text-end">{{ number_format($count) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>

                @if ($preview['skipped'] !== [] || $preview['notes'] !== [] || $preview['unknown'] !== [])
                    <h3 class="h6">Not restored</h3>
                    <ul class="small text-body-secondary">
                        @foreach ($preview['skipped'] as $section => $skip)
                            <li><strong>{{ ucfirst(App\Services\UserDataRestorer::label($section)) }}</strong>
                                ({{ number_format($skip['count']) }}): {{ $skip['reason'] }}</li>
                        @endforeach
                        @if ($preview['held'] > 0)
                            <li>{{ trans_choice('{1} One bank transaction was waiting in held review. Your bank sends it again when you reconnect.|[2,*] :count bank transactions were waiting in held review. Your bank sends them again when you reconnect.', $preview['held']) }}</li>
                        @endif
                        @foreach ($preview['notes'] as $note)
                            <li>{{ $note }}</li>
                        @endforeach
                        @foreach ($preview['unknown'] as $section)
                            <li>{{ ucfirst(App\Services\UserDataRestorer::label($section)) }}: this version of Finuoso does not have them.</li>
                        @endforeach
                    </ul>
                @endif

                <p class="small text-body-secondary mb-0">
                    Your settings, dashboard and turned-on tools are replaced by the file's{{ isset($preview['restoring']['situation']) ? ', and so are your answers under Your situation' : '' }}.
                    A long ledger can take a minute to write; if anything goes wrong, nothing is written at all.
                </p>
            </div>
            <div class="card-footer d-flex flex-wrap justify-content-end gap-2">
                <form method="post" action="{{ route('settings.data.restore.destroy') }}">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="btn btn-outline-secondary">Cancel</button>
                </form>
                @if ($preview['blocked'])
                    <div class="alert alert-secondary mb-0 w-100 order-first">{{ $preview['blocked'] }}</div>
                @else
                    <form method="post" action="{{ route('settings.data.restore.store') }}" data-submit-once="Restoring…">
                        @csrf
                        <button type="submit" class="btn btn-primary">Restore {{ number_format($total) }} {{ Str::plural('record', $total) }}</button>
                    </form>
                @endif
            </div>
        </div>
    </x-settings-layout>
@endsection

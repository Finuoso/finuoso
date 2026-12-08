@extends('layouts.app')

@section('title', 'Finuoso: Set up — planning tools')

@section('content')
{{-- The optional tools this instance offers, every box unticked: a new account
     starts with the core only (docs/module-rules.md), so a tool is on only
     because it was ticked here. Each box rides as an explicit 0/1, the hidden 0
     first, as on the categories screen. --}}
@include('budget.setup._frame')

<form method="POST" action="{{ route('budget.setup.step') }}">
    @csrf
    @include('wizards._next-step')
    @include('wizards._carry', ['fields' => $carry])

    <h2 class="h5">Your planning tools</h2>
    <p class="text-body-secondary">The budget, the tracker and the planners for savings, debt and retirement
        are always here. These tools are extras: tick any you want in your menu. They stay off otherwise, and
        you can turn any of them on or off later in Settings → Tools.</p>

    <div class="card mb-3">
        <ul class="list-group list-group-flush">
            @foreach ($setup->modules as $key => $module)
                <li class="list-group-item">
                    <div class="form-check">
                        <input type="hidden" name="tools[{{ $key }}]" value="0">
                        <input class="form-check-input" type="checkbox" name="tools[{{ $key }}]" value="1"
                               id="tool-{{ $key }}" @checked($state['tools'][$key])>
                        <label class="form-check-label fw-semibold" for="tool-{{ $key }}">{{ $module->label() }}</label>
                        <div class="small text-body-secondary">{{ $module->description() }}</div>
                        <x-help-link :key="$module->helpKey()" label="About this tool" class="btn-sm p-0" />
                    </div>
                </li>
            @endforeach
        </ul>
    </div>

    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 my-4">
        @include('wizards._back')
        <button type="submit" class="btn btn-primary">{{ $step->nextLabel() }}</button>
    </div>
</form>
@endsection

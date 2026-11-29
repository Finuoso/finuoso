@extends('layouts.app')

@section('title', 'Finuoso: Set up — categories')

@section('content')
{{-- The sample set, every category ticked. Each box rides as an explicit 0/1:
     the hidden 0 comes first and a ticked box's 1 after it, so PHP's last-wins
     reads an unticked box as 0 rather than as absent (docs/wizard-rules.md). --}}
@include('budget.setup._frame')

<form method="POST" action="{{ route('budget.setup.step') }}">
    @csrf
    @include('wizards._next-step')
    @include('wizards._carry', ['fields' => $carry])

    <h2 class="h5">Your categories</h2>
    <p class="text-body-secondary">Untick any that do not apply to you. Rename, add or regroup them on the
        planner afterwards; nothing here is final.</p>

    @foreach (App\Enums\CashFlow::cases() as $flow)
        @php $inFlow = collect($setup->categories)->filter(fn ($category) => $category['cash_flow'] === $flow); @endphp
        @continue($inFlow->isEmpty())
        <h3 class="h6 mt-3">{{ $flow->sectionHeading() }}</h3>
        <div class="row g-3 mb-2">
            @foreach ($inFlow->groupBy('group_name', preserveKeys: true) as $group => $categories)
                <div class="col-sm-6 col-lg-4">
                    <fieldset class="card h-100">
                        <legend class="card-header fs-6 fw-semibold mb-0">{{ $group }}</legend>
                        <div class="card-body py-2">
                            @foreach ($categories as $index => $category)
                                <div class="form-check">
                                    <input type="hidden" name="keep[{{ $index }}]" value="0">
                                    <input class="form-check-input" type="checkbox" name="keep[{{ $index }}]" value="1"
                                           id="keep{{ $index }}" @checked($state['keep'][$index])>
                                    <label class="form-check-label" for="keep{{ $index }}">{{ $category['name'] }}</label>
                                </div>
                            @endforeach
                        </div>
                    </fieldset>
                </div>
            @endforeach
        </div>
    @endforeach

    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 my-4">
        @include('wizards._back')
        <button type="submit" class="btn btn-primary">{{ $step->nextLabel() }}</button>
    </div>
</form>
@endsection

{{-- A budget line picker's options. Each carries its budget, so the live preview can answer for whichever is chosen. --}}
@foreach ($categories as $option)
    <option value="{{ $option->id }}" @selected($selected === $option->id)
            data-budget="{{ $budgets[$option->id] ?? '' }}">{{ $option->group_name }} &middot; {{ $option->name }}</option>
@endforeach

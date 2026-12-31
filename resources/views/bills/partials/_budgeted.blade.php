{{-- The budget says something else for this bill. A link to the item, where the
     reader may take the new figure; nothing here changes a budget. --}}
@foreach ($budgeted->get($bill->id, []) as $item)
    <div class="small"><a href="{{ route('budget.index', [$item->budget->year, 'itemize' => $item->budget->category_id]) }}">{{ $item->budget->category->name }} still budgets <x-money :amount="$item->amount" /> a year</a></div>
@endforeach

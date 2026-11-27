{{-- One year's budget-against-actual cell on Plan Accuracy. Expects $cell (or
     null), $flow, and the page's $tone and $signed closures. --}}
@if ($cell === null)
    <td class="text-end text-muted">&mdash;</td>
@elseif ($cell->verdict === 'unbudgeted')
    <td class="text-end">
        <x-money :amount="$cell->actual" />
        <div class="small text-secondary">no budget</div>
    </td>
@else
    <td class="text-end {{ $cell->verdict === 'on' ? 'text-secondary' : $tone($flow, $cell->diff) }}">
        {{ abs($cell->diff) < 1 ? 'on budget' : $signed($cell->diff) }}
        <div class="small text-secondary">{{ $cell->pct > 0 ? '+' : '' }}{{ $cell->pct }}%</div>
    </td>
@endif

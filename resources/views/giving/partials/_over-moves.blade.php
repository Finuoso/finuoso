{{--
    The two honest moves when the causes add up to more than the plan. Neither is
    taken for the reader: raising the plan makes it a fixed amount (said in the
    confirm), and scaling lists every row's new figure before anything is written.
    Rendered whatever the state, hidden until over, so an autosave that tips the
    year over can reveal them without a reload; a reload refreshes the list.
--}}
<div @class(['d-flex', 'flex-wrap', 'justify-content-center', 'gap-2', 'mt-3', 'd-none' => $summary->over() <= 0]) data-giving="over-moves">
    <form method="post" action="{{ route('giving.plan.raise', $year) }}"
          data-confirm="Raise your {{ $year }} plan to what you have allocated? It becomes a fixed amount rather than a share of income.">
        @csrf @method('PUT')
        <button type="submit" class="btn btn-sm btn-outline-primary">Raise the plan to match</button>
    </form>
    <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="modal" data-bs-target="#givingFitModal">
        Scale every cause to fit
    </button>
</div>

<div class="modal fade" id="givingFitModal" tabindex="-1" aria-hidden="true" aria-labelledby="givingFitTitle">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" method="post" action="{{ route('giving.fit', $year) }}">
            @csrf @method('PUT')
            <div class="modal-header">
                <h5 class="modal-title" id="givingFitTitle">Scale every cause to fit</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                @if ($fit === [])
                    <p class="mb-0">Save your changes and reopen this to see each cause's new figure.</p>
                @else
                    <p>Every cause keeps its share of the total, scaled down so the total lands on your plan of
                        <x-money :amount="$plan->pool_amount" :precision="0" />.</p>
                    <table class="table table-sm mb-2">
                        <thead><tr><th>Cause</th><th class="text-end">Now</th><th class="text-end">Becomes</th></tr></thead>
                        <tbody>
                            @foreach ($giving->causes as $cause)
                                @php($allocation = $giving->allocationFor($cause))
                                @continue($allocation === null || ! isset($fit[$allocation->id]))
                                @php($percent = $allocation->mode === \App\Enums\GivingAllocationMode::Percent)
                                <tr>
                                    <td>{{ $cause->name }}</td>
                                    <td class="text-end">@if ($percent){{ (float) $allocation->value }}%@else<x-money :amount="$allocation->value" />@endif</td>
                                    <td class="text-end">@if ($percent){{ $fit[$allocation->id] }}%@else<x-money :amount="$fit[$allocation->id]" />@endif</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                    <p class="small text-muted mb-0">Rounding to the cent can leave the total a few cents off the plan.</p>
                @endif
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary" @disabled($fit === [])>Scale them</button>
            </div>
        </form>
    </div>
</div>

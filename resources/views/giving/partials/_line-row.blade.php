{{-- One extra budget line. Also the template giving.js copies, with __i__ for its index. --}}
<div class="giving-line border rounded p-2 mb-2" data-giving-line-row>
    <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
        <select class="form-select giving-category flex-grow-1" name="lines[{{ $i }}][category_id]" aria-label="Another budget line" data-giving-line-category>
            <option value="">Choose a budget line</option>
            @include('giving.partials._line-options', ['selected' => (int) ($line['category_id'] ?? 0)])
        </select>
        <button type="button" class="btn btn-sm btn-outline-secondary ms-auto" data-giving-line-remove>Remove</button>
    </div>
    <div class="d-flex flex-wrap align-items-center gap-2">
        @include('giving.partials._line-share', [
            'rest' => false, 'label' => 'This line',
            'sourceName' => "lines[{$i}][source]", 'valueName' => "lines[{$i}][value]",
            'source' => $line['source'] ?? 'plan_share', 'value' => $line['value'] ?? '',
        ])
        <span class="ms-auto fw-semibold" data-giving-line-amount>&mdash;</span>
    </div>
</div>

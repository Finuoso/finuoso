{{-- One budget line of the How much table. Also the template giving.js copies, with __i__ for its index. --}}
<tr data-giving-line-row>
    <td>
        <select class="form-select" name="lines[{{ $i }}][category_id]" aria-label="Budget line" data-giving-line-category>
            <option value="">Choose a budget line</option>
            @foreach ($categories->groupBy('group_name') as $group => $options)
                <optgroup label="{{ $group }}">
                    @foreach ($options as $option)
                        <option value="{{ $option->id }}" @selected((int) ($row['category_id'] ?? 0) === $option->id)
                                data-budget="{{ $budgets[$option->id] ?? '' }}">{{ $option->name }}</option>
                    @endforeach
                </optgroup>
            @endforeach
        </select>
    </td>
    <td data-giving-takes data-label="Takes">
        <select class="form-select" name="lines[{{ $i }}][source]" aria-label="How much this line takes" data-giving-line-source>
            @foreach (\App\Enums\GivingLineSource::cases() as $case)
                <option value="{{ $case->value }}" @selected(($row['source'] ?? '') === $case->value)>{{ $case->label() }}</option>
            @endforeach
        </select>
        <div class="input-group mt-1" data-giving-line-figure>
            <span class="input-group-text" data-giving-unit="fixed">$</span>
            <input type="text" inputmode="decimal" class="form-control text-end" name="lines[{{ $i }}][value]" value="{{ $row['value'] ?? '' }}"
                   aria-label="Amount or percentage" data-giving-line-value>
            <span class="input-group-text" data-giving-unit="percent">%</span>
        </div>
    </td>
    <td class="text-end stack-half" data-label="In your budget" data-giving-line-budget>&mdash;</td>
    <td class="text-end stack-half fw-semibold" data-label="Planned" data-giving-line-amount>&mdash;</td>
    <td class="text-end">
        <button type="button" class="btn btn-sm btn-outline-secondary" data-giving-line-remove>Remove</button>
    </td>
</tr>

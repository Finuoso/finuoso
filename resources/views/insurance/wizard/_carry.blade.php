{{-- Every row the wizard is holding, as hidden fields.

     This is the whole of the flow's state: there is no session key and no draft
     table, the BackfillController estimate → review arrangement. Rows belonging
     to the step currently on screen are rendered as real inputs by the step's
     own view and are excluded here by $skip, so a field is never posted twice —
     the second copy would win and would be the stale one.

     `checked` rides as an explicit 0/1 rather than as a checkbox's presence,
     because an unticked checkbox posts nothing and these are not on screen to be
     ticked. --}}
@foreach ($rows as $i => $row)
    @continue(isset($skip) && $row['kind'] === $skip)
    <input type="hidden" name="rows[{{ $i }}][name]" value="{{ $row['name'] }}">
    <input type="hidden" name="rows[{{ $i }}][kind]" value="{{ $row['kind']->value }}">
    <input type="hidden" name="rows[{{ $i }}][amount]" value="{{ $row['amount'] }}">
    <input type="hidden" name="rows[{{ $i }}][growth_pct]" value="{{ $row['growth_pct'] }}">
    <input type="hidden" name="rows[{{ $i }}][link]" value="{{ $row['link']?->value }}">
    <input type="hidden" name="rows[{{ $i }}][link_id]" value="{{ $row['link_id'] }}">
    <input type="hidden" name="rows[{{ $i }}][source]" value="{{ $row['source'] }}">
    <input type="hidden" name="rows[{{ $i }}][prompt]" value="{{ $row['prompt'] }}">
    <input type="hidden" name="rows[{{ $i }}][checked]" value="{{ $row['checked'] ? 1 : 0 }}">
@endforeach

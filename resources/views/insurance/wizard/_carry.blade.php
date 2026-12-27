{{-- Every row the wizard is holding, as hidden fields — the needs analysis's
     side of the shared carry (wizards/_carry, App\Wizards\Carry).

     Rows belonging to the step currently on screen are rendered as real inputs
     by the step's own view and are excluded here by $skip, so a field is never
     posted twice — the second copy would win and would be the stale one.

     `checked` rides as an explicit 0/1 rather than as a checkbox's presence,
     because an unticked checkbox posts nothing and these are not on screen to be
     ticked. Keys are kept, so row 7 comes back as rows[7]. --}}
@include('wizards._carry', ['fields' => App\Wizards\Carry::fields('rows', collect($rows)
    ->reject(fn ($row) => isset($skip) && $row['kind'] === $skip)
    ->map(fn ($row) => [
        'name' => $row['name'],
        'kind' => $row['kind']->value,
        'amount' => $row['amount'],
        'growth_pct' => $row['growth_pct'],
        'apr_pct' => $row['apr_pct'],
        'monthly_payment' => $row['monthly_payment'],
        'link' => $row['link']?->value,
        'link_id' => $row['link_id'],
        'source' => $row['source'],
        'prompt' => $row['prompt'],
        'checked' => $row['checked'] ? 1 : 0,
    ])->all())])

{{-- One row of the guided needs analysis, as inputs: $i is its key in rows[], and
     $row its values. The step draws one per row and one more, blank, as the
     template "Add a row" clones. --}}
@php($terms = $row['kind'] === App\Enums\InsuranceLineItemKind::Liability && ! $row['link'])
<div class="wizard-row">
    <div class="form-check mb-2">
        {{-- The 0 before it is what makes an unticked box post a value: a bare
             checkbox posts nothing when off, and the row would then read as
             ticked from its seed on the way back. --}}
        <input type="hidden" name="rows[{{ $i }}][checked]" value="0">
        <input class="form-check-input" type="checkbox" value="1"
               name="rows[{{ $i }}][checked]" id="row{{ $i }}check"
               @checked($row['checked'])>
        <label class="form-check-label fw-semibold" for="row{{ $i }}check">
            Include this
        </label>
    </div>

    <input type="hidden" name="rows[{{ $i }}][kind]" value="{{ $row['kind']->value }}">
    <input type="hidden" name="rows[{{ $i }}][link]" value="{{ $row['link']?->value }}">
    <input type="hidden" name="rows[{{ $i }}][link_id]" value="{{ $row['link_id'] }}">
    <input type="hidden" name="rows[{{ $i }}][source]" value="{{ $row['source'] }}">
    <input type="hidden" name="rows[{{ $i }}][prompt]" value="{{ $row['prompt'] }}">

    <div class="row g-2">
        <div class="col-12 {{ $terms ? 'col-md-7 col-lg-4' : 'col-md-5' }}">
            <label class="form-label small" for="row{{ $i }}name">Name</label>
            <input type="text" class="form-control" id="row{{ $i }}name"
                   name="rows[{{ $i }}][name]" maxlength="60" value="{{ $row['name'] }}">
        </div>

        <div class="col-7 {{ $terms ? 'col-md-5 col-lg-3' : 'col-md-4' }}">
            <label class="form-label small" for="row{{ $i }}amount">
                {{ $row['kind'] === App\Enums\InsuranceLineItemKind::Liability ? 'Balance today' : 'Amount in the first year' }}
            </label>
            <div class="input-group">
                <span class="input-group-text">$</span>
                <input type="text" inputmode="decimal" class="form-control money-input"
                       id="row{{ $i }}amount" name="rows[{{ $i }}][amount]"
                       value="{{ $row['amount'] }}"
                       @if ($row['link']) readonly @endif>
            </div>
        </div>

        {{-- Growth is hidden for exactly the rows the writer would discard it
             for (a liability, or anything linked) rather than being shown and
             ignored. Same rule the line-item modal follows. --}}
        @if ($row['kind'] !== App\Enums\InsuranceLineItemKind::Liability && ! $row['link'])
            <div class="col-5 col-md-3">
                <label class="form-label small" for="row{{ $i }}growth">Growth</label>
                <div class="input-group">
                    <input type="text" inputmode="decimal" class="form-control"
                           id="row{{ $i }}growth" name="rows[{{ $i }}][growth_pct]"
                           value="{{ $row['growth_pct'] }}">
                    <span class="input-group-text">%</span>
                </div>
            </div>
        @else
            <input type="hidden" name="rows[{{ $i }}][growth_pct]" value="{{ $row['growth_pct'] }}">
        @endif

        {{-- A debt that is nowhere else in the app is paid down by its own
             terms, or carried flat without them. A linked one follows its link. --}}
        @if ($terms)
            <div class="col-6 col-lg-2">
                <label class="form-label small" for="row{{ $i }}apr">Interest rate</label>
                <div class="input-group">
                    <input type="text" inputmode="decimal" class="form-control" id="row{{ $i }}apr"
                           name="rows[{{ $i }}][apr_pct]" value="{{ $row['apr_pct'] }}" placeholder="Optional">
                    <span class="input-group-text">%</span>
                </div>
            </div>
            <div class="col-6 col-lg-3">
                <label class="form-label small" for="row{{ $i }}payment">Monthly payment</label>
                <div class="input-group">
                    <span class="input-group-text">$</span>
                    <input type="text" inputmode="decimal" class="form-control money-input" id="row{{ $i }}payment"
                           name="rows[{{ $i }}][monthly_payment]" value="{{ $row['monthly_payment'] }}" placeholder="Optional">
                </div>
            </div>
        @endif
    </div>

    @if ($row['source'])
        <p class="small text-body-secondary mb-0 mt-2">{{ $row['source'] }}</p>
    @endif
    @if ($row['prompt'])
        <p class="small text-body-tertiary mb-0 mt-2">{{ $row['prompt'] }}</p>
    @endif
</div>

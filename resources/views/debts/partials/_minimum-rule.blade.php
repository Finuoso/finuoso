{{--
    The optional half of the payment question: what the card will *require*,
    as opposed to what you plan to pay.

    Collapsed, because most readers do not know it and the plan works without
    it — App\DebtPlanning\MinimumRule falls back to what the source balances
    already cost. Open, it offers the only two shapes issuers actually quote: a
    fixed amount, which is the deferred-interest store-card product, and a
    percentage of the balance with a dollar floor ("1% or $25, whichever is
    greater").

    @param $prefix  id prefix, so the transfer and new-borrowing fieldsets can
                    each carry a copy without colliding
--}}
<div class="mb-3">
    <button class="btn btn-link btn-sm p-0 collapse-toggle collapsed" type="button" data-bs-toggle="collapse"
            data-bs-target="#{{ $prefix }}MinRuleBlock" aria-expanded="false">
        What the card will actually require
    </button>
    <div class="collapse" id="{{ $prefix }}MinRuleBlock">
        <div class="row g-2 mt-1">
            <div class="col-12">
                <select class="form-select form-select-sm" data-minimum-rule
                        id="{{ $prefix }}MinRule" name="params[minimum_rule]">
                    <option value="none">Not sure — just use my planned payment</option>
                    <option value="fixed">A fixed amount every month</option>
                    <option value="percent">A percentage of the balance, with a floor</option>
                </select>
            </div>
            <div class="col-12" data-minimum-rule-fields="fixed" hidden>
                <label class="form-label mb-1" for="{{ $prefix }}MinFixed">Required each month</label>
                <div class="input-group input-group-sm"><span class="input-group-text">$</span>
                    <input type="text" inputmode="decimal" class="form-control money-input"
                           id="{{ $prefix }}MinFixed" name="params[minimum_fixed]"></div>
            </div>
            <div class="col-6" data-minimum-rule-fields="percent" hidden>
                <label class="form-label mb-1" for="{{ $prefix }}MinPct">Percent of balance</label>
                <div class="input-group input-group-sm">
                    <input type="number" step="0.01" min="0.01" max="100" class="form-control"
                           id="{{ $prefix }}MinPct" name="params[minimum_pct]" value="1">
                    <span class="input-group-text">%</span>
                </div>
            </div>
            <div class="col-6" data-minimum-rule-fields="percent" hidden>
                <label class="form-label mb-1" for="{{ $prefix }}MinFloor">But never less than</label>
                <div class="input-group input-group-sm"><span class="input-group-text">$</span>
                    <input type="text" inputmode="decimal" class="form-control money-input"
                           id="{{ $prefix }}MinFloor" name="params[minimum_floor]" value="25"></div>
            </div>
        </div>
        <div class="form-text">Worked out once, against the opening balance. The plan pays whichever is
            larger — this or what you planned.</div>
    </div>
</div>

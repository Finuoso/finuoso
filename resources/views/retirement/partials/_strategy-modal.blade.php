{{-- One modal serving both add and edit, per the modal form rule. The custom
     rate fields are toggled by the page's own module rather than rendered
     twice. --}}
<div class="modal fade" id="strategyModal" tabindex="-1" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <form class="modal-content" method="post" data-modal-form id="strategyForm" action="{{ route('retirement.strategies.store') }}">
            @csrf
            <input type="hidden" name="_method" id="strategyMethod" value="POST">
            <div class="modal-header">
                <h5 class="modal-title" id="strategyModalTitle">Add Strategy</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label fw-bold" for="strategyName">Name</label>
                    <input type="text" class="form-control" id="strategyName" name="name" maxlength="60" required
                           placeholder="e.g. Retire at 60, Steady growth">
                </div>

                {{-- Each preset's mix is a point on the glide path, so every option
                     below is quoted at *this reader's* distance from retiring — the
                     same figure the strategy card will show once saved. Without a
                     situation there is no horizon, so the labels fall back to the
                     at-retirement mix and the help text says the age part is not
                     known yet rather than quoting a number as if it were. --}}
                @php($currentMix = app(\App\Services\RetirementProjector::class)->blendedAllocation($accounts))
                @php($years = $plan ? \App\Support\Glidepath::yearsToRetirement($plan) : 0.0)
                <div class="mb-3">
                    <label class="form-label fw-bold" for="strategyProfile">Risk level</label>
                    <select class="form-select" id="strategyProfile" name="risk_profile" required>
                        @foreach ($profiles as $profile)
                            @php($preset = $profile->keepsCurrentMix() ? $currentMix : $profile->allocation($years))
                            <option value="{{ $profile->value }}" @selected($profile->keepsCurrentMix())>
                                {{-- Note the space before the closing directive: Blade matches a
                                     directive with \B, so an endif glued to a word character is
                                     left in the output as literal text and the if never closes. --}}
                                {{ $profile->label() }}@if ($preset !== null) — {{ $preset->shorthand() }}, {{ rtrim(rtrim(number_format($profile->keepsCurrentMix() ? app(\App\Services\RetirementProjector::class)->blendedReturn($accounts) : \App\Support\MarketAssumptions::returnFor($preset), 2, '.', ''), '0'), '.') }}% a year @endif
                            </option>
                        @endforeach
                    </select>
                    <div class="form-text">
                        <strong>Keep my current mix</strong> leaves your accounts invested as they are, so
                        the strategy changes only what you fill in below.
                        @if ($plan)
                            The presets are shown for someone your distance from retiring. Each preset holds more in
                            shares while retirement is far off and shifts toward bonds and cash as it
                            nears, so these figures move as you do — a preset is a path, not a fixed
                            mix.
                        @else
                            The presets are shown as they stand at retirement. Fill in your date of birth and target
                            age above and these shift to your own distance from retiring — each
                            preset holds more in shares while retirement is far off.
                        @endif
                        Run a simulation on the Overview to see what the bouncing does to the money.
                    </div>
                </div>

                <div id="strategyCustomFields" hidden>
                    {{-- A custom strategy says what it holds, exactly as an
                         account does, and both its return and its volatility
                         follow from that. It used to state a return and a
                         "spread" instead — a half-width left over from the band
                         the Monte Carlo fan replaced, which the simulation
                         quietly turned into a σ by multiplying by 3.3. See the
                         allocation rule in docs/retirement-rules.md. --}}
                    <x-allocation-input id-prefix="strategy" :optional="false"
                        help="What this strategy proposes holding while you are still contributing. The three must add up to 100." />
                    <x-allocation-input name="post_retirement_allocation" id-prefix="strategyPost"
                        legend="What it moves to at retirement"
                        help="Leave this blank to keep holding the mix above once the money starts coming out." />
                    <div class="row g-3 mb-3">
                        <div class="col-md-6">
                            <label class="form-label fw-bold" for="strategyExpected">Expected return</label>
                            <div class="input-group">
                                <input type="number" step="0.01" min="0" max="30" class="form-control"
                                    id="strategyExpected" name="expected_return_pct"
                                    data-return-check
                                    data-allocation-group="strategy"
                                    data-ceiling="{{ \App\Support\MarketAssumptions::ceiling() }}"
                                    {{-- The floor of the "possible, but only just" band, read at
                             this reader's own distance from retiring — the aggressive
                             mix is a point on a glide path now, not a fixed 8.5%. With
                             no situation stored there is no horizon, so it falls back
                             to the ceiling and only the impossible is flagged, which is
                             the one claim the app can still make. --}}
                        data-aggressive="{{ $plan ? \App\Support\MarketAssumptions::returnFor(\App\Enums\RiskProfile::Aggressive->allocation(\App\Support\Glidepath::yearsToRetirement($plan))) : \App\Support\MarketAssumptions::ceiling() }}"
                                    placeholder="Worked out from the mix above">
                                <span class="input-group-text">%</span>
                            </div>
                            {{-- Blank on purpose, the mix as its placeholder —
                                 the derived-target rule's lesson, inherited
                                 through the account modal. --}}
                            <div class="form-text" data-return-note>
                                Leave it blank and the mix above answers. Fill it in only to override that.
                            </div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-bold" for="strategyPostReturn">After retirement</label>
                            <div class="input-group">
                                <input type="number" step="0.01" min="0" max="30" class="form-control" id="strategyPostReturn" name="post_retirement_return_pct">
                                <span class="input-group-text">%</span>
                            </div>
                            <div class="form-text">Blank reads the after-retirement mix, or keeps the same rate.</div>
                        </div>
                    </div>
                </div>

                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label fw-bold" for="strategyAge">Retirement age</label>
                        <input type="number" class="form-control" id="strategyAge" name="retirement_age" min="30" max="100"
                               placeholder="{{ $plan?->target_retirement_age ?? 65 }}">
                        <div class="form-text">Blank uses the age on your situation.</div>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label fw-bold" for="strategyContribution">Suggested contribution</label>
                        <div class="input-group">
                            <span class="input-group-text">$</span>
                            <input type="text" inputmode="decimal" class="form-control money-input" id="strategyContribution" name="monthly_contribution">
                        </div>
                        <div class="form-text">
                            Shown as a marker on the Overview's slider. It does not pin the curve —
                            every strategy is drawn at the same contribution, which is what makes
                            two of them comparable.
                        </div>
                    </div>
                </div>

                <div class="mt-3">
                    <label class="form-label fw-bold" for="strategyNote">Note</label>
                    <textarea class="form-control" id="strategyNote" name="note" rows="2" maxlength="2000"></textarea>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Save</button>
            </div>
        </form>
    </div>
</div>

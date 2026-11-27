{{-- One kind of care for one person. The price is the billed (allowed) amount,
     stated once; a plan whose network negotiates a different rate gets its own
     below, and blank means "the same". --}}
<div class="modal fade" id="healthNeedModal" tabindex="-1" aria-hidden="true" data-bs-backdrop="static"
     data-store-url="{{ route('health-insurance.needs.store', $comparison) }}">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <form class="modal-content" method="post" data-modal-form id="healthNeedForm"
              action="{{ route('health-insurance.needs.store', $comparison) }}">
            @csrf
            <input type="hidden" name="_method" id="healthNeedMethod" value="POST">
            <div class="modal-header">
                <h5 class="modal-title" id="healthNeedModalTitle">Add Care</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="row">
                    <div class="col-md-4 mb-3">
                        <label class="form-label fw-bold" for="healthNeedMember">For</label>
                        <select class="form-select" id="healthNeedMember" name="member_id" required>
                            @foreach ($comparison->members as $member)
                                <option value="{{ $member->id }}">{{ $member->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-8 mb-3">
                        <label class="form-label fw-bold" for="healthNeedService">Kind of care</label>
                        <select class="form-select" id="healthNeedService" name="service" required>
                            @foreach (\App\Enums\HealthService::grouped() as $group => $services)
                                <optgroup label="{{ $group }}">
                                    @foreach ($services as $service)
                                        <option value="{{ $service->value }}">{{ $service->label() }}</option>
                                    @endforeach
                                </optgroup>
                            @endforeach
                        </select>
                    </div>
                </div>
                <div class="row">
                    <div class="col-md-8 mb-3">
                        <label class="form-label fw-bold" for="healthNeedName">Name</label>
                        <input type="text" class="form-control" id="healthNeedName" name="name" maxlength="60"
                               placeholder="e.g. Allergist, Lisinopril" required>
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label fw-bold" for="healthNeedCost">Billed cost each time</label>
                        <div class="input-group"><span class="input-group-text">$</span>
                            <input type="text" inputmode="decimal" class="form-control money-input" id="healthNeedCost" name="unit_cost" required></div>
                    </div>
                </div>
                <div class="form-text mt-n2 mb-3">
                    What the provider bills your insurer &mdash; the &ldquo;allowed amount&rdquo; on an Explanation of Benefits, or your
                    insurer's cost estimator &mdash; not what you paid. Each plan's rules work out your share.
                </div>
                <div class="row">
                    @foreach (\App\Enums\HealthUsageLevel::cases() as $level)
                        <div class="col-4 mb-3">
                            <label class="form-label fw-bold" for="healthNeed{{ $level->label() }}">Times, {{ strtolower($level->label()) }} year</label>
                            <input type="number" class="form-control" id="healthNeed{{ $level->label() }}"
                                   name="{{ $level->countColumn() }}" min="0" max="366" step="1" value="0" required>
                        </div>
                    @endforeach
                </div>
                @if ($comparison->plans->isNotEmpty())
                    <details class="mb-3" id="healthNeedPrices">
                        <summary class="small">Priced differently under some plans?</summary>
                        <div class="row mt-2">
                            @foreach ($comparison->plans as $plan)
                                <div class="col-md-4 mb-2">
                                    <label class="form-label small" for="healthNeedPrice{{ $plan->id }}">{{ $plan->name }}</label>
                                    <div class="input-group input-group-sm"><span class="input-group-text">$</span>
                                        <input type="text" inputmode="decimal" class="form-control money-input" id="healthNeedPrice{{ $plan->id }}"
                                               name="prices[{{ $plan->id }}]" placeholder="same" data-plan-price="{{ $plan->id }}"></div>
                                </div>
                            @endforeach
                        </div>
                    </details>
                @endif
                <div class="mb-1">
                    <label class="form-label fw-bold" for="healthNeedNote">Notes</label>
                    <textarea class="form-control" id="healthNeedNote" name="note" rows="2" maxlength="2000"></textarea>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Save</button>
            </div>
        </form>
    </div>
</div>

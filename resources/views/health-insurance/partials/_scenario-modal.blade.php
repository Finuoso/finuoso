{{-- One what-if event, written whole: the person it happens to, the care it
     brings and, optionally, how likely it is in a year. "Start from" fills the
     rows with a template's kinds of care and counts — never its prices, which
     stay blank and required (HealthScenarioTemplates). --}}
@if ($comparison->members->isNotEmpty())
    <div class="modal fade" id="healthScenarioModal" tabindex="-1" aria-hidden="true" data-bs-backdrop="static"
         data-store-url="{{ route('health-insurance.scenarios.store', $comparison) }}"
         data-templates="{{ json_encode(\App\Support\Data\HealthScenarioTemplates::all()) }}">
        <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
            <form class="modal-content" method="post" data-modal-form id="healthScenarioForm"
                  action="{{ route('health-insurance.scenarios.store', $comparison) }}">
                @csrf
                <input type="hidden" name="_method" id="healthScenarioMethod" value="POST">
                <div class="modal-header">
                    <h5 class="modal-title" id="healthScenarioModalTitle">Add What-if</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3" id="healthScenarioTemplateField">
                        <label class="form-label fw-bold" for="healthScenarioTemplate">Start from</label>
                        <select class="form-select" id="healthScenarioTemplate">
                            <option value="">Nothing &mdash; I&rsquo;ll add the care myself</option>
                            @foreach (\App\Support\Data\HealthScenarioTemplates::all() as $key => $template)
                                <option value="{{ $key }}">{{ $template['name'] }}</option>
                            @endforeach
                        </select>
                        <div class="form-text">A starting shape: the kinds of care it usually brings and a guess at how many. Change any count, and fill in what each is billed at.</div>
                    </div>
                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label class="form-label fw-bold" for="healthScenarioName">Name</label>
                            <input type="text" class="form-control" id="healthScenarioName" name="name" maxlength="60"
                                   placeholder="e.g. Sam breaks an arm" required>
                        </div>
                        <div class="col-md-3 mb-3">
                            <label class="form-label fw-bold" for="healthScenarioMember">Happens to</label>
                            <select class="form-select" id="healthScenarioMember" name="member_id" required>
                                @foreach ($comparison->members as $member)
                                    <option value="{{ $member->id }}">{{ $member->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-3 mb-3">
                            <label class="form-label fw-bold" for="healthScenarioChance">Chance a year</label>
                            <div class="input-group">
                                <input type="text" inputmode="decimal" class="form-control" id="healthScenarioChance" name="chance_pct" placeholder="optional">
                                <span class="input-group-text">%</span>
                            </div>
                        </div>
                    </div>
                    <div class="form-text mt-n2 mb-3">
                        The chance is used only by the Overview's simulation, which draws the event into that share of its years. Leave it
                        blank if you would rather not guess; the event still shows in the what-if table.
                    </div>
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-2">
                            <thead>
                                <tr>
                                    <th scope="col">Care</th>
                                    <th scope="col">Kind</th>
                                    <th scope="col" class="text-end">Billed each</th>
                                    <th scope="col" class="text-end">Times</th>
                                    <th scope="col"><span class="visually-hidden">Remove</span></th>
                                </tr>
                            </thead>
                            <tbody id="healthScenarioItems"></tbody>
                        </table>
                    </div>
                    <button type="button" class="btn btn-sm btn-outline-secondary mb-3" id="healthScenarioAddItem">+ Add care</button>
                    <template id="healthScenarioItemRow">
                        <tr data-scenario-item>
                            <td><input type="text" class="form-control form-control-sm" data-item="name" maxlength="60" required aria-label="Care"></td>
                            <td>
                                <select class="form-select form-select-sm" data-item="service" required aria-label="Kind of care">
                                    @foreach (\App\Enums\HealthService::grouped() as $group => $services)
                                        <optgroup label="{{ $group }}">
                                            @foreach ($services as $service)
                                                <option value="{{ $service->value }}">{{ $service->label() }}</option>
                                            @endforeach
                                        </optgroup>
                                    @endforeach
                                </select>
                            </td>
                            <td><div class="input-group input-group-sm"><span class="input-group-text">$</span>
                                <input type="text" inputmode="decimal" class="form-control money-input text-end" data-item="unit_cost" required aria-label="Billed each"></div></td>
                            <td><input type="number" class="form-control form-control-sm text-end" data-item="count" min="1" max="366" step="1" value="1" required aria-label="Times"></td>
                            <td class="text-end"><button type="button" class="btn btn-sm btn-link p-0 text-danger" data-remove-item aria-label="Remove this care"><x-icon-trash /></button></td>
                        </tr>
                    </template>
                    <div class="mb-1">
                        <label class="form-label fw-bold" for="healthScenarioNote">Notes</label>
                        <textarea class="form-control" id="healthScenarioNote" name="note" rows="2" maxlength="2000"></textarea>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary">Save</button>
                </div>
            </form>
        </div>
    </div>
@endif

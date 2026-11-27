{{-- What-if events: care that may or may not happen, built here and answered
     on the Overview ("If something happens"). Each is one person's, so it lands
     on their own deductible. See the what-if rule in
     docs/health-insurance-rules.md. --}}
@if ($comparison->members->isNotEmpty())
    <div class="card mb-4">
        <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
            <span>What if something happens?</span>
            <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#healthScenarioModal"
                    data-mode="new">Add What-if</button>
        </div>
        <div class="card-body">
            @if ($comparison->scenarios->isEmpty())
                <p class="text-muted mb-0">
                    A broken bone, a baby, a planned surgery: care you might need but did not count above. Add one and the Overview
                    shows what it would add under each plan. Give it a chance per year and the simulation there draws it into some
                    of its years.
                </p>
            @else
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <thead>
                            <tr>
                                <th scope="col">What if</th>
                                <th scope="col">Who</th>
                                <th scope="col" class="text-end">Billed</th>
                                <th scope="col" class="text-end">Chance a year</th>
                                <th scope="col"><span class="visually-hidden">Actions</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($comparison->scenarios as $scenario)
                                <tr>
                                    <td>
                                        <button type="button" class="btn btn-link p-0 text-start text-reset" data-bs-toggle="modal"
                                                data-bs-target="#healthScenarioModal" data-mode="edit" id="editHealthScenario{{ $scenario->id }}"
                                                data-scenario="{{ json_encode([
                                                    'id' => $scenario->id,
                                                    'chance_pct' => $scenario->chance_pct === null ? null : (float) $scenario->chance_pct,
                                                ] + $scenario->only(['member_id', 'name', 'items', 'note'])) }}">{{ $scenario->name }}</button>
                                        <x-note-badge :note="$scenario->note" edit="#editHealthScenario{{ $scenario->id }}" :label="'note for '.$scenario->name" />
                                        <div class="small text-muted">{{ collect($scenario->lines())->map(fn ($line) => $line['count'].' × '.$line['name'])->implode(', ') }}</div>
                                    </td>
                                    <td>{{ $scenario->member->name }}</td>
                                    <td class="text-end"><x-money :amount="$scenario->billed()" /></td>
                                    <td class="text-end">{{ $scenario->chance_pct === null ? '—' : rtrim(rtrim(number_format((float) $scenario->chance_pct, 2), '0'), '.').'%' }}</td>
                                    <td class="text-end">
                                        <form class="d-inline" method="post" action="{{ route('health-insurance.scenarios.destroy', $scenario) }}"
                                              data-confirm="Remove the what-if {{ $scenario->name }}?">
                                            @csrf @method('DELETE')
                                            <button type="submit" class="btn btn-sm btn-link p-0 text-danger" aria-label="Remove {{ $scenario->name }}"><x-icon-trash /></button>
                                        </form>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </div>
@endif

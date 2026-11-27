{{-- Who the care cost falls on: one bar per plan, one segment per person,
     read from each estimate's own receipt lines, so the segments add up to the
     strip's figure before any account pays. It is where an aggregate
     deductible shows — one person can carry most of a family's deductible
     under one plan and far less under another. Repainted from the server's
     answer after every saved count, like the strip. Only for two or more
     people: one person's bar is the strip's own number again. --}}
@if (! $result->isEmpty() && $comparison->members->count() >= 2)
    <div class="card mb-4">
        <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
            <span>Who the cost falls on</span>
            <span>
                <label class="visually-hidden" for="healthPeopleLevel">Level of care</label>
                <select class="form-select form-select-sm w-auto" id="healthPeopleLevel">
                    @foreach (\App\Enums\HealthUsageLevel::cases() as $level)
                        <option value="{{ $level->value }}" @selected($level === \App\Enums\HealthUsageLevel::Medium)>{{ $level->label() }} year</option>
                    @endforeach
                </select>
            </span>
        </div>
        <div class="card-body">
            <div id="healthPeopleLegend" class="mb-2"></div>
            <div id="healthPeopleChart" class="viz-chart"
                 data-people="{{ json_encode([
                     'members' => $comparison->members->map(fn ($member) => ['id' => $member->id, 'name' => $member->name])->values(),
                     'plans' => $result->toArray()['plans'],
                 ]) }}"></div>
            <p class="small text-muted mt-2 mb-0">
                Each person's share of the care under each plan &mdash; deductible, copays, coinsurance and anything the plan does
                not cover &mdash; before an HRA, FSA or HSA pays it. Premiums are the household's and are left out.
            </p>
        </div>
    </div>
@endif

{{-- What each what-if event would add under each plan, on top of one of the
     household's three years (HealthScenarioRunner). The events are built on
     the Care estimate tab. The level select only switches between figures the
     page already holds. See the what-if rule in docs/health-insurance-rules.md. --}}
@if ($scenarios !== null && ! $scenarios->isEmpty())
    @php
        $payload = $scenarios->toArray();
        $slots = collect($payload['plans'])->values()->mapWithKeys(fn ($plan, $i) => [$plan['id'] => ($i % 8) + 1]);
        $top = max(1, collect($payload['events'])->flatMap(fn ($event) => collect($event['levels']['medium']['cells'])->pluck('extra'))->max());
    @endphp
    <div class="card mb-4">
        <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
            <span>If something happens</span>
            <select class="form-select form-select-sm w-auto" id="healthScenarioLevel" aria-label="On top of which year">
                @foreach (\App\Enums\HealthUsageLevel::cases() as $level)
                    <option value="{{ $level->value }}" @selected($level === \App\Enums\HealthUsageLevel::Medium)>On top of a {{ strtolower($level->label()) }} year</option>
                @endforeach
            </select>
        </div>
        <div class="card-body">
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0 health-scenario-table" id="healthScenarioTable" data-scenarios="{{ json_encode($payload) }}">
                    <thead>
                        <tr>
                            <th scope="col">What if</th>
                            @foreach ($payload['plans'] as $plan)
                                <th scope="col" class="text-end">{{ $plan['name'] }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($payload['events'] as $event)
                            <tr data-event="{{ $event['id'] }}">
                                <th scope="row" class="fw-normal">
                                    <span class="fw-semibold">{{ $event['name'] }}</span>
                                    <span class="small text-muted d-block">{{ $event['member'] }} · <x-money :amount="$event['billed']" /> billed</span>
                                </th>
                                @foreach ($payload['plans'] as $plan)
                                    @php($cell = $event['levels']['medium']['cells'][$plan['id']])
                                    <td class="text-end" data-plan="{{ $plan['id'] }}">
                                        <span data-extra class="{{ $cell['cheapest'] ? 'fw-semibold text-success-emphasis' : '' }}">+{{ \Illuminate\Support\Number::currency(round($cell['extra']), precision: 0) }}</span>
                                        <span class="badge text-bg-success {{ $cell['cheapest'] ? '' : 'd-none' }}" data-cheapest>Lowest</span>
                                        <span class="small text-muted d-block" data-net>{{ \Illuminate\Support\Number::currency(round($cell['net']), precision: 0) }} for the year</span>
                                        <span class="scenario-bar d-block ms-auto" data-bar
                                              style="width: {{ round(100 * max(0, $cell['extra']) / $top) }}%; background: var(--viz-s{{ $slots[$plan['id']] }})"></span>
                                    </td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <ul class="small mt-3 mb-2 ps-3" data-scenario-sentences>
                @foreach ($payload['events'] as $event)
                    <li>{{ $event['levels']['medium']['sentence'] }}</li>
                @endforeach
            </ul>
            <p class="small text-muted mb-0">
                Each figure is what the event adds to that year under the plan &mdash; its care run through the plan's own benefits after
                the year's other care, so a deductible already met is not met twice. <strong>Lowest</strong> marks the plan whose whole
                year, event included, costs least. An event's visits are spread across the year like any other care; which month it
                happens in is not modelled. Add or change events on the
                <a href="{{ route('health-insurance.care', $comparison) }}">Care estimate</a> tab.
            </p>
        </div>
    </div>
@endif

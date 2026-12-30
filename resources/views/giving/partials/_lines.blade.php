{{--
    The plan across its budget lines, when there is more to say than "one line
    takes all of it" (the lines rule in docs/giving-rules.md). Each line stands
    beside its own budget and is written to it alone. Money on no line is over
    and above what is budgeted: a plain row, never a warning, with nothing to do.
--}}
@php($readOffBudget = $plan->pool_source === \App\Enums\GivingPoolSource::Budget)
@php($main = $giving->lines->main())
@if ($giving->lines->short > 0)
    <div class="alert alert-light border d-flex flex-wrap justify-content-between align-items-center gap-2 m-3 mb-0 py-2">
        <span class="small">Your budget lines add up to <x-money :amount="$giving->lines->short" :precision="0" /> more than your plan{{ $main ? ', so '.$main->category->name.' gets what is left: ' : '.' }}@if ($main)<x-money :amount="$main->planned" :precision="0" />.@endif</span>
        <a href="{{ route('giving.amount', $year) }}" class="btn btn-sm btn-outline-primary">Change the lines</a>
    </div>
@endif
<div class="table-responsive">
    <table class="table table-stack mb-0 align-middle">
        <thead>
            <tr>
                <th>Budget line</th>
                <th class="text-end">Planned</th>
                <th class="text-end">In your budget</th>
                <th class="text-end">Allocated to causes</th>
                <th class="position-relative"><span class="visually-hidden">Plan against budget</span></th>
            </tr>
        </thead>
        <tbody>
            @foreach ($giving->lines->lines as $line)
                @php($row = $budgetRows->get($line->category->id))
                @php($gap = round($line->planned - (float) ($row?->amount ?? 0), 2))
                @php($moved = $readOffBudget && $drift !== null ? null : ($lineDrift[$line->category->id] ?? null))
                <tr>
                    <td>
                        {{ $line->category->name }}
                        @unless ($readOffBudget)
                            <span class="text-muted small d-block">
                                @switch($line->setting?->source)
                                    @case(\App\Enums\GivingLineSource::PlanShare)
                                        {{ (float) $line->setting->pct }}% of the plan
                                        @break
                                    @case(\App\Enums\GivingLineSource::IncomeShare)
                                        {{ (float) $line->setting->pct }}% of your {{ $plan->incomeBase() === \App\Enums\GivingIncomeBase::Gross ? 'gross' : 'budgeted' }} income
                                        @break
                                    @case(\App\Enums\GivingLineSource::Fixed)
                                        A fixed amount
                                        @break
                                    @case(\App\Enums\GivingLineSource::Budget)
                                        Held to its budget
                                        @break
                                    @default
                                        The rest of the plan
                                @endswitch
                            </span>
                        @endunless
                    </td>
                    <td class="text-end stack-half" data-label="Planned"><x-money :amount="$line->planned" :precision="0" /></td>
                    <td class="text-end stack-half" data-label="In your budget">@if ($row)<x-money :amount="$row->amount" :precision="0" />@else<span class="text-muted">&mdash;</span>@endif</td>
                    <td @class(['text-end', 'stack-half', 'text-warning-emphasis' => $line->over() > 0]) data-label="Allocated to causes">
                        <x-money :amount="$line->used" :precision="0" />
                        @if ($line->over() > 0)<span class="small d-block"><x-money :amount="$line->over()" :precision="0" /> over</span>@endif
                    </td>
                    <td>
                        @if ($moved !== null)
                            <form method="post" action="{{ route('giving.plan.refresh', $year) }}">
                                @csrf @method('PUT')
                                <input type="hidden" name="category_id" value="{{ $line->category->id }}">
                                <span class="small d-block mb-1">Your budget has changed since you set this.</span>
                                <button type="submit" class="btn btn-sm btn-outline-primary">Update to <x-money :amount="$moved" :precision="0" /></button>
                            </form>
                        @elseif (abs($gap) < 0.01)
                            <span class="small text-success">Matches your budget</span>
                        @elseif ($readOffBudget || $line->setting?->source === \App\Enums\GivingLineSource::Budget)
                            <span class="small text-muted">Follows this budget line</span>
                        @else
                            <span class="small d-block mb-1"><x-money :amount="abs($gap)" :precision="0" /> {{ $gap > 0 ? 'more' : 'less' }} than your budget</span>
                            @if ($row?->items_exists)
                                <span class="small text-muted">It is itemized, so <a href="{{ route('budget.index', $year) }}">change the items in the planner</a>.</span>
                            @else
                                <form method="post" action="{{ route('giving.budget', $year) }}"
                                      data-confirm="Set {{ $line->category->name }} in your {{ $year }} budget to {{ \Illuminate\Support\Number::currency($line->planned, precision: 0) }}? Your Budget Remaining will change by the difference.">
                                    @csrf @method('PUT')
                                    <input type="hidden" name="category_id" value="{{ $line->category->id }}">
                                    <button type="submit" class="btn btn-sm btn-outline-primary">Set as my budget</button>
                                </form>
                            @endif
                        @endif
                    </td>
                </tr>
            @endforeach
            @if ($giving->lines->offLine > 0 || $giving->lines->offLineUsed > 0)
                <tr>
                    <td>Not on a line</td>
                    <td class="text-end stack-half" data-label="Planned"><x-money :amount="$giving->lines->offLine" :precision="0" /></td>
                    <td class="text-end stack-half" data-label="In your budget"><span class="text-muted">&mdash;</span></td>
                    <td class="text-end stack-half" data-label="Allocated to causes"><x-money :amount="$giving->lines->offLineUsed" :precision="0" /></td>
                    <td><span class="small text-muted">Over and above what you budgeted</span></td>
                </tr>
            @endif
        </tbody>
    </table>
</div>

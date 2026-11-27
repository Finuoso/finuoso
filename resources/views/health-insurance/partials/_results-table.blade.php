{{--
    Coverage choices down the side — each plan for everyone, then each stored
    mix with a line saying who is on what — and the three levels of care and
    the worst case across: what each costs the household over the plan year,
    all told. A mix that no longer adds up is listed but never marked. The
    cheapest in each column is marked — never ranked across columns, which
    would need a probability nobody gave us.

    Under each total, "care" is what the household pays toward care itself,
    before any account reimburses it. $compact marks the care tab's copy, which
    resources/js/health-care.js repaints after every autosave.
--}}
@php($compact ??= false)
@php($columnLabels = ['low' => 'Low', 'medium' => 'Medium', 'high' => 'High', 'worst' => 'Worst case'])
<div class="table-responsive">
    <table class="table table-sm align-middle mb-0 health-results table-stack" @if ($compact) data-health-results @endif>
        <thead>
            <tr>
                <th scope="col">Plan</th>
                @foreach ($columnLabels as $label)
                    <th scope="col" class="text-end">{{ $label }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @foreach ($result->choices as $planId => $choice)
                <tr data-plan="{{ $planId }}" @class(['text-muted' => ! $choice->isValid()])>
                    <th scope="row" class="fw-normal">
                        {{ $choice->name }}
                        @unless ($choice->isValid())
                            <span class="badge text-bg-warning ms-1" title="{{ implode(' ', $choice->problems) }}">Not a valid mix</span>
                        @endunless
                        @unless ($choice->isWholeHousehold() || $compact)
                            <div class="small text-muted">{{ $choice->describe() }}</div>
                        @endunless
                    </th>
                    @foreach (array_keys($columnLabels) as $column)
                        @php($estimate = $result->estimate($planId, $column))
                        @php($cheapest = $result->isCheapest($planId, $column))
                        <td class="text-end text-nowrap stack-half" data-label="{{ $columnLabels[$column] }}" data-column="{{ $column }}">
                            <span @class(['fw-semibold text-success-emphasis' => $cheapest]) data-net>
                                <x-money :amount="$estimate->net()" :precision="0" />
                            </span>
                            <span @class(['badge text-bg-success ms-1', 'd-none' => ! $cheapest]) data-cheapest>Lowest</span>
                            <div class="small text-muted">care <span data-oop><x-money :amount="$estimate->careCost()" :precision="0" /></span></div>
                        </td>
                    @endforeach
                </tr>
            @endforeach
        </tbody>
    </table>
</div>

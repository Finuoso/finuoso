{{--
    One Category by Year card: one or more category pickers, a button adding
    another category to compare side by side, a button removing the card, and
    the chart. budget-report.js owns how many there are and which buttons show;
    the server renders the first card so the page opens without a layout jump.
    See the category-cards rule in docs/budget-planner-rules.md.
--}}
<div class="col category-chart-col">
    <div class="card h-100">
        <div class="card-header d-flex align-items-start gap-2">
            <div class="category-chart-pickers d-flex flex-wrap align-items-center gap-2 flex-grow-1">
                @include('reports.partials.category-chart-picker', ['selected' => $selected ?? null])
            </div>
            {{-- The card's first category on the Category Detail report;
                 budget-report.js keeps the address in step with the picker. --}}
            <a class="small text-decoration-none text-nowrap align-self-center category-chart-detail d-print-none"
               href="{{ route('reports.budget.category', ['year' => $year, 'category' => $selected ?? null]) }}">Details</a>
            <button type="button" class="btn btn-sm btn-outline-secondary category-chart-control category-chart-add"
                    title="Compare another category" aria-label="Compare another category">+</button>
            <button type="button" class="btn-close mt-1 category-chart-control category-chart-remove"
                    aria-label="Remove this chart" hidden></button>
        </div>
        <div class="card-body">
            <div class="category-chart report-chart report-year-bars viz-chart"></div>
        </div>
    </div>
</div>

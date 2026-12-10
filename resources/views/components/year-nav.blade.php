{{--
    The year header for the budget planner, the tracking worksheet and the budget
    report.

    The arrows are glyphs, not "« Previous (2024)" labels: three items of wildly
    different widths in one centered row wrapped on a phone, stacking the title
    between the two buttons. Uniform square buttons stay side by side at any
    width, and the year each one jumps to — which is not always ±1, since they
    skip to the nearest year with data — survives in the tooltip.

    Only the *year* is the dropdown toggle, not the whole title: "Budget year" is
    a label, not a choice. Its caret is hidden below md, because horizontal space
    on a phone is the problem this component exists to solve; the bold weight is
    what marks it as interactive there.
--}}
@props([
    'year',
    'prevYear',
    'nextYear',
    'maxYear',
    'years' => [],
    'route' => 'budget.index',
    'title' => 'Budget year',
    // Extra query parameters every year link keeps, for a page that reads one
    // thing besides the year — the Category Detail report's ?category=.
    'query' => [],
])

<div {{ $attributes->class('text-center page-header') }}>
    {{-- flex-nowrap, and the title's column may shrink: on a phone a long title
         ("Budget report 2026") wraps between the arrows rather than the row
         wrapping and leaving the next-year arrow alone on a line beneath. --}}
    <div class="row flex-nowrap align-items-center justify-content-center g-2">
        <div class="col-auto">
            <button id="prevYear" class="btn btn-outline-primary year-nav-arrow"
                    data-year="{{ $prevYear ?: ($year - 1) }}" {{ $prevYear ? '' : 'disabled' }}
                    aria-label="Previous year ({{ $prevYear ?: ($year - 1) }})"
                    title="{{ $prevYear ?: ($year - 1) }}">&laquo;</button>
        </div>
        <div class="col-auto flex-shrink-1">
            <h1 id="yearNavTitle" class="mb-0">
                {{ $title }}
                <span class="dropdown year-picker">
                    <a class="text-decoration-none fw-bold dropdown-toggle" href="#" role="button"
                       data-bs-toggle="dropdown" aria-expanded="false"
                       aria-label="Choose a year">{{ $year }}</a>
                    <ul class="dropdown-menu dropdown-menu-end text-start">
                        @foreach ($years as $option)
                            <li><a class="dropdown-item {{ $option == $year ? 'active' : '' }}"
                                   href="{{ route($route, array_merge([$option], $query)) }}">{{ $option }}</a></li>
                        @endforeach
                        {{-- The divider + Manage item the scenario switcher and the ledger's
                             account menu both carry. Divider only when there is a list to
                             divide; the manage link is unconditional, because it is the only
                             way to reach a year that is not in the picker yet. --}}
                        @if (count($years))
                            <li><hr class="dropdown-divider"></li>
                        @endif
                        <li><a class="dropdown-item" href="{{ route('budget.manage') }}">Manage Budgets</a></li>
                    </ul>
                </span>
            </h1>
        </div>
        <div class="col-auto">
            <button id="nextYear" class="btn btn-outline-primary year-nav-arrow"
                    data-year="{{ $nextYear ?: ($year + 1) }}"
                    {{ ($nextYear || $year + 1 <= $maxYear) ? '' : 'disabled' }}
                    aria-label="Next year ({{ $nextYear ?: ($year + 1) }})"
                    title="{{ $nextYear ?: ($year + 1) }}">&raquo;</button>
        </div>
    </div>
    {{-- Optional second line under the title. Only the planner uses it, for its
         Budget Remaining chip: the figure has to stay on screen while a long
         category list scrolls past, and the sticky band is the only thing on the
         page that does. Empty on the worksheet and the report. --}}
    {{ $slot }}
</div>

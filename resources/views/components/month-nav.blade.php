{{--
    The month header for the tracking worksheet's single-month mode, sitting under
    x-year-nav rather than replacing it — the year is still the thing being
    tracked, and the two navigate independently.

    Built on year-nav's shapes deliberately: glyph arrows of equal width with the
    month they jump to in the tooltip, and only the month name as the dropdown
    toggle. Plain links rather than JS, so a month is bookmarkable and the browser
    back button works; the year rides along in the query string so switching month
    never moves the year.

    The progress meter is the point of the mode. It is what makes a month feel
    finishable, and it is deliberately a count of *categories touched*, not of
    money entered — an explicit 0 is an answer (see the tracking rule).

    `status` says beside the month's name whether the reports count it. The full
    year says that by shading the column, which a grid of one column cannot do.
--}}
@props(['year', 'month', 'progress', 'status'])

@php($pct = $progress['total'] > 0 ? (int) round($progress['entered'] / $progress['total'] * 100) : 0)

<div {{ $attributes->class('text-center mb-3') }}>
    <div class="row align-items-center justify-content-center g-2">
        <div class="col-auto">
            <a class="btn btn-outline-primary year-nav-arrow month-nav-arrow"
               href="{{ route('tracking.index', ['year' => $year, 'month' => $month == 1 ? 12 : $month - 1]) }}"
               aria-label="{{ \App\Support\MonthParam::label($month == 1 ? 12 : $month - 1) }}"
               title="{{ \App\Support\MonthParam::label($month == 1 ? 12 : $month - 1) }}">&laquo;</a>
        </div>
        <div class="col-auto">
            <h2 class="mb-0 h4">
                {{-- .year-picker for its caret styling, .month-picker so anything
                     looking for *this* dropdown does not also match the year's. --}}
                <span class="dropdown year-picker month-picker">
                    <a class="text-decoration-none fw-bold dropdown-toggle" href="#" role="button"
                       data-bs-toggle="dropdown" aria-expanded="false"
                       aria-label="Choose a month">{{ \App\Support\MonthParam::label($month) }}</a>
                    <ul class="dropdown-menu dropdown-menu-end text-start">
                        @foreach (\App\Support\MonthParam::all() as $option)
                            <li><a class="dropdown-item {{ $option === $month ? 'active' : '' }}"
                                   href="{{ route('tracking.index', ['year' => $year, 'month' => $option]) }}"
                                >{{ \App\Support\MonthParam::label($option) }}</a></li>
                        @endforeach
                    </ul>
                </span>
                {{-- Not with no categories: there is no grid then, so nothing to count. --}}
                @if ($progress['total'] > 0)
                    <span @class(['month-nav-status', 'month-uncounted' => ! $status->counted])
                          data-month-status data-month="{{ $month }}"
                          @unless ($status->started) data-not-started @endunless
                          data-uncounted-title="{{ $status->uncountedTitle }}"
                          data-counted-title="{{ $status->countedTitle }}"
                          title="{{ $status->title() }}"><x-month-status :status="$status" /></span>
                @endif
            </h2>
        </div>
        <div class="col-auto">
            <a class="btn btn-outline-primary year-nav-arrow month-nav-arrow"
               href="{{ route('tracking.index', ['year' => $year, 'month' => $month == 12 ? 1 : $month + 1]) }}"
               aria-label="{{ \App\Support\MonthParam::label($month == 12 ? 1 : $month + 1) }}"
               title="{{ \App\Support\MonthParam::label($month == 12 ? 1 : $month + 1) }}">&raquo;</a>
        </div>
    </div>

    @if ($progress['total'] > 0)
        <div class="month-progress mx-auto mt-2">
            <div class="d-flex justify-content-between small text-body-secondary">
                <span id="monthProgressLabel">{{ $progress['entered'] }} of {{ $progress['total'] }} entered</span>
                <span>{{ $pct }}%</span>
            </div>
            <div class="progress" role="progressbar" aria-label="Categories entered this month"
                 aria-valuenow="{{ $progress['entered'] }}" aria-valuemin="0" aria-valuemax="{{ $progress['total'] }}">
                <div class="progress-bar" id="monthProgressBar" style="width: {{ $pct }}%"></div>
            </div>
        </div>
    @endif
</div>

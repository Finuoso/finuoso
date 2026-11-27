{{-- The year band's two arrow buttons, for a report that lives under the year
     in the address. Expects $maxYear and $report (an App\Enums\BudgetReport);
     an optional $suffix replaces the report's own path suffix, so a report whose
     address names one thing besides the year (Category Detail's category) keeps
     naming it in the next. --}}
@push('scripts')
<script type="module" @cspNonce>
const maxYear = {{ $maxYear }};
const suffix = @js($suffix ?? $report->pathSuffix());
for (const id of ['prevYear', 'nextYear']) {
    const button = document.getElementById(id);
    button?.addEventListener('click', () => {
        const target = +button.dataset.year;
        if (target <= maxYear) window.location.href = `/reports/budget/${target}${suffix}`;
    });
}
</script>
@endpush

{{-- The report selector: which budget report this page is. One option per
     App\Enums\BudgetReport case, each carrying the address of that report for
     the year being read, so choosing one is a navigation rather than a redraw.
     It keeps the top-right slot on every report so it never moves under the
     reader's hand. Expects $year and $current (the report being rendered). --}}
<select id="reportSelect" class="form-select form-select-sm w-auto d-print-none" aria-label="Report">
    @foreach (\App\Enums\BudgetReport::cases() as $option)
        <option value="{{ $option->value }}" data-url="{{ route($option->routeName(), $year) }}"
                @selected($option === $current)>{{ $option->label() }}</option>
    @endforeach
</select>

@push('scripts')
<script type="module" @cspNonce>
const reportSelect = document.getElementById('reportSelect');
reportSelect?.addEventListener('change', () => {
    const url = reportSelect.selectedOptions[0]?.dataset.url;
    if (url) window.location.href = url;
});
// A page restored from the back/forward cache keeps the option that was chosen
// on the way out; put it back on the report this page actually is.
window.addEventListener('pageshow', () => {
    if (reportSelect) reportSelect.value = @js($current->value);
});
</script>
@endpush

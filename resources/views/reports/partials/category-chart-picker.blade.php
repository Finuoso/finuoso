{{--
    One category on a Category by Year card. The first picker on a card is the
    card's own caption; every later one is a series in a grouped chart, and
    budget-report.js unhides its swatch (the series color, so the pickers are
    the legend) and its remove button. Rendered once per server card and once
    inside a template the script clones, so the option list is built by the
    category-options component rather than rebuilt in JS.
--}}
<span class="category-chart-picker d-inline-flex align-items-center gap-1">
    <span class="category-chart-swatch viz-legend-swatch" hidden></span>
    <select data-category-picker class="category-chart-select form-select form-select-sm w-auto" aria-label="Category">
        <x-category-options :categories="$categories" :selected="$selected ?? null" />
    </select>
    <button type="button" class="btn-close category-chart-control category-chart-drop" aria-label="Remove this category" hidden></button>
</span>

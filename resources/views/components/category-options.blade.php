{{--
    The option list for every grouped category picker (ledger filter, ledger
    transaction modal, both import-preview selects).

    A <select> cannot nest optgroups, so the two levels — cash-flow section and
    category group — are folded into one optgroup label, "Cash Out · Housing".
    import-preview.js rebuilds these same labels when a category is created
    inline, hence the shared separator in config/finuoso.php.

    The reader may ask for Alphabetical instead (Settings → Appearance,
    App\Enums\CategorySort). Then the optgroup is the cash-flow section alone and
    the options are sorted by name inside it — the sections stay apart, since a
    list that interleaved income and spending invites the wrong pick. A name used
    in two groups would read as two identical options, so those, and only those,
    carry their group in parentheses. Every option also carries data-name and
    data-group in that mode, because import-preview.js has to repeat the
    duplicate check when it inserts a category created inline.

    $selected is compared as a string: the ledger filter passes a raw request
    value, the import preview passes an int.

    $optionUrl, a closure given a category, adds a data-url to every option, for a
    picker that navigates rather than filling a field (the Category Detail report,
    the report selector's shape).
--}}
@props(['categories', 'selected' => null, 'placeholder' => null, 'placeholderValue' => '', 'optionUrl' => null])

@php
    $separator = config('finuoso.category_option_separator');
    $selected = ($selected === null || $selected === '') ? null : (string) $selected;
    $alphabetical = \App\Support\CurrentUser::categorySort() === \App\Enums\CategorySort::Alphabetical;
@endphp

@isset($placeholder)
    <option value="{{ $placeholderValue }}">{{ $placeholder }}</option>
@endisset
@if ($alphabetical)
    @foreach ($categories->groupBy(fn ($category) => $category->cash_flow->sectionHeading()) as $heading => $section)
        @php
            $sorted = $section->sort(fn ($a, $b) => strnatcasecmp($a->name, $b->name) ?: strnatcasecmp($a->group_name, $b->group_name));
            $repeated = $section->countBy(fn ($category) => mb_strtolower($category->name))->filter(fn ($count) => $count > 1);
        @endphp
        <optgroup label="{{ $heading }}">
            @foreach ($sorted as $category)
                <option value="{{ $category->id }}" data-name="{{ $category->name }}" data-group="{{ $category->group_name }}"@if ($optionUrl) data-url="{{ $optionUrl($category) }}"@endif @selected($selected === (string) $category->id)>{{ $category->name }}@if ($repeated->has(mb_strtolower($category->name))) ({{ $category->group_name }})@endif</option>
            @endforeach
        </optgroup>
    @endforeach
@else
    @foreach ($categories->groupBy(fn ($category) => $category->cash_flow->sectionHeading()) as $heading => $section)
        @foreach ($section->groupBy('group_name') as $groupName => $group)
            <optgroup label="{{ $heading }}{{ $separator }}{{ $groupName }}">
                @foreach ($group as $category)
                    <option value="{{ $category->id }}"@if ($optionUrl) data-url="{{ $optionUrl($category) }}"@endif @selected($selected === (string) $category->id)>{{ $category->name }}</option>
                @endforeach
            </optgroup>
        @endforeach
    @endforeach
@endif

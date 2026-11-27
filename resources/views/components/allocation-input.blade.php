@props([
    'name' => 'allocation',
    'idPrefix' => 'mix',
    'legend' => 'How it is invested',
    'optional' => true,
    'help' => null,
    'mix' => null,
])
{{--
    A stocks/bonds/cash split, as three inputs that must add up to 100.

    Three coarse classes rather than holdings: a workplace plan's funds usually
    have no ticker and publish no holdings, so a lookup would fail on exactly the
    accounts that most need this. See the allocation rule in
    docs/retirement-rules.md.

    Extracted from the account modal once a strategy grew two of its own — an
    accumulation mix and a drawdown mix — because at three copies the markup and
    the hook names had three places to drift apart. `idPrefix` is what keeps
    several on one page addressable; the `data-` hooks are what resources/js/
    return-check.js binds to, and they are deliberately attribute-based rather
    than id-based so that file needs no knowledge of any prefix.

    `help` is a slot rather than a prop wherever it carries markup, the
    page-header rule's distinction. The default sentence is the account's, since
    that is the field this started as.

    `mix` server-renders a stored PortfolioAllocation into the inputs, for a form
    that is a page rather than a modal. The two modals leave it null and fill the
    fields from `data-` attributes on the trigger instead, because one modal
    serves every row and cannot know which one it is about until it opens.
--}}
<fieldset {{ $attributes->merge(['class' => 'mb-3']) }}>
    <legend class="form-label fw-bold fs-6">{{ $legend }}
        @if ($optional)
            <span class="text-muted fw-normal">(optional)</span>
        @endif
    </legend>
    <div class="row g-2" id="{{ $idPrefix }}Allocation">
        @foreach (\App\Enums\AssetClass::cases() as $class)
            <div class="col-4">
                <label class="form-label small mb-1" for="{{ $idPrefix }}Mix{{ $class->value }}">{{ $class->label() }}</label>
                <div class="input-group input-group-sm">
                    <input type="number" step="1" min="0" max="100" class="form-control"
                        id="{{ $idPrefix }}Mix{{ $class->value }}"
                        name="{{ $name }}[{{ $class->value }}]"
                        value="{{ old($name.'.'.$class->value, $mix ? rtrim(rtrim(number_format($mix->weight($class), 2, '.', ''), '0'), '.') : '') }}"
                        data-allocation-share
                        data-allocation-group="{{ $idPrefix }}"
                        aria-describedby="{{ $idPrefix }}AllocationHelp">
                    <span class="input-group-text">%</span>
                </div>
            </div>
        @endforeach
    </div>
    <div class="form-text" id="{{ $idPrefix }}AllocationHelp">
        {{ $help ?? 'Roughly what this holds — a fund fact sheet states it, and a target-date fund publishes its current split. The three must add up to 100.' }}
        <span data-allocation-total data-allocation-group="{{ $idPrefix }}" class="d-none"></span>
    </div>
</fieldset>

{{--
    Month-by-month payments for one strategy.

    Takes the frozen-column treatment the app's other wide grids have: this is
    two columns plus one per debt, and a row scrolled past the heading is a set
    of unlabelled figures — the same reason the worksheet pins its category
    column. Month is the row label, so it is the .sticky-col.

    It takes the zoom treatment (`.zoomable-grid`), because the column count
    is driven by how many debts the user has and no breakpoint can know that
    — but the *control* itself is rendered once, on the page, next to the
    Show/Hide toggle rather than here. Two of these tables render side by
    side (avalanche vs. snowball) and they already share the one
    `finuoso-grid-zoom` level, so a toolbar in each was two pickers moving in
    lockstep. grid-zoom.js measures a display:none grid as 0x0 and correctly
    hides the control while the collapse is shut, then re-measures from its
    ResizeObserver when it opens.

    A debt already at (or below) its target from the start never appears in
    `payments`, so every row is blank for it — that column is dead weight on
    a page where debt count already drives the width problem, so it is
    dropped rather than rendered empty.

    A debt name wraps rather than forcing every column to the width of the
    longest one, but two things about that need their own guard, both in
    app.scss's `.debt-name` rule: a name of several short words (`"IRS Debt
    Plan"`) wraps eagerly and would otherwise leave its column no wider than
    "IRS", squeezing three lines of text into a sliver next to a wide
    neighbor — hence the min-width, sized to the word "Transferred" so every
    column starts from the same floor regardless of how short its own words
    are. And a long enough name would keep wrapping until the header ate the
    capped-height table's own scrollport out from under it, since this
    header is `position: sticky` against that box rather than the page (see
    the note below) and has no natural ceiling of its own — hence the
    3-line clamp with an ellipsis, the same technique `.note-preview` uses
    in the planner. Its header is centered (`text-center`) rather than
    matching the money columns beneath it, which every other header on
    this table does — measured, not stylistic: Chromium silently drops the
    ellipsis on a *right*-aligned clamped box, printing a name cut off
    mid-word with nothing marking it as cut off, while centered (like left)
    is unaffected. See the text-overflow comment on `.debt-name` in
    app.scss.

    Deliberately NOT `sticky-head`: that mechanism parks a cloned header under
    the *navbar*, which is right for a grid that is the page's own scroller
    but wrong here, where the grid is a bounded `max-height` box floating
    mid-card — the clone would park at the navbar regardless of where this
    card sits on the page, detached from the rows it labels. The capped
    height this table already carries is exactly the case the sticky-header
    rule calls out as `.table-responsive`'s real scroll container (its
    `overflow-x: auto` computes `overflow-y` to `auto` too), so a plain
    `position: sticky` thead pins correctly against *this* box's own
    scrollport instead of the viewport's — see `.debt-schedule thead th`
    in app.scss.

    @param $result   a strategy result carrying schedule[]
    @param $debts    the derived debts, in the order their columns appear
--}}
@php($visibleDebts = $debts->filter(fn ($debt) => collect($result['schedule'])
    ->contains(fn ($row) => ($row['payments'][$debt->id] ?? null) !== null))->values())
<div class="grid-stack">
    <div class="table-responsive zoomable-grid" style="max-height: 30rem;">
        <table class="table table-sm debt-schedule mb-0">
            <thead>
                <tr>
                    <th scope="col" class="sticky-col">Month</th>
                    @foreach ($visibleDebts as $debt)
                        <th scope="col" class="text-center"><span class="debt-name">{{ $debt->name }}</span></th>
                    @endforeach
                    <th scope="col" class="text-end">Total</th>
                </tr>
            </thead>
            <tbody>
                @php($prev = [])
                @foreach ($result['schedule'] as $row)
                    <tr>
                        <td class="sticky-col">{{ $row['date'] }}</td>
                        @php($rowTotal = 0)
                        @foreach ($visibleDebts as $debt)
                            @php($paid = $row['payments'][$debt->id] ?? null)
                            @php($rowTotal += $paid ?? 0)
                            {{-- Bold marks a payment that stepped up: a freed payment cascaded in --}}
                            <td class="text-end {{ $paid !== null && isset($prev[$debt->id]) && $paid > $prev[$debt->id] + 0.005 ? 'fw-bold' : '' }}">
                                @if ($paid !== null)
                                    <x-money :amount="$paid" />
                                @endif
                            </td>
                            @php($prev[$debt->id] = $paid)
                        @endforeach
                        <td class="text-end">
                            <x-money :amount="$rowTotal" />
                            @if (($row['from_savings'] ?? 0) > 0)
                                <div class="small text-muted"><x-money :amount="$row['from_savings']" /> from savings</div>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>

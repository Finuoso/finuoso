{{--
    One piece of copy in two or three lengths, for a dashboard widget: the
    default slot is the full text and the compact slot is what a narrow widget
    shows. Both are rendered and CSS shows exactly one, by the *widget's* width — a container query on
    the card (see the widget fit rule in docs/frontend-rules.md), because the
    same widget is 296px wide at a 1100px viewport and 416px at 1400px.

    The hidden copies are display:none, so they are out of the accessibility
    tree too and a screen reader reads what is on screen. Written on one line
    with no whitespace between the spans: an inline space between two of them
    would render beside whichever one is showing.
--}}
<span class="fit-full">{{ $slot }}</span><span class="fit-compact">{{ $compact }}</span>

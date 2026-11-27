{{--
    A 30-point trend line, rendered server-side as inline SVG.

    Server-rendered rather than a JS module on purpose. There is no charting
    library in this app — every chart is hand-rolled SVG (payment-curve.js,
    retirement-chart.js, insurance-chart.js) — and thirty static points with no
    hover, no zoom and no interaction do not justify a module plus the vitest
    file the front-end test rule would then owe it.

    Colors come from currentColor so the line inherits whatever contextual class
    the caller put on it, which is also what makes it correct in both themes
    without a single token of its own.

    A flat series is drawn as a flat line at the floor rather than skipped: on
    this page "nobody signed in for a week" is a reading, and blank space would
    read as "no data", which is the opposite conclusion.
--}}
@props([
    'points' => [],
    'height' => 28,
    'width' => 120,
    'label' => null,
])

@php
    $values = array_values(array_map('floatval', $points));
    $count = count($values);
    $max = $count > 0 ? max($values) : 0.0;
    // A zero-range series (all days equal, including all zero) would divide by
    // nothing; pinning the floor at 0 and the ceiling at max-or-1 draws it flat
    // along the bottom, which is what it means.
    $ceiling = $max > 0 ? $max : 1.0;
    $step = $count > 1 ? ($width - 2) / ($count - 1) : 0;

    $coords = [];
    foreach ($values as $i => $value) {
        $x = 1 + ($i * $step);
        // SVG's y grows downward, so a larger value is a smaller y. The 2px
        // inset top and bottom keeps a 1px stroke from being clipped at either
        // extreme.
        $y = ($height - 2) - (($value / $ceiling) * ($height - 4));
        $coords[] = round($x, 2).','.round($y, 2);
    }
@endphp

@if ($count > 1)
    <svg {{ $attributes->class('sparkline') }}
         viewBox="0 0 {{ $width }} {{ $height }}"
         width="{{ $width }}" height="{{ $height }}"
         preserveAspectRatio="none"
         role="img"
         aria-label="{{ $label ?? 'Trend over the last '.$count.' days' }}">
        <polyline fill="none" stroke="currentColor" stroke-width="1.5"
                  stroke-linejoin="round" stroke-linecap="round"
                  points="{{ implode(' ', $coords) }}"></polyline>
    </svg>
@endif

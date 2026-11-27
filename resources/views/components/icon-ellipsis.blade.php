{{-- 12px icon that inherits the button's color. Filled rather than stroked, unlike
     its six siblings: three 1.4-radius dots drawn as strokes would be three zero-length
     round-capped segments, which is a trick where a fill is just the shape. --}}
<svg {{ $attributes->merge(['width' => 12, 'height' => 12]) }} viewBox="0 0 16 16"
     fill="currentColor" aria-hidden="true" focusable="false">
    <circle cx="8" cy="3.2" r="1.4" />
    <circle cx="8" cy="8" r="1.4" />
    <circle cx="8" cy="12.8" r="1.4" />
</svg>

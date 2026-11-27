{{-- 12px stroked icon that inherits the button's color, the x-icon-notepad
     pattern. A ringed question mark rather than an "i": what this opens answers
     a question the reader has, not a note the app left them. --}}
<svg {{ $attributes->merge(['width' => 12, 'height' => 12]) }} viewBox="0 0 16 16" fill="none"
     stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"
     aria-hidden="true" focusable="false">
    <circle cx="8" cy="8" r="6.3" />
    <path d="M6.2 6.2a1.85 1.85 0 1 1 2.3 1.95c-.45.15-.7.5-.7.95v.35" />
    <path d="M8 12.05v.01" />
</svg>

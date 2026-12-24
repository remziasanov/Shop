{{-- RV-16: five stars with a text for screen readers. $filled: 0…5; $label: the accessible name; $class: size. Colors: the accent and the border tokens (TH-06). --}}
<span class="inline-flex items-center gap-0.5" role="img" aria-label="{{ $label }}">
    @for ($i = 1; $i <= 5; $i++)
        <svg class="{{ $class ?? 'h-4 w-4' }} {{ $i <= $filled ? 'text-accent' : 'text-line-strong' }}" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path d="M10 1.5l2.6 5.5 5.9.8-4.3 4.1 1.1 5.9-5.3-2.9-5.3 2.9 1.1-5.9-4.3-4.1 5.9-.8z"/></svg>
    @endfor
</span>

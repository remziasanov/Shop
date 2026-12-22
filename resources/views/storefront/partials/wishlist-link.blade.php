{{-- WL-07: the header icon of the favorites with the number filled in by resources/js/wishlist.js (hidden at zero). --}}
<a href="{{ route('favorites') }}" class="relative inline-flex h-11 w-11 flex-none items-center justify-center rounded-btn hover:bg-surface-3 active:opacity-80 focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary motion-reduce:transition-none" data-wl-link>
    <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 20s-7.5-4.6-9-9.3C2 7.6 4.1 4.8 7.2 4.8c2 0 3.7 1.1 4.8 2.8 1.1-1.7 2.8-2.8 4.8-2.8 3.1 0 5.2 2.8 4.2 5.9-1.5 4.7-9 9.3-9 9.3z"/></svg>
    <span class="sr-only">{{ __('wishlist.title') }}, {{ __('wishlist.count') }}</span>
    <span class="absolute right-0 top-0 min-w-5 rounded-full bg-primary px-1 text-center text-xs font-medium leading-5 text-on-primary" data-wl-count hidden></span>
</a>

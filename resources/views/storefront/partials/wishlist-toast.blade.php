{{-- Error messages of the heart buttons (WL-04: the list is full). The live region is always present. --}}
<div class="pointer-events-none shop-above-nav fixed inset-x-0 z-50 flex justify-center px-4 md:bottom-6 md:justify-end" data-wl-toast data-error="{{ __('wishlist.errors.failed') }}">
    <p role="status" aria-live="polite" class="pointer-events-auto rounded-card bg-danger px-4 py-3 text-sm text-on-solid shadow-lg" hidden></p>
</div>

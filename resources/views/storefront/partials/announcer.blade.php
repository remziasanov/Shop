{{-- AX-09: the one polite and the one urgent live region of the layout (resources/js/a11y.js); the texts for scripts. --}}
<div class="sr-only" data-announcer data-wl-added="{{ __('a11y.announce.wl_added') }}" data-wl-removed="{{ __('a11y.announce.wl_removed') }}">
    <p aria-live="polite" aria-atomic="true" data-announce-polite></p>
    <p role="alert" data-announce-urgent></p>
</div>

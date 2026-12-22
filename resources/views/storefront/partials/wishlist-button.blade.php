{{-- WL-01: the heart button. The markup is the same for every visitor (no state, no visitor data): resources/js/wishlist.js removes `hidden` and sets aria-pressed (WL-05), so it is safe in cached fragments; without JavaScript there is no button. $productId, $name; $compact: smaller circle over a thumbnail (C5); $inline: in a text row (product page), not over a photo. The hit area is 44x44 px in every case. --}}
@php($compact = $compact ?? false)
@php($inline = $inline ?? false)
<button type="button" data-wl-id="{{ $productId }}" aria-pressed="false" hidden
        aria-label="{{ __('wishlist.add', ['name' => $name]) }}"
        class="group/wl z-10 flex h-11 w-11 flex-none items-center justify-center rounded-full text-ink aria-pressed:text-primary focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary {{ $inline ? '' : 'absolute right-0 top-0' }}">
    <span class="flex items-center justify-center rounded-full border border-line bg-surface shadow-sm group-hover/wl:bg-surface-2 {{ $compact ? 'h-7 w-7' : 'h-9 w-9' }}">
        <svg class="{{ $compact ? 'h-4 w-4' : 'h-5 w-5' }} fill-none group-aria-pressed/wl:fill-current" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 20s-7.5-4.6-9-9.3C2 7.6 4.1 4.8 7.2 4.8c2 0 3.7 1.1 4.8 2.8 1.1-1.7 2.8-2.8 4.8-2.8 3.1 0 5.2 2.8 4.2 5.9-1.5 4.7-9 9.3-9 9.3z"/></svg>
    </span>
</button>

{{-- SB-04: the advertising checkbox, separate from the processing consent, never ticked and never required. --}}
@props(['prefix' => 'f', 'link'])
@php($id = $prefix.'-marketing')
<div class="flex min-h-11 items-start gap-3" data-marketing-consent>
    <input id="{{ $id }}" type="checkbox" wire:model="marketingConsent" class="mt-0.5 h-5 w-5 flex-none rounded-btn border-line-heavy focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">
    <label for="{{ $id }}" class="text-sm">
        {{ $link['text'] }}
        @if (! empty($link['url']))
            <a href="{{ $link['url'] }}" target="_blank" rel="noopener" class="whitespace-nowrap text-primary underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">{{ __('storefront_sales.checkout.consent_link') }}<span class="sr-only">{{ __('a11y.new_tab') }}</span></a>
        @endif
    </label>
</div>

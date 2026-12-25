{{-- DZ-08: every method with its price and term for the chosen address. --}}
@foreach ($quotes as $key => $row)
    @php($method = $row['method'])
    <label wire:key="quote-{{ $key }}" class="flex cursor-pointer items-start gap-3 rounded-tile border border-line p-3 has-[:checked]:border-primary has-[:checked]:bg-surface-2" data-delivery-quote="{{ $key }}">
        <input type="radio" name="delivery" value="{{ $method->key }}" wire:model.live="delivery" @disabled(! $row['quote']->available()) class="mt-1 h-4 w-4 focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">
        <span class="min-w-0 flex-1">
            <span class="block font-medium">{{ $method->name }}</span>
            @if ($method->description)
                <span class="block text-sm text-ink-mid">{{ $method->description }}</span>
            @endif
            @if ($method->freeFrom !== null)
                <span class="block text-xs text-muted">{{ __('storefront_sales.checkout.free_from', ['amount' => \App\Support\Money::format($method->freeFrom)]) }}</span>
            @endif
            @if ($row['term'])
                <span class="block text-xs text-muted" data-delivery-term>{{ $row['term'] }}</span>
            @endif
<?php /* Raw PHP on purpose: @if in a Livewire view adds morph comments, which would change the HTML of a shop with this off (NF-126). */ if ($row['quote']->preliminary()): ?>
            <span class="block text-xs text-warn-ink" data-preliminary>{{ __('delivery.checkout.preliminary') }}</span>
<?php endif; ?>
        </span>
        <span class="max-w-[45%] flex-none text-right font-medium" data-quote-price>{{ $row['label'] }}</span>
    </label>
<?php if (! empty($pickup) && $pickup['method'] === $key): ?>
@include('livewire.storefront.partials.pickup-points')
<?php endif; ?>
@endforeach
@if ($noDeliveryText !== null)
    <p class="rounded-btn border border-warn-line bg-warn-wash p-2 text-sm text-warn-ink" role="status" data-no-delivery>{{ $noDeliveryText }}</p>
@endif

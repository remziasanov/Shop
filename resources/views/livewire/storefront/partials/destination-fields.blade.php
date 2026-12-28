<?php $cityHints = app(\App\Services\Delivery\Hints\AddressHintsForm::class)->field(\App\Enums\HintPlace::Checkout, \App\Enums\HintKind::City, 'co', true); ?>
{{-- DZ-03: region and city before the delivery methods; a change prices the list again (DZ-08). --}}
<div class="grid gap-3 md:grid-cols-2" data-destination>
    <div>
        <label for="co-region" class="mb-1 block text-sm font-medium">{{ __('delivery.checkout.region') }}</label>
        <select id="co-region" wire:model.live="destination.region" autocomplete="address-level1" @error('destination.region') aria-invalid="true" aria-describedby="co-region-error" @enderror class="min-h-11 w-full rounded-btn border border-line-strong px-3 py-2 focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">
            <option value="">{{ __('delivery.checkout.region_placeholder') }}</option>
            @foreach ($regions as $code => $regionName)
                <option value="{{ $code }}">{{ $regionName }}</option>
            @endforeach
        </select>
        @error('destination.region')
            <p id="co-region-error" class="mt-1 text-sm text-danger" data-field-error data-announce-change="{{ __('a11y.announce.form') }}">{{ $message }}</p>
        @enderror
    </div>
    <div>
<?php if ($cityHints !== null): ?>
        <div x-data="addressHints(@js($cityHints))" x-on:input="onInput($event)" x-on:keydown="onKey($event)" x-on:focusout="close()">
<?php endif; ?>
        <label for="co-city" class="mb-1 block text-sm font-medium">{{ __('delivery.checkout.city') }}</label>
        <input id="co-city" type="text" wire:model.live.blur="destination.city" maxlength="100" autocomplete="address-level2" @error('destination.city') aria-invalid="true" aria-describedby="co-city-error" @enderror @if ($cities !== null) list="co-city-list" x-on:input.debounce.400ms="$wire.set('cityQuery', $event.target.value)" @endif class="min-h-11 w-full rounded-btn border border-line-strong px-3 py-2 focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">
<?php /* Raw PHP on purpose: @if in a Livewire view adds morph comments, which would change the HTML of a shop with this off (NF-126). */ if ($cities !== null && $cityHints === null): ?>
        <datalist id="co-city-list">
            @foreach ($cities as $cityName)
                <option value="{{ $cityName }}"></option>
            @endforeach
        </datalist>
<?php endif; ?>
<?php if ($cityHints !== null): ?>
@include('storefront.partials.hints-list', ['config' => $cityHints])
        </div>
<?php endif; ?>
        @error('destination.city')
            <p id="co-city-error" class="mt-1 text-sm text-danger" data-field-error data-announce-change="{{ __('a11y.announce.form') }}">{{ $message }}</p>
        @enderror
    </div>
    <div>
        <label for="co-postal" class="mb-1 block text-sm font-medium">{{ __('delivery.checkout.postal') }}</label>
        <input id="co-postal" type="text" wire:model.live.blur="destination.postal" maxlength="6" inputmode="numeric" autocomplete="postal-code" @error('destination.postal') aria-invalid="true" aria-describedby="co-postal-error" @enderror class="min-h-11 w-full rounded-btn border border-line-strong px-3 py-2 focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">
        @error('destination.postal')
            <p id="co-postal-error" class="mt-1 text-sm text-danger" data-field-error data-announce-change="{{ __('a11y.announce.form') }}">{{ $message }}</p>
        @enderror
    </div>
</div>

{{-- DZ-03: optional region, city and index of an address; they fill the destination at checkout. --}}
@php
    $isOld = old('_form') === $form;
    $regionValue = (string) ($isOld ? old('region_code') : ($item?->region_code ?? ''));
@endphp
<div data-address-region>
    <label for="{{ $prefix }}-region_code" class="mb-1 block text-sm font-medium">{{ __('delivery.checkout.region') }}</label>
    <select id="{{ $prefix }}-region_code" name="region_code" autocomplete="address-level1" class="min-h-11 w-full rounded-btn border border-line-strong px-3 py-2 focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">
        <option value="">{{ __('delivery.checkout.region_placeholder') }}</option>
        @foreach (\App\Services\Delivery\Regions::options() as $code => $regionName)
            <option value="{{ $code }}" @selected($regionValue === (string) $code)>{{ $regionName }}</option>
        @endforeach
    </select>
</div>
<?php $cityHints = app(\App\Services\Delivery\Hints\AddressHintsForm::class)->field(\App\Enums\HintPlace::Account, \App\Enums\HintKind::City, $prefix); if ($cityHints !== null): ?>
<div x-data="addressHints(@js($cityHints))" x-on:input="onInput($event)" x-on:keydown="onKey($event)" x-on:focusout="close()">
<?php endif; ?>
<x-account.field :prefix="$prefix" :form="$form" name="city" :label="__('delivery.checkout.city')" :value="$item?->city" autocomplete="address-level2" maxlength="100" />
<?php if ($cityHints !== null): ?>
@include('storefront.partials.hints-list', ['config' => $cityHints])
</div>
<?php endif; ?>
<x-account.field :prefix="$prefix" :form="$form" name="postal_code" :label="__('delivery.checkout.postal')" :value="$item?->postal_code" autocomplete="postal-code" inputmode="numeric" maxlength="6" />

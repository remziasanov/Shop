{{-- BN-26: «Выгоднее в комплекте». $bundles: list<{card: ProductView, variants: list<int>|null}>; $picker: the tiles follow the selected variant. --}}
@php($selected = $picker?->selectedId)
<section class="mt-10" aria-labelledby="in-bundles-heading" data-related="in-bundles"
         @if ($picker !== null)
             x-data="{ variant: {{ (int) $selected }} }" @variant-changed.window="variant = $event.detail.id"
             x-show="@js(array_values(array_unique(array_merge(...array_map(fn (array $item): array => $item['variants'] ?? [], $bundles))))).includes(variant)"
             @if (collect($bundles)->doesntContain(fn (array $item): bool => in_array($selected, $item['variants'] ?? [], true))) style="display: none" @endif
         @endif>
    <h2 id="in-bundles-heading" class="mb-4 text-xl font-semibold">{{ __('bundles.storefront.upsell') }}</h2>
    <x-storefront.card-grid :theme="$theme ?? null" kind="similar" :mobile-columns="$mobileColumns ?? 2">
        @foreach ($bundles as $item)
            <li @if ($picker !== null) x-show="@js($item['variants'] ?? []).includes(variant)" @if (! in_array($selected, $item['variants'] ?? [], true)) style="display: none" @endif @endif>@include('storefront.partials.product-card', ['view' => $item['card'], 'eager' => false])</li>
        @endforeach
    </x-storefront.card-grid>
</section>

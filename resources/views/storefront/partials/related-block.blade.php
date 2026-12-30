{{-- A block of product cards with a heading (RL-01, RL-06); nothing when empty. $cards: list<ProductView>; $title; $block: id suffix; $hiddenFor: product id => variants of the page that hide the card (BT-04), $variantId: the one chosen at first. --}}
@if ($cards !== [])
    @php
        $hiddenFor ??= [];
        // The block itself goes too when every card of it is hidden for the chosen variant.
        $allHidden = count($hiddenFor) === count($cards) ? array_values(array_intersect(...array_values($hiddenFor ?: [[]]))) : [];
    @endphp
    <section class="mt-10" aria-labelledby="{{ $block }}-heading" data-related="{{ $block }}"
             @if ($hiddenFor !== [])
                 x-data="{ variant: {{ (int) $variantId }} }" @variant-changed.window="variant = $event.detail.id"
                 @if ($allHidden !== []) x-show="! @js($allHidden).includes(variant)" @if (in_array($variantId, $allHidden, true)) style="display: none" @endif @endif
             @endif>
        <h2 id="{{ $block }}-heading" class="mb-4 text-xl font-semibold">{{ $title }}</h2>
        <x-storefront.card-grid :theme="$theme ?? null" kind="similar" :mobile-columns="$mobileColumns ?? 2">
            @foreach ($cards as $card)
                @php($hidden = $hiddenFor[(int) $card->product->id] ?? [])
                <li @if ($hidden !== []) x-show="! @js($hidden).includes(variant)" @if (in_array($variantId, $hidden, true)) style="display: none" @endif @endif>@include('storefront.partials.product-card', ['view' => $card, 'eager' => false])</li>
            @endforeach
        </x-storefront.card-grid>
    </section>
@endif

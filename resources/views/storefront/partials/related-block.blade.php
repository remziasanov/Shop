{{-- A block of product cards with a heading (RL-01, RL-06); nothing when empty. $cards: list<ProductView>; $title; $block: id suffix. --}}
@if ($cards !== [])
    <section class="mt-10" aria-labelledby="{{ $block }}-heading" data-related="{{ $block }}">
        <h2 id="{{ $block }}-heading" class="mb-4 text-xl font-semibold">{{ $title }}</h2>
        <x-storefront.card-grid :theme="$theme ?? null" kind="similar" :mobile-columns="$mobileColumns ?? 2">
            @foreach ($cards as $card)
                <li>@include('storefront.partials.product-card', ['view' => $card, 'eager' => false])</li>
            @endforeach
        </x-storefront.card-grid>
    </section>
@endif

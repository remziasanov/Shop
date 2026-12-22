{{-- RL-07: «Вы недавно смотрели». Empty until resources/js/recent.js fetches the cards near the viewport; the list lives in the visitor's localStorage. $exclude: the product of the page, or null. --}}
<section data-rv data-rv-url="{{ route('products.cards', [], false) }}" @if (! empty($exclude)) data-rv-exclude="{{ $exclude }}" @endif aria-labelledby="recently-viewed-heading">
    <div data-rv-sentinel class="h-px" aria-hidden="true"></div>
    <div data-rv-body class="mt-10" hidden>
        <h2 id="recently-viewed-heading" class="mb-4 text-xl font-semibold">{{ __('related.recently_viewed') }}</h2>
        <div data-rv-cards></div>
    </div>
</section>

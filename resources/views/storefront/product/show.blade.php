@extends('storefront.layouts.app')

{{-- MB-04: the page has a sticky buy bar on a phone. --}}
@section('sticky_bar', '1')

@section('content')
    @include('storefront.partials.breadcrumbs')

    <div class="grid gap-6 md:grid-cols-2 md:gap-10">
        {{-- SF-30: gallery. --}}
        <section aria-label="{{ __('storefront.gallery.label') }}" data-crop x-data="productGallery({{ count($gallery) }}@if ($picker !== null), @js(array_map(fn ($image) => $image['option_value_id'], $gallery))@endif)"
                 @variant-color.window="setColor($event.detail.id)"
                 @keydown.arrow-left="fullscreen && prev()" @keydown.arrow-right="fullscreen && next()" @keydown.escape.window="fullscreen && closeFullscreen()">
            @if ($gallery === [])
                <div class="aspect-square overflow-hidden rounded-card border border-line bg-tile" data-tile data-tile-index="0">
                    @include('storefront.partials.image-placeholder', ['url' => $view->placeholderUrl, 'alt' => $product->name])
                </div>
            @else
                <div class="relative touch-pan-y overflow-hidden rounded-card border border-line bg-surface-2" data-tile data-tile-index="0"
                     @touchstart.passive="touchStart($event)" @touchend.passive="touchEnd($event)"
                     @keydown.arrow-left="prev()" @keydown.arrow-right="next()">
                    @foreach ($gallery as $i => $image)
                        <button type="button" data-gallery-open @click="openFullscreen()" x-show="index === {{ $i }}" @if ($i > 0) x-cloak @endif
                                class="block aspect-square w-full cursor-zoom-in focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary"
                                aria-label="{{ __('storefront.gallery.fullscreen') }}">
                            <img src="{{ $image['src'] }}" srcset="{{ $image['srcset'] }}" sizes="(min-width: 768px) 50vw, 100vw"
                                 width="{{ $image['width'] }}" height="{{ $image['height'] }}" alt="{{ $image['alt'] }}"
                                 @if ($i > 0) loading="lazy" @else fetchpriority="high" @endif class="h-full w-full object-contain">
                        </button>
                    @endforeach

                    @if (count($gallery) > 1)
                        <button type="button" @click="prev()" class="absolute left-2 top-1/2 flex h-11 w-11 -translate-y-1/2 items-center justify-center rounded-full bg-surface/90 p-2 shadow focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary" aria-label="{{ __('storefront.gallery.prev') }}">
                            <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M15 19l-7-7 7-7"/></svg>
                        </button>
                        <button type="button" @click="next()" class="absolute right-2 top-1/2 flex h-11 w-11 -translate-y-1/2 items-center justify-center rounded-full bg-surface/90 p-2 shadow focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary" aria-label="{{ __('storefront.gallery.next') }}">
                            <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7"/></svg>
                        </button>
                    @endif
                </div>

                @if (count($gallery) > 1)
                    {{-- MB-04: position dots on a phone (the photo changes by swipe, the arrows and the thumbnails stay). --}}
                    <div class="mt-2 flex justify-center gap-2 md:hidden" aria-hidden="true" data-gallery-dots>
                        <template x-for="i in shown()" :key="i">
                            <span class="h-2 w-2 rounded-full" :class="i === index ? 'bg-primary' : 'bg-line-strong'"></span>
                        </template>
                    </div>
                    <p class="sr-only" aria-live="polite" x-text="@js(__('storefront.gallery.counter', ['current' => ':c', 'total' => ':t'])).replace(':c', position()).replace(':t', total())"></p>
                    <ul class="mt-3 flex gap-2 overflow-x-auto pb-1">
                        @foreach ($gallery as $i => $image)
                            <li class="flex-none" x-show="allowed({{ $i }})">
                                <button type="button" @click="go({{ $i }})" :aria-current="(index === {{ $i }}).toString()"
                                        class="block h-16 w-16 overflow-hidden rounded-tile border bg-surface-2 focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary"
                                        :class="index === {{ $i }} ? 'border-primary ring-1 ring-primary' : 'border-line'"
                                        aria-label="{{ __('storefront.gallery.thumb', ['n' => $i + 1]) }}">
                                    <img src="{{ $image['thumb'] }}" alt="" width="64" height="64" loading="lazy" class="h-full w-full object-cover">
                                </button>
                            </li>
                        @endforeach
                    </ul>
                @endif

                {{-- Fullscreen view. --}}
                <div x-cloak x-show="fullscreen" x-overlay="fullscreen" x-trap.noscroll="fullscreen" class="fixed inset-0 z-50 flex items-center justify-center bg-scrim/90"
                     role="dialog" aria-modal="true" aria-label="{{ __('storefront.gallery.label') }}"
                     @touchstart.passive="touchStart($event)" @touchend.passive="touchEnd($event)">
                    <button type="button" x-ref="close" @click="closeFullscreen()" style="top: calc(0.75rem + var(--shop-safe-top)); right: calc(0.75rem + var(--shop-safe-right))" class="absolute flex h-11 w-11 items-center justify-center rounded-full bg-surface/90 p-2 focus-visible:outline focus-visible:outline-2 focus-visible:outline-bg" aria-label="{{ __('storefront.gallery.close') }}">
                        <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M6 6l12 12M18 6L6 18"/></svg>
                    </button>
                    @foreach ($gallery as $i => $image)
                        {{-- NF-03: the 1600 px variant is requested only while this slide is shown in the open fullscreen view. --}}
                        <img x-show="index === {{ $i }}" @if ($i > 0) x-cloak @endif :src="fullscreen && index === {{ $i }} ? @js($image['full']) : null"
                             width="{{ $image['width'] }}" height="{{ $image['height'] }}" alt="{{ $image['alt'] }}" class="max-h-full max-w-full object-contain p-4">
                    @endforeach
                    @if (count($gallery) > 1)
                        <button type="button" @click="prev()" class="absolute left-3 top-1/2 -translate-y-1/2 rounded-full bg-surface/90 p-3 focus-visible:outline focus-visible:outline-2 focus-visible:outline-bg" aria-label="{{ __('storefront.gallery.prev') }}">
                            <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M15 19l-7-7 7-7"/></svg>
                        </button>
                        <button type="button" @click="next()" class="absolute right-3 top-1/2 -translate-y-1/2 rounded-full bg-surface/90 p-3 focus-visible:outline focus-visible:outline-2 focus-visible:outline-bg" aria-label="{{ __('storefront.gallery.next') }}">
                            <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7"/></svg>
                        </button>
                        <p style="bottom: calc(0.75rem + var(--shop-safe-bottom))" class="absolute left-1/2 -translate-x-1/2 rounded-btn bg-scrim/60 px-3 py-1 text-sm text-on-solid" aria-live="polite" x-text="@js(__('storefront.gallery.counter', ['current' => ':c', 'total' => ':t'])).replace(':c', position()).replace(':t', total())"></p>
                    @endif
                </div>
            @endif
        </section>

        {{-- SF-31, SF-32, SF-34 (short description), SF-33 (actions). --}}
        @if ($picker !== null)
            {{-- VR-09: the variants are embedded as JSON; choosing one changes the price, availability, buttons and photos without a request. --}}
            <script type="application/json" id="variant-data">{!! $picker->json() !!}</script>
        @endif
        @php($tierPairs = array_map(fn (array $tier): array => [$tier['min'], $tier['kopecks']], $view->tiers))
        {{-- GP-10: the quantity field of the buy block feeds the tier table, the unit price and the total (Alpine, no request). --}}
        <div @if ($picker !== null) x-data="variantPicker(@js(['unavailable' => __('variant_storefront.unavailable'), 'cart' => __('storefront.actions.cart'), 'backorder' => __('sales.actions.backorder'), 'reserve' => __('storefront.actions.reserve_to_cart'), 'pair' => __('variants.label.pair', ['option' => ':option', 'value' => ':value']), 'separator' => __('variants.label.separator')]))" @input="onQty($event)" @cart-updated.window="resetQty()" @elseif ($view->tiers !== []) x-data="tierPrice(@js($view->unitKopecks), @js($tierPairs))" @input="onQty($event)" @cart-updated.window="reset()" @endif>
            @include('storefront.partials.labels', ['labels' => $view->labels, 'class' => 'mb-2'])
            <div class="flex items-start justify-between gap-3">
                <h1 class="min-w-0 break-words text-2xl font-bold md:text-3xl">{{ $product->name }}</h1>
                @if ($wishlistEnabled ?? false)
                    @include('storefront.partials.wishlist-button', ['productId' => $product->id, 'name' => $product->name, 'compact' => false, 'inline' => true])
                @endif
            </div>
            @include('storefront.partials.telegram-links', ['param' => 'p_'.$product->id, 'shareName' => $product->name])
            @include('storefront.product.rating-summary')

            <dl class="mt-3 grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 text-sm text-ink-mid">
                <dt>{{ __('storefront.product.sku') }}</dt>
                @if ($picker !== null)
                    <dd class="text-ink" data-variant-sku x-text="current ? current.sku : ''">{{ $picker->selected->sku }}</dd>
                    @if (collect($picker->variants)->contains(fn ($v) => ! empty($v['bc'])))
                        <dt x-show="current && current.bc">{{ __('variant_storefront.barcode') }}</dt>
                        <dd class="text-ink" data-variant-barcode x-show="current && current.bc" x-text="current ? current.bc : ''">{{ $picker->selected->barcode }}</dd>
                    @endif
                @else
                    <dd class="text-ink">{{ $product->sku }}</dd>
                @endif
                @if ($product->brand)
                    <dt>{{ __('storefront.product.brand') }}</dt>
                    <dd class="text-ink">{{ $product->brand }}</dd>
                @endif
            </dl>

            @if ($picker !== null)
                @include('storefront.product.variant-picker', ['picker' => $picker])
            @endif

            @if ($picker !== null && ! $view->priceOnRequest)
                <p class="mt-4 flex flex-wrap items-baseline gap-x-2" data-variant-price>
                    <span class="sr-only" x-show="current && current.o">{{ __('a11y.price.current') }}:</span>
                    <span class="text-3xl font-bold" x-text="current ? current.p : ''">{{ $view->price }}</span>
                    <s class="text-sm text-muted" x-cloak x-show="current && current.o"><span class="sr-only">{{ __('a11y.price.old') }}:</span> <span x-text="current ? current.o : ''">{{ $view->oldPrice }}</span></s>
                    <span class="rounded-btn bg-danger-wash-2 px-1.5 py-0.5 text-xs font-semibold text-danger" x-cloak x-show="current && current.d" x-text="current && current.d ? @js(__('storefront.product.discount', ['percent' => ':p'])).replace(':p', current.d) : ''">@if ($view->discount) {{ __('storefront.product.discount', ['percent' => $view->discount]) }} @endif</span>
                    <s class="text-sm text-muted" data-retail-price x-cloak x-show="current && current.r"><span class="sr-only">{{ __('group_prices.retail_price') }}:</span> <span x-text="current ? current.r : ''"></span></s>
                </p>
<?php if (collect($picker->variants)->contains(fn ($v) => ! empty($v['cp']))): ?>
                    <p class="text-xs font-semibold text-primary" data-contract-price x-show="current && current.cp" @unless ($view->contract) x-cloak @endunless>{{ __('b2b.storefront.contract_price') }}</p>
<?php endif; ?>
            @else
                @include('storefront.partials.price', ['view' => $view, 'class' => 'mt-4', 'size' => 'text-3xl'])
            @endif
            @unless ($view->priceOnRequest)
                <p class="text-sm text-muted">{{ __('storefront.product.per_unit', ['unit' => $product->unit]) }}</p>
            @endunless
<?php if (($pointsHint ?? null) !== null): ?>
            <p class="text-sm text-ink-mid" data-points-card-hint>{{ $pointsHint }}</p>
<?php endif; ?>

            @include('storefront.product.discount-hint')

            @unless ($view->priceOnRequest)
                @include('storefront.product.tier-table', ['view' => $view, 'picker' => $picker, 'unit' => $product->unit])
            @endunless

            <div class="mt-2">
                @if ($picker !== null)
                    <p class="flex items-center gap-1.5 text-sm" data-variant-stock x-cloak x-show="current && current.s"
                       :class="current ? ({ in: 'text-success', low: 'text-warn-deep', out: 'text-muted' }[current.st] || '') : ''">
                        <span class="h-2 w-2 rounded-full" aria-hidden="true" :class="current ? ({ in: 'bg-success-solid', low: 'bg-warn', out: 'bg-faint' }[current.st] || '') : ''"></span>
                        <span x-text="current ? current.s : ''">{{ $view->availability['text'] ?? '' }}</span>
                    </p>
                @else
                    @include('storefront.partials.availability', ['availability' => $view->availability])
                @endif
            </div>

            @if ($product->short_description)
                <p class="mt-4 whitespace-pre-line text-ink-soft">{{ $product->short_description }}</p>
            @endif

            @if ($view->mode === \App\Enums\SalesMode::Showcase && ! empty($shopPhones))
                {{-- Showcase mode (5.6): the shop phone instead of buttons. --}}
                <p class="mt-6 text-ink-soft" data-showcase-phone>
                    {{ __('storefront.product.showcase_call') }}
                    <a href="tel:{{ preg_replace('/[^\d+]/', '', $shopPhones[0]) }}" class="font-semibold text-primary underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">{{ $shopPhones[0] }}</a>
                </p>
            @endif

            {{-- SF-33: actions by sales mode and stock (ProductActions); Livewire components handle cart, reservation and inquiry. --}}
            @if ($picker !== null)
                {{-- VR-09, VR-14: the picker shows the buttons that are possible for the selected variant; the components send the variant id with their action. --}}
                @php($pa = $view->productActions)
                @if ($pa->mode !== \App\Enums\SalesMode::Showcase)
                    <div class="mt-6 flex flex-wrap items-end gap-2" data-buy>
                        @if ($pa->hasCartButton() || ($pa->hasReservationButton() && app(\App\Settings\SalesSettings::class)->reservation_via_cart))
                            <livewire:storefront.add-to-cart :product-id="$product->id" :show-qty="true" :variant-id="$picker->selected->id" :key="'cart-'.$product->id" />
                        @else
                            <button type="button" disabled x-cloak x-show="current && current.can.out && ! current.can.notify" class="cursor-not-allowed rounded-btn bg-line px-6 py-3 font-medium text-muted" data-action="unavailable">{{ __('sales.actions.out_of_stock') }}</button>
                        @endif
                        @if ($pa->hasReservationButton())
                            <livewire:storefront.reservation-form :product-id="$product->id" :variant-id="$picker->selected->id" :open="request()->boolean('reserve')" :key="'reserve-'.$product->id" />
                        @endif
                        {{-- BS-01: shown by the picker for the variants that can only be waited for. --}}
                        @if (collect($picker->variants)->contains(fn ($v) => ! empty($v['n'])))
                            <livewire:storefront.stock-subscription-form :product-id="$product->id" :variant-id="$picker->selected->id" :open="request()->boolean('notify')" :key="'notify-'.$product->id" />
                        @endif
                        <livewire:storefront.inquiry-form :product-id="$product->id" :variant-id="$picker->selected->id" :open="request()->boolean('inquiry')" :key="'inquiry-'.$product->id" />
                    </div>
                @endif
            @elseif ($product->has_variants)
                {{-- No active variant: nothing can be bought. --}}
                <div class="mt-6"><button type="button" disabled class="cursor-not-allowed rounded-btn bg-line px-6 py-3 font-medium text-muted" data-action="unavailable">{{ __('sales.actions.out_of_stock') }}</button></div>
            @elseif ($view->actions !== [])
                <div class="mt-6 flex flex-wrap items-end gap-2" data-buy>
                    @foreach ($view->actions as $action)
                        @if ($action['disabled'])
                            <button type="button" disabled class="cursor-not-allowed rounded-btn bg-line px-6 py-3 font-medium text-muted" data-action="{{ $action['key'] }}">{{ $action['label'] }}</button>
                        @elseif ($action['key'] === 'cart' && $product->bundle_has_choice)
                            <livewire:storefront.bundle-add-to-cart :product-id="$product->id" :show-qty="true" :key="'cart-'.$product->id" />
                        @elseif ($action['key'] === 'reservation' && $product->bundle_has_choice)
                            <livewire:storefront.bundle-reservation-form :product-id="$product->id" :open="request()->boolean('reserve')" :key="'reserve-'.$product->id" />
                        @elseif ($action['key'] === 'inquiry' && $product->bundle_has_choice)
                            <livewire:storefront.bundle-inquiry-form :product-id="$product->id" :open="request()->boolean('inquiry')" :key="'inquiry-'.$product->id" />
                        @elseif ($action['key'] === 'cart')
                            <livewire:storefront.add-to-cart :product-id="$product->id" :show-qty="true" :key="'cart-'.$product->id" />
                        @elseif ($action['key'] === 'notify')
                            <livewire:storefront.stock-subscription-form :product-id="$product->id" :open="request()->boolean('notify')" :key="'notify-'.$product->id" />
                        @elseif ($action['key'] === 'reservation')
                            <livewire:storefront.reservation-form :product-id="$product->id" :open="request()->boolean('reserve')" :key="'reserve-'.$product->id" />
                        @elseif ($action['key'] === 'inquiry')
                            <livewire:storefront.inquiry-form :product-id="$product->id" :open="request()->boolean('inquiry')" :key="'inquiry-'.$product->id" />
                        @endif
                    @endforeach
                </div>
            @endif

            {{ $bundle !== null ? view('storefront.product.bundle-parts', ['bundle' => $bundle]) : '' }}{{ $together !== null ? view('storefront.product.together', ['together' => $together, 'product' => $product, 'picker' => $picker]) : '' }}@include('storefront.product.sticky-bar', ['picker' => $picker])
        </div>
    </div>

    {{-- SF-34: tabs from 768 px; MB-04: on a phone the same two blocks are folding sections («Описание» open, «Характеристики» closed). --}}
    <section class="mt-10" x-data="{ tab: 'description', open: { description: true, specs: false } }">
        <div role="tablist" aria-label="{{ $product->name }}" class="flex gap-1 border-b border-line max-md:hidden">
            @foreach (['description' => __('storefront.product.tab_description'), 'specs' => __('storefront.product.tab_specs')] as $key => $label)
                <button type="button" role="tab" id="tab-{{ $key }}" aria-controls="panel-{{ $key }}"
                        :aria-selected="(tab === '{{ $key }}').toString()" :tabindex="tab === '{{ $key }}' ? 0 : -1"
                        @click="tab = '{{ $key }}'"
                        @keydown.arrow-right.prevent="tab = tab === 'description' ? 'specs' : 'description'; $nextTick(() => document.getElementById('tab-' + tab).focus())"
                        @keydown.arrow-left.prevent="tab = tab === 'description' ? 'specs' : 'description'; $nextTick(() => document.getElementById('tab-' + tab).focus())"
                        class="-mb-px border-b-2 px-4 py-2 font-medium focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary"
                        :class="tab === '{{ $key }}' ? 'border-primary text-primary' : 'border-transparent text-ink-mid hover:text-ink'">{{ $label }}</button>
            @endforeach
        </div>

        @foreach (['description' => __('storefront.product.tab_description'), 'specs' => __('storefront.product.tab_specs')] as $key => $label)
            <div class="border-b border-line md:hidden" data-accordion="{{ $key }}">
                <h2 class="text-lg font-semibold">
                    <button type="button" class="flex min-h-12 w-full items-center justify-between gap-3 text-left focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary"
                            aria-controls="panel-{{ $key }}" :aria-expanded="open.{{ $key }}.toString()" aria-expanded="{{ $key === 'description' ? 'true' : 'false' }}" @click="open.{{ $key }} = ! open.{{ $key }}">
                        {{ $label }}
                        <svg class="h-5 w-5 flex-none transition-transform" :class="{ 'rotate-180': open.{{ $key }} }" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"/></svg>
                    </button>
                </h2>
            </div>
            @if ($key === 'description')
                <div id="panel-description" role="tabpanel" aria-labelledby="tab-description" :class="{ 'md:hidden': tab !== 'description', 'max-md:hidden': ! open.description }" class="py-4">
                    @if ($description !== '')
                        {{-- Sanitized by HtmlSanitizer (NF-10). Wide tables, code and embeds scroll inside the block (MB-01). --}}
                        <div class="max-w-3xl space-y-3 break-words text-ink-soft [&_a]:text-primary [&_a]:underline [&_h2]:text-xl [&_h2]:font-semibold [&_h3]:text-lg [&_h3]:font-semibold [&_iframe]:max-w-full [&_img]:h-auto [&_img]:max-w-full [&_ol]:list-decimal [&_ol]:pl-5 [&_pre]:overflow-x-auto [&_table]:block [&_table]:max-w-full [&_table]:overflow-x-auto [&_td]:border [&_td]:p-2 [&_th]:border [&_th]:p-2 [&_ul]:list-disc [&_ul]:pl-5">{!! \App\Support\ContentLinks::mark((string) $description) !!}</div>
                    @else
                        <p class="text-muted">{{ __('storefront.product.no_description') }}</p>
                    @endif
                </div>
            @else
                <div id="panel-specs" role="tabpanel" aria-labelledby="tab-specs" class="max-md:hidden md:hidden py-4" :class="{ 'md:hidden': tab !== 'specs', 'max-md:hidden': ! open.specs }">
                    @if ($specs !== [])
                        <table class="w-full max-w-3xl table-fixed text-sm md:table-auto">
                            <caption class="sr-only">{{ __('storefront.product.tab_specs') }}</caption>
                            <tbody>
                                @foreach ($specs as $spec)
                                    <tr class="border-b border-hairline odd:bg-surface-2">
                                        <th scope="row" class="w-2/5 break-words px-3 py-2 text-left font-normal text-ink-mid md:w-1/3">{{ $spec['name'] }}</th>
                                        <td class="break-words px-3 py-2">
                                            @if ($spec['links'] !== [])
                                                @foreach ($spec['links'] as $link)
                                                    <a href="{{ $link['url'] }}" class="text-primary underline">{{ $link['text'] }}</a>@if (! $loop->last), @endif
                                                @endforeach
                                            @else
                                                {{ $spec['value'] }}
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    @else
                        <p class="text-muted">{{ __('storefront.product.no_specs') }}</p>
                    @endif
                </div>
            @endif
        @endforeach
    </section>

    @include('storefront.product.reviews')

    {{ $inBundles !== [] ? view('storefront.product.in-bundles', ['bundles' => $inBundles, 'picker' => $picker]) : '' }}@include('storefront.product.related', ['productId' => $product->id])

    {{-- AN-05: read once by resources/js/analytics.js; switching a variant sends no other event. --}}
    @if ($ecDetail !== null)
        <script type="application/json" data-ec="detail">{!! $ecDetail !!}</script>
    @endif

    {{-- MB-04: room for the sticky bar. --}}
@endsection

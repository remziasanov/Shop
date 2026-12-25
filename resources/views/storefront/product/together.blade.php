{{-- BT-04: «Вместе дешевле» under the buy block. $together: {mainInCart, offers}; $product; $picker. --}}
<section class="mt-6 rounded-card border border-line p-4" data-together aria-labelledby="together-heading">
    <h2 id="together-heading" class="text-lg font-semibold">{{ __('discounts.together.title') }}</h2>
    <ul class="mt-2 divide-y divide-line">
        @foreach ($together['offers'] as $offer)
            <li class="flex gap-3 py-3" data-together-offer="{{ $offer['id'] }}" @if ($offer['age']) data-age="{{ $offer['age']->value }}" @endif>
                <a href="{{ $offer['url'] }}" tabindex="-1" class="age-media relative block h-16 w-16 flex-none overflow-hidden rounded-tile bg-tile">
                    @if ($offer['image'])
                        <img src="{{ $offer['image']['src'] }}" alt="{{ $offer['image']['alt'] }}" width="64" height="64" loading="lazy" class="age-media-img h-full w-full object-contain">
                    @else
                        @include('storefront.partials.image-placeholder', ['url' => $offer['placeholder'], 'alt' => ''])
                    @endif
                    @if ($offer['age'])
                        <span class="age-badge">{{ $offer['age']->badge() }}</span>
                    @endif
                </a>
                <div class="min-w-0 flex-1">
                    <a href="{{ $offer['url'] }}" class="flex min-h-11 items-center break-words text-primary underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">{{ $offer['name'] }}</a>
                    <p class="flex flex-wrap items-baseline gap-x-2" data-together-price>
                        <s class="text-sm text-muted">@if ($offer['from']){{ __('discounts.together.from') }} @endif{{ $offer['price'] }}</s>
                        <span class="font-semibold">@if ($offer['from']){{ __('discounts.together.from') }} @endif{{ $offer['discounted'] }}</span>
                    </p>
                    @unless ($offer['from'])
                        <p class="text-sm text-ink-mid" data-together-sum>{{ __('discounts.together.together') }}
                            @if ($picker !== null)
                                <span x-text="current && current.k !== null && current.k !== undefined ? format(current.k + {{ $offer['discountedKopecks'] }}) : '{{ $offer['together'] }}'">{{ $offer['together'] }}</span>
                            @else
                                <span>{{ $offer['together'] }}</span>
                            @endif
                        </p>
                    @endunless
                    <p class="text-sm font-semibold text-success-ink" data-together-benefit>{{ __('discounts.together.benefit', ['sum' => $offer['benefit']]) }}</p>
                    @if ($offer['from'])
                        <a href="{{ $offer['url'] }}" data-action="together-select" class="mt-2 inline-flex min-h-11 items-center rounded-btn border border-primary px-4 py-2 text-sm font-medium text-primary hover:bg-surface-2 focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">{{ __('discounts.together.select') }}<span class="sr-only">: {{ $offer['name'] }}</span></a>
                    @else
                        <form method="post" action="{{ route('cart.together', [], false) }}" x-data="cardAdd" @submit.prevent="submit($event)" data-error="{{ __('sales.guard.generic') }}" class="mt-2"
                              @if ($picker !== null) x-show="! current || current.can.cart" @endif>
                            @csrf
                            <input type="hidden" name="product_id" value="{{ $product->id }}">
                            <input type="hidden" name="companion_id" value="{{ $offer['id'] }}">
                            @if ($picker !== null)
                                <input type="hidden" name="variant_id" value="{{ $picker->selected->id }}" :value="current ? current.id : ''">
                            @endif
                            <button type="submit" data-action="together" :disabled="busy" :aria-busy="busy.toString()"
                                    class="min-h-11 rounded-btn bg-primary px-4 py-2 text-sm font-medium text-on-primary hover:opacity-90 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary disabled:opacity-60">
                                {{ __($together['mainInCart'] ? 'discounts.together.add_one' : 'discounts.together.add_both') }}<span class="sr-only">: {{ $offer['name'] }}</span>
                            </button>
                        </form>
                    @endif
                </div>
            </li>
        @endforeach
    </ul>
    <p class="mt-2 text-sm text-muted">{{ __('discounts.together.note') }}</p>
</section>

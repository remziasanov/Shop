{{-- BN-64: the link to choose the variants again. $product: the bundle card. --}}
<a href="{{ route('product.show', $product->slug) }}" class="inline-flex min-h-11 items-center text-sm text-primary underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary" data-choose-again>{{ __('bundles.choice.choose_again') }}</a>

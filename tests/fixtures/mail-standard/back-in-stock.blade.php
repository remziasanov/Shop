<x-mail::message>
# {{ __('back_in_stock.message.title') }}

**@md($productName)**

@if ($variantLabel !== null)
@md($variantLabel)

@endif
@if ($price !== null)
{{ __('back_in_stock.message.price', ['price' => $price]) }}

@endif
{{ __('back_in_stock.message.limited') }}

<x-mail::button :url="$url">
{{ __('back_in_stock.message.button') }}
</x-mail::button>

{{ __('back_in_stock.message.once') }}
</x-mail::message>

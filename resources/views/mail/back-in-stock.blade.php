<x-mail::message>
@if (isset($templateIntro))
{!! $templateIntro !!}

@else
# {{ __('back_in_stock.message.title') }}

@endif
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
@if (isset($templateOutro))

{!! $templateOutro !!}

@endif
</x-mail::message>

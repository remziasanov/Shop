<x-mail::message>
# {{ __('reviews.notify.'.$event.'.title') }}

{!! __('reviews.notify.'.$event.'.body', ['product' => \App\Support\MarkdownEscaper::inline($product)]) !!}

@if (filled($reason))
{!! __('reviews.notify.reason', ['reason' => \App\Support\MarkdownEscaper::inline($reason)]) !!}

@endif
@if (filled($comment))
@md($comment)

@endif
@if (filled($reply))
@md($reply)

@endif
@if ($url !== null)
<x-mail::button :url="$url">
{{ __('reviews.notify.open') }}
</x-mail::button>
@endif
</x-mail::message>
